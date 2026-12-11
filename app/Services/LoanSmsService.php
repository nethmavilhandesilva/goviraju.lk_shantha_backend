<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\IncomeExpenses;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Loan SMS through text.lk (same feature as the scale system's loan SMS):
 *  - entry SMS: right after a loan is entered on the loans page
 *    (today / farmer_today = loan given, old / farmer_old = payment received), with the balance
 *  - monthly SMS: once a month, the loan balance of every customer that owes money
 * Only customers / farmers that exist in the database and have a telephone number get one.
 * Credentials: the text.lk token + sender ID saved on the loans page (📱 SMS → ⚙️ සැකසුම්, checked
 * with text.lk, token kept encrypted). Until they are saved, the .env text.lk credentials are used.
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

    /** @var object|false|null  null = not read yet, false = no settings row */
    private static $settingsCache = null;

    /** The saved text.lk settings row (sms_settings), or null */
    public function settings(): ?object
    {
        if (self::$settingsCache === null) {
            $row = Schema::hasTable('sms_settings') ? DB::table('sms_settings')->orderBy('id')->first() : null;
            self::$settingsCache = $row ?: false;
        }
        return self::$settingsCache ?: null;
    }

    public static function forgetSettings(): void
    {
        self::$settingsCache = null;
    }

    /** The saved (decrypted) token, or '' */
    public function savedApiKey(): string
    {
        $s = $this->settings();
        if (!$s || !$s->api_key) {
            return '';
        }
        try {
            return (string) Crypt::decryptString($s->api_key);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** True while no settings were saved on the loans page: the .env credentials are used */
    public function usingEnv(): bool
    {
        return !$this->settings();
    }

    public function apiKey(): string
    {
        if (!$this->usingEnv()) {
            return $this->savedApiKey();
        }
        return (string) (env('TEXTLK_SMS_API_KEY') ?: env('TEXTLK_API_KEY') ?: '');
    }

    public function senderId(): string
    {
        if (!$this->usingEnv()) {
            return (string) ($this->settings()->sender_id ?? '');
        }
        return (string) (env('TEXTLK_SMS_SENDER_ID') ?: env('TEXTLK_SENDER_ID') ?: '');
    }

    /** Loan SMS work with checked, saved settings (or, until then, the .env credentials) */
    public function enabled(): bool
    {
        if (!filter_var(env('LOAN_SMS', true), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        $s = $this->settings();
        if ($s && (!$s->enabled || !$s->verified_at)) {
            return false;
        }
        return $this->apiKey() !== '' && $this->senderId() !== '';
    }

    public function entryEnabled(): bool
    {
        return $this->enabled() && (bool) ($this->settings()->entry_sms ?? true);
    }

    public function monthlyEnabled(): bool
    {
        // monthly SMS start only after the settings were saved on the loans page
        return $this->enabled() && !$this->usingEnv() && (bool) ($this->settings()->monthly_sms ?? true);
    }

    public function monthlyDay(): int
    {
        return max(1, min(28, (int) ($this->settings()->monthly_day ?? 1)));
    }

    /** Live text.lk account balance: ['ok' => bool, 'balance' => ?, 'message' => ...] */
    public function liveBalance(): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'balance' => null, 'message' => 'text.lk විස්තර සකසා නැත'];
        }
        $r = self::checkCredentials($key);
        return ['ok' => $r['ok'] === true, 'balance' => $r['balance'] ?? null, 'message' => $r['message']];
    }

    /**
     * Checks a text.lk API key: ['ok' => true|false|null, 'message' => ..., 'balance' => ?]
     * ok null = text.lk could not be reached / gave no clear answer.
     */
    public static function checkCredentials(string $apiKey): array
    {
        try {
            $res = Http::timeout(15)->withToken($apiKey)->acceptJson()->get('https://app.text.lk/api/v3/balance');
            $body = $res->json() ?? [];
            if (in_array($res->status(), [401, 403], true)
                || (($body['status'] ?? '') === 'error' && preg_match('/unauth|token|invalid|credential/i', (string) ($body['message'] ?? '')))) {
                return ['ok' => false, 'message' => 'text.lk rejected the API token: ' . ($body['message'] ?? 'Unauthenticated')];
            }
            if ($res->successful() && ($body['status'] ?? 'success') !== 'error') {
                $bal = $body['data']['remaining_balance'] ?? $body['data']['balance'] ?? $body['balance'] ?? null;
                return ['ok' => true, 'message' => 'text.lk accepted the API token', 'balance' => $bal];
            }
            return ['ok' => null, 'message' => 'text.lk answered ' . $res->status() . ': ' . ($body['message'] ?? mb_substr($res->body(), 0, 120))];
        } catch (\Throwable $e) {
            return ['ok' => null, 'message' => 'Could not reach text.lk: ' . $e->getMessage()];
        }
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

    private const SI_MONTHS = [1 => 'ජනවාරි', 'පෙබරවාරි', 'මාර්තු', 'අප්‍රේල්', 'මැයි', 'ජූනි', 'ජූලි', 'අගෝස්තු', 'සැප්තැම්බර්', 'ඔක්තෝබර්', 'නොවැම්බර්', 'දෙසැම්බර්'];

    /** Shop name at the end of the SMS: SMS settings, else ශාන්ත ට්‍රේඩර්ස් */
    public function shopName(): string
    {
        $shop = trim((string) ($this->settings()->shop_name ?? ''));
        return $shop !== '' ? $shop : trim((string) env('LOAN_SMS_SHOP_NAME', 'ශාන්ත ට්‍රේඩර්ස්'));
    }

    private function footer(): string
    {
        $shop = $this->shopName();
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

    /** Sinhala monthly loan balance SMS */
    public function monthlyMessage(string $name, float $balance, Carbon $month): string
    {
        return implode("\n", [
            "හිතවත් {$name},",
            $month->year . ' ' . self::SI_MONTHS[$month->month] . ' මාසික ණය ප්‍රකාශය',
            $this->balanceLine($balance),
            self::PAY_NOTE,
            $this->footer(),
        ]);
    }

    /** text.lk message type: Sinhala / Tamil text must go as unicode */
    public static function smsType(string $message): string
    {
        return preg_match('/[^\x00-\x7F]/', $message) ? 'unicode' : 'plain';
    }

    /** Send one SMS through text.lk. Returns [ok, responseText]. $key / $sender: to test unsaved credentials */
    public function send(string $phone, string $message, ?string $key = null, ?string $sender = null): array
    {
        if ($key === null && !$this->enabled()) {
            return [false, 'SMS is not set up: enter the text.lk credentials in SMS settings'];
        }
        try {
            $res = Http::timeout(20)
                ->withToken($key ?? $this->apiKey())
                ->acceptJson()
                ->post('https://app.text.lk/api/v3/sms/send', [
                    'recipient' => $phone,
                    'sender_id' => $sender ?? $this->senderId(),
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
        if (!$this->entryEnabled()) {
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
            'kind' => 'entry', 'period' => null,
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

    // ------------------------------------------------ monthly loan balance SMS

    /** Every customer that owes money and has a phone: [type, key, name, phone, balance] */
    public function monthlyRecipients(): array
    {
        $rows = IncomeExpenses::whereIn('loan_type', self::CUSTOMER_TYPES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'return'))
            ->groupBy('customer_id', 'customer_short_name')
            ->selectRaw('customer_id, customer_short_name, SUM(amount) AS total')
            ->get();

        // loans saved with only the typed code count for the customer with that code
        $byCode = Customer::pluck('id', 'short_name');
        $totals = [];
        foreach ($rows as $r) {
            $id = $r->customer_id ?: ($r->customer_short_name !== null ? ($byCode[$r->customer_short_name] ?? null) : null);
            if ($id) {
                $totals[$id] = ($totals[$id] ?? 0) + (float) $r->total;
            }
        }

        $out = [];
        $owing = array_filter($totals, fn ($t) => -$t > 0.004);
        if ($owing) {
            foreach (Customer::whereIn('id', array_keys($owing))->get() as $c) {
                $phone = self::normalizePhone($c->telephone_no);
                if ($phone) {
                    $out[] = ['customer', (string) $c->id, $c->name ?: $c->short_name, $phone, round(-$owing[$c->id], 2)];
                }
            }
        }
        usort($out, fn ($a, $b) => strcasecmp($a[2], $b[2]));

        return $out;
    }

    public static function period(?Carbon $at = null): string
    {
        return ($at ?? Carbon::now(self::tz()))->format('Y-m');
    }

    /** Parties already sent this month's statement */
    public function sentKeys(string $period): array
    {
        if (!$this->hasLogTable()) {
            return [];
        }
        return DB::table('loan_sms_logs')
            ->where('kind', 'monthly')->where('period', $period)->where('status', 'sent')
            ->get(['party_type', 'party_key'])
            ->map(fn ($r) => $r->party_type . ':' . $r->party_key)
            ->all();
    }

    /** Is this month's statement due and not finished? (from the monthly day on) */
    public function monthlyDue(): bool
    {
        if (!$this->monthlyEnabled() || !$this->hasLogTable()) {
            return false;
        }
        $now = Carbon::now(self::tz());
        if ($now->day < $this->monthlyDay()) {
            return false;
        }
        return !Cache::store('file')->has('loan-sms-monthly-done:' . self::period($now))
            && !DB::table('loan_sms_logs')->where('kind', 'monthly_run')->where('period', self::period($now))->exists();
    }

    /**
     * Send this month's loan balance SMS to everyone who owes money and has not had it yet.
     * Returns counts. Safe to call again: already-sent parties are skipped.
     */
    public function runMonthly(): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'period' => self::period(), 'busy' => false];
        if (!$this->monthlyEnabled()) {
            $result['error'] = 'මාසික SMS ක්‍රියාත්මක නැත: SMS සැකසුම් තුළ text.lk විස්තර සුරකින්න';
            return $result;
        }
        if (!$this->hasLogTable()) {
            $result['error'] = 'Run the migrations first (loan_sms_logs table missing)';
            return $result;
        }

        $lock = Cache::store('file')->lock('loan-sms-monthly', 1800);
        if (!$lock->get()) {
            $result['busy'] = true;
            return $result;
        }

        try {
            @set_time_limit(0);
            $month = Carbon::now(self::tz());
            $period = self::period($month);
            $done = array_flip($this->sentKeys($period));

            foreach ($this->monthlyRecipients() as [$type, $key, $name, $phone, $balance]) {
                if (isset($done["{$type}:{$key}"])) {
                    $result['skipped']++;
                    continue;
                }
                $text = $this->monthlyMessage($name, $balance, $month);
                [$ok, $resp] = $this->send($phone, $text);
                $this->log([
                    'kind' => 'monthly', 'period' => $period, 'party_type' => $type, 'party_key' => $key,
                    'party_name' => $name, 'phone' => $phone, 'balance' => $balance, 'income_expense_id' => null,
                    'message' => $text, 'status' => $ok ? 'sent' : 'failed', 'response' => $resp,
                ]);
                $result[$ok ? 'sent' : 'failed']++;
            }

            // Mark the month as run (failed ones can be retried with the "send now" button)
            if (!DB::table('loan_sms_logs')->where('kind', 'monthly_run')->where('period', $period)->exists()) {
                $this->log([
                    'kind' => 'monthly_run', 'period' => $period, 'party_type' => 'system', 'party_key' => '-',
                    'party_name' => null, 'phone' => null, 'balance' => null, 'income_expense_id' => null,
                    'message' => "sent {$result['sent']}, failed {$result['failed']}", 'status' => 'sent', 'response' => null,
                ]);
            }
            Cache::store('file')->put('loan-sms-monthly-done:' . $period, true, now()->addDays(40));
            Log::info('Monthly loan SMS', $result);
        } finally {
            $lock->release();
        }

        return $result;
    }
}
