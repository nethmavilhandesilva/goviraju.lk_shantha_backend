<?php

namespace App\Console\Commands;

use App\Models\Commission;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves one day's records from sales_histories back into sales, where they are
 * recalculated with the current commission rules, and can put them back exactly.
 *
 *   php artisan sales:restore-history 2026-11-30          preview only, changes nothing
 *   php artisan sales:restore-history 2026-11-30 --move   back up, then move into sales
 *   php artisan sales:restore-history 2026-11-30 --undo   put the original rows back
 */
class RestoreSalesHistory extends Command
{
    protected $signature = 'sales:restore-history
        {date : Day to restore, as YYYY-MM-DD}
        {--move : Move the rows into sales (without this, only a preview is shown)}
        {--undo : Put the original rows back into sales history}
        {--force : Do not ask for confirmation}';

    protected $description = 'Move one day of sales history back into sales (recalculated with current commissions), with undo';

    private const BACKUP_TABLE = 'sales_history_restores';

    public function handle(): int
    {
        $date = $this->argument('date');
        $parsed = Carbon::createFromFormat('!Y-m-d', $date);
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            $this->error("\"{$date}\" is not a real date. Use YYYY-MM-DD, for example 2026-11-30.");
            return self::FAILURE;
        }

        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            $this->error('The backup table does not exist yet. Run `php artisan migrate:safe` first.');
            return self::FAILURE;
        }

        if ($this->option('move') && $this->option('undo')) {
            $this->error('Use either --move or --undo, not both.');
            return self::FAILURE;
        }

        return $this->option('undo') ? $this->undo($date) : $this->restore($date, (bool) $this->option('move'));
    }

    private function restore(string $date, bool $move): int
    {
        // An earlier move still blocks a new one while its rows are in the sales table. Once Day
        // Process has moved them all back into history, it no longer does; its backup is kept.
        foreach (DB::table(self::BACKUP_TABLE)->where('restore_date', $date)->whereNull('undone_at')->orderBy('id')->get() as $earlier) {
            $stillInSales = DB::table('sales')->whereIn('id', json_decode($earlier->sales_ids ?? '[]', true))->count();
            if ($stillInSales > 0) {
                $this->error("{$date} was already moved back on {$earlier->restored_at} (backup #{$earlier->id}) and {$stillInSales} of those records are still in sales. Run --undo first.");
                return self::FAILURE;
            }
            $this->warn("Backup #{$earlier->id} ({$earlier->restored_at}): its records were already moved back into history by Day Process. It is kept as a copy of the figures from before that move.");
        }

        $rows = DB::table('sales_histories')->whereDate('Date', $date)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->warn("No sales history records found for {$date}. Nothing to do.");
            return self::SUCCESS;
        }

        $this->showPreview($date, $rows);

        if (! $move) {
            $this->newLine();
            $this->info('Preview only: nothing was changed. Add --move to move these records into sales.');
            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Move these {$rows->count()} records from sales history into sales now?")) {
            $this->info('Cancelled. Nothing was changed.');
            return self::SUCCESS;
        }

        $salesColumns = array_flip(Schema::getColumnListing('sales'));

        $backupId = DB::transaction(function () use ($date, $salesColumns) {
            // Read again inside the transaction, locked, so the backup is exactly what is moved
            $rows = DB::table('sales_histories')->whereDate('Date', $date)->orderBy('id')->lockForUpdate()->get();

            $backupId = DB::table(self::BACKUP_TABLE)->insertGetId([
                'restore_date' => $date,
                'history_rows' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'restored_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $salesIds = [];
            foreach ($rows as $row) {
                $attributes = array_intersect_key((array) $row, $salesColumns);
                unset($attributes['id']);

                // Stored as JSON text in history; the Sale model expects an array
                if (isset($attributes['breakdown_history']) && is_string($attributes['breakdown_history'])) {
                    $attributes['breakdown_history'] = json_decode($attributes['breakdown_history'], true);
                }

                $sale = new Sale();
                $sale->timestamps = false; // keep the original created_at / updated_at
                $sale->forceFill($attributes);
                $sale->created_at ??= now();
                $sale->updated_at ??= now();
                $sale->save(); // a new Sale recalculates commission, farmer price/total and profit
                $salesIds[] = $sale->id;
            }

            DB::table('sales_histories')->whereIn('id', $rows->pluck('id'))->delete();

            // Set after the rows are saved: --undo treats rows updated later than this as edited
            DB::table(self::BACKUP_TABLE)->where('id', $backupId)->update([
                'sales_ids' => json_encode($salesIds),
                'restored_at' => now(),
                'updated_at' => now(),
            ]);

            return $backupId;
        });

        $this->newLine();
        $this->info("Moved {$rows->count()} records into sales, recalculated with the current commissions (backup #{$backupId}).");
        $this->line("To put the originals back: php artisan sales:restore-history {$date} --undo");
        return self::SUCCESS;
    }

    private function undo(string $date): int
    {
        $backup = DB::table(self::BACKUP_TABLE)->where('restore_date', $date)->whereNull('undone_at')->orderByDesc('id')->first();
        if (! $backup) {
            $this->error("There is no move of {$date} to undo.");
            return self::FAILURE;
        }

        $originals = json_decode($backup->history_rows, true, 512, JSON_THROW_ON_ERROR);
        $salesIds = json_decode($backup->sales_ids ?? '[]', true);

        $stillInSales = DB::table('sales')->whereIn('id', $salesIds);
        $found = (clone $stillInSales)->count();
        $changed = (clone $stillInSales)->where('updated_at', '>', $backup->restored_at)->count();
        $missing = count($salesIds) - $found;

        $this->line("Backup #{$backup->id}: {$date} moved back on {$backup->restored_at}.");
        $this->line("Will delete {$found} restored records from sales and put back the " . count($originals) . ' original records in sales history.');

        if ($missing > 0) {
            $this->error("{$missing} of the restored records are no longer in the sales table (probably moved by Day Process).");
            $this->error('Undo stopped so nothing is duplicated. Nothing was changed.');
            return self::FAILURE;
        }
        if ($changed > 0) {
            $this->warn("{$changed} restored records were edited after the move. Undo discards those edits.");
        }

        $clash = DB::table('sales_histories')->whereIn('id', array_column($originals, 'id'))->count();
        if ($clash > 0) {
            $this->error("{$clash} original ids are already used in sales history again. Undo stopped; nothing was changed.");
            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Put the original records back now?')) {
            $this->info('Cancelled. Nothing was changed.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($backup, $originals, $salesIds) {
            DB::table('sales')->whereIn('id', $salesIds)->delete();
            foreach (array_chunk($originals, 200) as $chunk) {
                DB::table('sales_histories')->insert($chunk); // exactly as they were, same ids
            }
            DB::table(self::BACKUP_TABLE)->where('id', $backup->id)->update([
                'undone_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->info('Done: the original ' . count($originals) . " records for {$date} are back in sales history, with their original figures.");
        return self::SUCCESS;
    }

    /** Old figures next to what the current commission rules would give. */
    private function showPreview(string $date, $rows): void
    {
        $bySupplier = [];
        $totals = ['old_comm' => 0.0, 'new_comm' => 0.0, 'old_farmer' => 0.0, 'new_farmer' => 0.0];

        foreach ($rows as $row) {
            $weight = (float) $row->weight;
            $price = (float) $row->price_per_kg;
            $newPerKg = Commission::amountFor($row->item_code, $row->supplier_code, $price);

            $figures = [
                'old_comm' => (float) $row->commission_amount * $weight,
                'new_comm' => $newPerKg * $weight,
                'old_farmer' => (float) $row->SupplierTotal,
                'new_farmer' => $weight * abs($price - $newPerKg),
            ];

            $code = $row->supplier_code ?: '(none)';
            $bySupplier[$code] ??= ['records' => 0, 'old_comm' => 0.0, 'new_comm' => 0.0, 'old_farmer' => 0.0, 'new_farmer' => 0.0];
            $bySupplier[$code]['records']++;
            foreach ($figures as $key => $value) {
                $bySupplier[$code][$key] += $value;
                $totals[$key] += $value;
            }
        }

        $money = fn ($n) => number_format($n, 2);
        $this->info("Sales history for {$date}: {$rows->count()} records");
        $this->table(
            ['Supplier', 'Records', 'Commission now', 'New commission', 'Farmer total now', 'New farmer total', 'Farmer difference'],
            collect($bySupplier)->sortKeys()->map(fn ($s, $code) => [
                $code, $s['records'], $money($s['old_comm']), $money($s['new_comm']),
                $money($s['old_farmer']), $money($s['new_farmer']), $money($s['new_farmer'] - $s['old_farmer']),
            ])->values()->push([
                'TOTAL', $rows->count(), $money($totals['old_comm']), $money($totals['new_comm']),
                $money($totals['old_farmer']), $money($totals['new_farmer']), $money($totals['new_farmer'] - $totals['old_farmer']),
            ])->all()
        );

        $printed = $rows->where('supplier_bill_printed', 'Y')->count();
        if ($printed > 0) {
            $this->warn("{$printed} of these records are on supplier bills that were already printed.");
        }
        $openSales = DB::table('sales')->count();
        if ($openSales > 0) {
            $this->warn("The sales table already has {$openSales} records (today's sales). Moved records will sit next to them,");
            $this->warn('and the next Day Process moves them all into history together.');
        }
    }
}
