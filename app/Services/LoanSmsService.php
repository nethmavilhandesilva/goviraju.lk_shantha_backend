<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\IncomeExpenses;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Loan SMS through text.lk (same messages as the scale system's loan SMS):
 * right after a loan is entered on the loans page, the customer / farmer gets an SMS:
 *   today / farmer_today = loan given, old / farmer_old = payment received,
 * with their loan balance. Only customers / farmers that exist in the database and have a
 * telephone number get one. Uses the text.lk credentials in .env (TEXTLK_SMS_API_KEY /
 * TEXTLK_SMS_SENDER_ID, as for the supplier bill SMS; falls back to TEXTLK_API_KEY / TEXTLK_SENDER_ID).
 */
class LoanSmsService
{
    public const CUSTOMER_TYPES = ['old', 'today'];
    public const FARMER_TYPES = ['farmer_old', 'farmer_today'];
    public const PAY_NOTE = 'කරුණාකර මුදලින් හෝ චෙක්පතකින් ගෙවන්න.';

    public static function tz(): string
    {
        return 'Asia/Colombo';
    }

    private function apiKey(): string
    {
        return (string) (env('TEXTLK_SMS_API_KEY') ?: env('TEXTLK_API_KEY') ?: '');
    }

    private function senderId(): string
    {
        return (string) (env('TEXTLK_SMS_SENDER_ID') ?: env('TEXTLK_SENDER_ID') ?: '');
    }

    /** Loan SMS are sent only when text.lk credentials are set (and LOAN_SMS is not switched off) */
    public function enabled(): bool
    {
        return filter_var(env('LOAN_SMS', true), FILTER_VALIDATE_BOOLEAN)
            && $this->apiKey() !== '' && $this->senderId() !== '';
    }

    public function hasLogTable(): bool
    {
        return Schema::hasTable('loan_sms_logs');
    }

    /** 0771234567 / 771234567 / +94 77 123 4567 -> 94771234567; null if it is not a usable mobile number */
    public static function normalizePhone(?string $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone);
        if ($d === '') {
            return null;
        }
        if (strlen($d) === 10 && $d[0] === '0') {
            $d = '94' . substr($d, 1);
        } elseif (strlen($d) === 9 && $d[0] === '7') {
            $d = '94' . $d;
        }
        return preg_match('/^94\d{9}$/', $d) ? $d : null;
    }

    /** What the customer owes on the loans page (positive = owes the shop) */
    public function customerBalance(Customer $c): float
    {
        $total = IncomeExpenses::whereIn('loan_type', self::CUSTOMER_TYPES)
            ->where(fn ($q) => $q->where('customer_id', $c->id)
                ->orWhere(fn ($q2) => $q2->whereNull('customer_id')->where('customer_short_name', $c->short_name)))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'return'))
            ->sum('amount');

        return round(-(float) $total, 2);   // today (loan) is negative, old (repaid) positive
    }

    /** What the farmer owes on the loans page (positive = owes the shop) */
    public function farmerBalance(string $supplierCode): float
    {
        $total = IncomeExpenses::whereRaw('UPPER(TRIM(supplier_code)) = ?', [strtoupper(trim($supplierCode))])
            ->whereIn('loan_type', self::FARMER_TYPES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'return'))
            ->sum('amount');

        return round(-(float) $total, 2);
    }

    private static function rs(float $v): string
    {
        return 'Rs. ' . number_format($v, 2);
    }

    private function footer(): string
    {
        $shop = trim((string) env('LOAN_SMS_SHOP_NAME', 'ශාන්ත ට්‍රේඩර්ස්'));
        return 'ස්තූතියි' . ($shop !== '' ? " - {$shop}" : '');
    }

    private function balanceLine(float $balance): string
    {
        if ($balance > 0.004) {
            return 'ගෙවිය යුතු මුළු ණය ශේෂය: ' . self::rs($balance);
        }
        if ($balance < -0.004) {
            return 'ඔබට හිමි ඉතිරි මුදල: ' . self::rs(abs($balance));
        }
        return 'ඔබගේ ණය සම්පූර්ණයෙන්ම ගෙවා අවසන්.';
    }

    /** Sinhala SMS for a loan given / payment received */
    public function entryMessage(IncomeExpenses $e, string $name, float $balance): string
    {
        $amount = abs((float) $e->amount);
        $date = $e->Date ? Carbon::parse($e->Date)->toDateString() : Carbon::now(self::tz())->toDateString();
        $isLoan = in_array($e->loan_type, ['today', 'farmer_today'], true);

        $lines = ["හිතවත් {$name},"];
        if ($isLoan) {
            $lines[] = "{$date} දින " . self::rs($amount) . ' ක ණයක් ලබා දෙන ලදී.';
        } else {
            $how = $e->settling_way === 'cheque'
                ? ' චෙක්පතකින්' . ($e->cheque_no ? " (අංක {$e->cheque_no})" : '')
                : '';
            $lines[] = "{$date} දින " . self::rs($amount) . "{$how} ගෙවීමක් ලැබුණි.";
        }
        if ($e->bill_no) {
            $lines[] = "බිල් අංකය: {$e->bill_no}";
        }
        $lines[] = $this->balanceLine($balance);
        if ($balance > 0.004) {
            $lines[] = self::PAY_NOTE;
        }
        $lines[] = $this->footer();

        return implode("\n", $lines);
    }

    /** text.lk message type: Sinhala / Tamil text must go as unicode */
    public static function smsType(string $message): string
    {
        return preg_match('/[^\x00-\x7F]/', $message) ? 'unicode' : 'plain';
    }

    /** Send one SMS through text.lk. Returns [ok, responseText] */
    public function send(string $phone, string $message): array
    {
        if (!$this->enabled()) {
            return [false, 'SMS is not set up: text.lk credentials are missing in .env'];
        }
        try {
            $res = Http::timeout(20)
                ->withToken($this->apiKey())
                ->acceptJson()
                ->post('https://app.text.lk/api/v3/sms/send', [
                    'recipient' => $phone,
                    'sender_id' => $this->senderId(),
                    'type' => self::smsType($message),
                    'message' => $message,
                ]);
            $body = $res->json();
            $ok = $res->successful() && (($body['status'] ?? 'success') !== 'error');
            return [$ok, mb_substr($res->body(), 0, 1000)];
        } catch (\Throwable $e) {
            Log::error('Loan SMS failed', ['phone' => $phone, 'error' => $e->getMessage()]);
            return [false, $e->getMessage()];
        }
    }

    private function log(array $row): void
    {
        if (!$this->hasLogTable()) {
            return;
        }
        $now = now();
        DB::table('loan_sms_logs')->insert($row + ['created_at' => $now, 'updated_at' => $now]);
    }

    /**
     * SMS for a loan just entered: works out who gets it now (fast, for the screen) and sends it
     * after the response, so saving a loan is never slowed down by text.lk.
     * Returns ['status' => queued|skipped|off, 'message' => ..., 'phone' => ...]
     */
    public function queueEntrySms(IncomeExpenses $e): array
    {
        if (!$this->enabled()) {
            return ['status' => 'off', 'message' => ''];
        }
        $party = $this->partyOf($e);
        if (!$party) {
            return ['status' => 'skipped', 'message' => 'SMS නොයැවිණි: දත්ත ගබඩාවේ ගනුදෙනුකරුවෙකු / ගොවියෙකු නොවේ'];
        }
        [, $name, $rawPhone] = $party;
        $phone = self::normalizePhone($rawPhone);
        if (!$phone) {
            return ['status' => 'skipped', 'message' => "SMS නොයැවිණි: {$name} ට දුරකථන අංකයක් නැත"];
        }

        app()->terminating(function () use ($e) {
            try {
                $this->entrySms($e);
            } catch (\Throwable $ex) {
                Log::error('Loan entry SMS failed', ['id' => $e->id, 'error' => $ex->getMessage()]);
            }
        });

        return ['status' => 'queued', 'phone' => $phone, 'message' => "📱 SMS යැවේ: {$name} ({$phone})"];
    }

    /** Sends the SMS for a loan entry now and logs it */
    public function entrySms(IncomeExpenses $e): array
    {
        $party = $this->partyOf($e);
        if (!$party) {
            return ['status' => 'skipped', 'message' => 'No customer / farmer from the database selected'];
        }
        [$model, $name, $rawPhone] = $party;

        $phone = self::normalizePhone($rawPhone);
        if (!$phone) {
            return ['status' => 'skipped', 'message' => "{$name}: no valid phone number saved"];
        }

        $isCustomer = $model instanceof Customer;
        $balance = $isCustomer ? $this->customerBalance($model) : $this->farmerBalance($model->code);
        $text = $this->entryMessage($e, $name, $balance);
        [$ok, $resp] = $this->send($phone, $text);

        $this->log([
            'party_type' => $isCustomer ? 'customer' : 'farmer',
            'party_key' => $isCustomer ? (string) $model->id : strtoupper(trim($model->code)),
            'party_name' => $name, 'phone' => $phone, 'balance' => $balance, 'income_expense_id' => $e->id,
            'message' => $text, 'status' => $ok ? 'sent' : 'failed', 'response' => $resp,
        ]);

        return [
            'status' => $ok ? 'sent' : 'failed',
            'phone' => $phone,
            'message' => $ok ? "SMS sent to {$name} ({$phone})" : "SMS to {$name} failed",
        ];
    }

    /** [model, name, phone] of the customer / farmer of a loan record, or null */
    public function partyOf(IncomeExpenses $e): ?array
    {
        if (in_array($e->loan_type, self::CUSTOMER_TYPES, true)) {
            $c = $e->customer_id ? Customer::find($e->customer_id)
                : ($e->customer_short_name ? Customer::where('short_name', $e->customer_short_name)->first() : null);
            return $c ? [$c, $c->name ?: $c->short_name, $c->telephone_no] : null;
        }
        if (in_array($e->loan_type, self::FARMER_TYPES, true) && $e->supplier_code) {
            $s = Supplier::whereRaw('UPPER(TRIM(code)) = ?', [strtoupper(trim($e->supplier_code))])->first();
            return $s ? [$s, $s->name ?: $s->code, $s->telephone_no] : null;
        }
        return null;
    }
}
