<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the billing screen's hot queries (same as backend-cpanel-updates/add_indexes.sql):
 * the "existing unpriced record" lookup on save, bill_no / code lookups, and the per-code
 * stock recalculation on grn_entries and sales_histories.
 * Each index is added only if its table and columns exist and no index of that name exists,
 * and a failure is logged instead of stopping the deploy.
 */
return new class extends Migration
{
    private array $indexes = [
        ['sales', 'idx_sales_unpriced_lookup', ['customer_code', 'item_code', 'supplier_code', 'price_per_kg', 'Processed']],
        ['sales', 'idx_sales_bill_no', ['bill_no']],
        ['sales', 'idx_sales_code', ['code']],
        ['grn_entries', 'idx_grn_entries_code', ['code']],
        ['sales_histories', 'idx_sales_histories_code', ['code']],
    ];

    private function indexExists(string $table, string $name): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $name)
            ->exists();
    }

    /** `col`, or `col`(100) for long text columns so the index stays under MySQL's key size limit */
    private function indexPart(string $table, string $column): string
    {
        $info = DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('column_name', $column)
            ->first(['DATA_TYPE as type', 'CHARACTER_MAXIMUM_LENGTH as len']);
        $type = strtolower((string) ($info->type ?? ''));
        $len = (int) ($info->len ?? 0);
        $isText = in_array($type, ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext'], true);
        return ($isText && (str_contains($type, 'text') || $len > 100)) ? "`{$column}`(100)" : "`{$column}`";
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        foreach ($this->indexes as [$table, $name, $columns]) {
            try {
                if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns) || $this->indexExists($table, $name)) {
                    continue;
                }
                $cols = implode(', ', array_map(fn ($c) => $this->indexPart($table, $c), $columns));
                DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$name}` ({$cols})");
            } catch (\Throwable $e) {
                Log::warning("Index {$name} on {$table} not added: " . $e->getMessage());
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        foreach ($this->indexes as [$table, $name]) {
            try {
                if (Schema::hasTable($table) && $this->indexExists($table, $name)) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
                }
            } catch (\Throwable $e) {
                Log::warning("Index {$name} on {$table} not dropped: " . $e->getMessage());
            }
        }
    }
};
