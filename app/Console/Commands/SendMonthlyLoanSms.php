<?php

namespace App\Console\Commands;

use App\Services\LoanSmsService;
use Illuminate\Console\Command;

/** Monthly loan balance SMS to every customer that owes money (text.lk). Safe to run again. */
class SendMonthlyLoanSms extends Command
{
    protected $signature = 'loans:monthly-sms {--force : send even if this month was already run or it is before the monthly day}';

    protected $description = 'Send this month\'s loan balance SMS to customers who owe money';

    public function handle(LoanSmsService $sms): int
    {
        if (!$this->option('force') && !$sms->monthlyDue()) {
            $this->info('Monthly loan SMS: not due (already sent this month, before the monthly day, or SMS off)');
            return self::SUCCESS;
        }
        $r = $sms->runMonthly();
        if (!empty($r['error'])) {
            $this->error($r['error']);
            return self::FAILURE;
        }
        if ($r['busy']) {
            $this->warn('Already running');
            return self::SUCCESS;
        }
        $this->info("{$r['period']}: sent {$r['sent']}, failed {$r['failed']}, already sent {$r['skipped']}");
        return self::SUCCESS;
    }
}
