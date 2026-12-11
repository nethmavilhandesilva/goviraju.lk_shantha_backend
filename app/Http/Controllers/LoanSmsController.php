<?php

namespace App\Http\Controllers;

use App\Services\LoanSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loan SMS on the loans page (📱 SMS button): text.lk settings, live balance,
 * this month's balance SMS status and "send now", and the SMS log.
 */
class LoanSmsController extends Controller
{
    public function getSettings(LoanSmsService $sms): JsonResponse
    {
        $s = $sms->settings();
        $key = $sms->usingEnv() ? '' : $sms->savedApiKey();
        $shown = $key !== '' ? $key : ($sms->usingEnv() ? $sms->apiKey() : '');

        return response()->json([
            'ready' => Schema::hasTable('sms_settings') && $sms->hasLogTable(),
            'configured' => $sms->apiKey() !== '' && $sms->senderId() !== '',
            'from_env' => $sms->usingEnv(),
            'working' => $sms->enabled(),
            'api_key_masked' => $shown !== '' ? (mb_substr($shown, 0, 5) . str_repeat('•', 8) . mb_substr($shown, -4)) : '',
            'sender_id' => $sms->senderId(),
            'enabled' => (bool) ($s->enabled ?? true),
            'entry_sms' => (bool) ($s->entry_sms ?? true),
            'monthly_sms' => (bool) ($s->monthly_sms ?? true),
            'monthly_day' => (int) ($s->monthly_day ?? 1),
            'shop_name' => $s->shop_name ?? $sms->shopName(),
            'verified_at' => $s->verified_at ?? null,
            'check_message' => $s->check_message ?? null,
        ]);
    }

    public function saveSettings(Request $request, LoanSmsService $sms): JsonResponse
    {
        if (!Schema::hasTable('sms_settings')) {
            return response()->json(['message' => 'Database update pending (sms_settings). Wait for the deploy to finish.'], 422);
        }
        $v = $request->validate([
            'api_key' => 'nullable|string|max:255',
            'sender_id' => 'required|string|max:11',
            'enabled' => 'boolean',
            'entry_sms' => 'boolean',
            'monthly_sms' => 'boolean',
            'monthly_day' => 'nullable|integer|min:1|max:28',
            'shop_name' => 'nullable|string|max:60',
            'test_phone' => 'nullable|string|max:20',
        ], [
            'sender_id.required' => 'Sender ID ඇතුළත් කරන්න (text.lk හි අනුමත නම)',
            'sender_id.max' => 'Sender ID අකුරු 11 කට වඩා නොවිය යුතුය',
        ]);

        $current = $sms->settings();
        $key = trim((string) ($v['api_key'] ?? ''));
        if ($key === '') {
            // keep the saved token (or the .env one until settings are first saved)
            $key = $sms->apiKey();
        }
        if ($key === '') {
            return response()->json(['message' => 'text.lk API Token ඇතුළත් කරන්න', 'errors' => ['api_key' => ['API Token ඇතුළත් කරන්න']]], 422);
        }
        $sender = trim($v['sender_id']);

        // The credentials must be right before anything is saved
        $check = LoanSmsService::checkCredentials($key);
        $testPhone = LoanSmsService::normalizePhone($v['test_phone'] ?? null);
        if (!empty($v['test_phone']) && !$testPhone) {
            return response()->json(['message' => 'පරීක්ෂණ දුරකථන අංකය වැරදියි (උදා: 0771234567)', 'errors' => ['test_phone' => ['වැරදි අංකයකි']]], 422);
        }
        $testNote = '';
        if ($check['ok'] !== false && $testPhone) {
            [$ok, $resp] = $sms->send($testPhone, 'පරීක්ෂණ SMS: ණය SMS සේවාව සාර්ථකව සකසා ඇත.' . (($v['shop_name'] ?? '') !== '' ? ' - ' . $v['shop_name'] : ''), $key, $sender);
            if (!$ok) {
                $msg = json_decode($resp, true)['message'] ?? $resp;
                return response()->json(['message' => 'පරීක්ෂණ SMS අසාර්ථකයි: ' . mb_substr((string) $msg, 0, 200) . ' (Sender ID / Token පරීක්ෂා කරන්න)'], 422);
            }
            $check['ok'] = true;
            $testNote = " · පරීක්ෂණ SMS {$testPhone} ට යැව්වා";
        }
        if ($check['ok'] === false) {
            return response()->json(['message' => 'වැරදි text.lk විස්තර: ' . $check['message']], 422);
        }
        if ($check['ok'] === null) {
            return response()->json(['message' => 'text.lk සමඟ තහවුරු කළ නොහැකි විය (' . $check['message'] . '). පරීක්ෂණ දුරකථන අංකයක් දී නැවත උත්සාහ කරන්න.'], 422);
        }

        $row = [
            'api_key' => Crypt::encryptString($key),
            'sender_id' => $sender,
            'enabled' => (bool) ($v['enabled'] ?? true),
            'entry_sms' => (bool) ($v['entry_sms'] ?? true),
            'monthly_sms' => (bool) ($v['monthly_sms'] ?? true),
            'monthly_day' => (int) ($v['monthly_day'] ?? 1),
            'shop_name' => trim((string) ($v['shop_name'] ?? '')) ?: null,
            'verified_at' => now(),
            'check_message' => mb_substr($check['message'] . (isset($check['balance']) ? " (balance: {$check['balance']})" : ''), 0, 250),
            'updated_at' => now(),
        ];
        if ($current) {
            DB::table('sms_settings')->where('id', $current->id)->update($row);
        } else {
            DB::table('sms_settings')->insert($row + ['created_at' => now()]);
        }
        LoanSmsService::forgetSettings();

        return response()->json([
            'message' => '✅ text.lk විස්තර තහවුරු කර සුරැකුණා' . (isset($check['balance']) ? " · ශේෂය: {$check['balance']}" : '') . $testNote,
            'settings' => $this->getSettings($sms)->getData(true),
        ]);
    }

    /** Current text.lk balance, asked from text.lk each time */
    public function balance(LoanSmsService $sms): JsonResponse
    {
        return response()->json($sms->liveBalance() + ['checked_at' => now('Asia/Colombo')->format('Y-m-d H:i:s')]);
    }

    /** This month's balance SMS (who gets it / who got it) and the latest SMS sent */
    public function status(LoanSmsService $sms): JsonResponse
    {
        $period = LoanSmsService::period();
        $recipients = $sms->monthlyRecipients();
        $sent = array_flip($sms->sentKeys($period));

        $logs = [];
        $ran = false;
        if ($sms->hasLogTable()) {
            $logs = DB::table('loan_sms_logs')
                ->whereIn('kind', ['entry', 'monthly'])
                ->orderByDesc('id')->limit(150)
                ->get(['id', 'kind', 'period', 'party_type', 'party_key', 'party_name', 'phone', 'balance', 'message', 'status', 'created_at']);
            $ran = DB::table('loan_sms_logs')->where('kind', 'monthly_run')->where('period', $period)->exists();
        }

        return response()->json([
            'working' => $sms->enabled(),
            'monthly_on' => $sms->monthlyEnabled(),
            'period' => $period,
            'monthly_day' => $sms->monthlyDay(),
            'monthly_ran' => $ran,
            'recipients' => array_map(fn ($r) => [
                'key' => $r[1], 'name' => $r[2], 'phone' => $r[3], 'balance' => $r[4],
                'sent' => isset($sent["{$r[0]}:{$r[1]}"]),
            ], $recipients),
            'logs' => $logs,
        ]);
    }

    public function sendMonthly(LoanSmsService $sms): JsonResponse
    {
        $r = $sms->runMonthly();
        return response()->json($r, empty($r['error']) ? 200 : 422);
    }
}
