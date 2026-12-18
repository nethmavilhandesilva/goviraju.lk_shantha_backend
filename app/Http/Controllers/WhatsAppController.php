<?php

namespace App\Http\Controllers;

use App\Services\LoanSmsService;
use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** WhatsApp screen: Meta Cloud API settings, test message and the message log. */
class WhatsAppController extends Controller
{
    public function getSettings(WhatsAppService $wa): JsonResponse
    {
        $s = $wa->settings();
        $token = $wa->token();
        return response()->json([
            'ready' => Schema::hasTable('whatsapp_settings'),
            'configured' => $token !== '' && $wa->phoneNumberId() !== '',
            'working' => $wa->enabled(),
            'token_masked' => $token !== '' ? (mb_substr($token, 0, 6) . str_repeat('•', 8) . mb_substr($token, -4)) : '',
            'phone_number_id' => $wa->phoneNumberId(),
            'recipients' => $s->recipients ?? '0' . substr(WhatsAppService::DEFAULT_RECIPIENT, 2),
            'template_name' => $wa->templateName(),
            'template_lang' => $wa->templateLang(),
            'enabled' => (bool) ($s->enabled ?? true),
            'verified_at' => $s->verified_at ?? null,
            'check_message' => $s->check_message ?? null,
        ]);
    }

    public function saveSettings(Request $request, WhatsAppService $wa): JsonResponse
    {
        if (!Schema::hasTable('whatsapp_settings')) {
            return response()->json(['message' => 'Database update pending (whatsapp_settings). Wait for the deploy to finish.'], 422);
        }
        $v = $request->validate([
            'access_token' => 'nullable|string|max:1000',
            'phone_number_id' => 'required|string|max:50',
            'recipients' => 'required|string|max:255',
            'template_name' => 'nullable|string|max:100',
            'template_lang' => 'nullable|string|max:10',
            'enabled' => 'boolean',
            'send_test' => 'boolean',
        ], [
            'phone_number_id.required' => 'Phone number ID ඇතුළත් කරන්න (Meta → WhatsApp → API Setup)',
            'recipients.required' => 'පණිවිඩ ලැබිය යුතු WhatsApp අංකය ඇතුළත් කරන්න',
        ]);

        $token = trim((string) ($v['access_token'] ?? '')) ?: $wa->token();
        if ($token === '') {
            return response()->json(['message' => 'Meta access token ඇතුළත් කරන්න', 'errors' => ['access_token' => ['Access token ඇතුළත් කරන්න']]], 422);
        }
        $numbers = array_filter(array_map('trim', explode(',', $v['recipients'])));
        $bad = array_filter($numbers, fn ($p) => !LoanSmsService::normalizePhone($p));
        if (!$numbers || $bad) {
            return response()->json(['message' => 'වැරදි WhatsApp අංකයක්: ' . implode(', ', $bad ?: ['-']) . ' (උදා: 0702758908)'], 422);
        }
        $numberId = trim($v['phone_number_id']);

        $check = WhatsAppService::check($token, $numberId);
        if ($check['ok'] === false) {
            return response()->json(['message' => 'වැරදි Meta විස්තර: ' . $check['message']], 422);
        }
        if ($check['ok'] === null) {
            return response()->json(['message' => 'Meta සමඟ තහවුරු කළ නොහැකි විය: ' . $check['message']], 422);
        }

        $template = trim((string) ($v['template_name'] ?? ''));
        $lang = trim((string) ($v['template_lang'] ?? 'si')) ?: 'si';
        $testNote = '';
        if (!empty($v['send_test'])) {
            $first = LoanSmsService::normalizePhone(reset($numbers));
            [$ok, $resp] = $wa->sendTo($first, "✅ පරීක්ෂණ පණිවිඩය\nමුද්‍රිත බිල්පත් වෙනස් කළ විට WhatsApp පණිවිඩ මෙම අංකයට ලැබේ.", [
                'token' => $token, 'phone_number_id' => $numberId, 'template_name' => $template, 'template_lang' => $lang,
            ]);
            if (!$ok) {
                $msg = json_decode($resp, true)['error']['message'] ?? $resp;
                return response()->json(['message' => 'පරීක්ෂණ පණිවිඩය අසාර්ථකයි: ' . mb_substr((string) $msg, 0, 300)], 422);
            }
            $testNote = " · පරීක්ෂණ පණිවිඩය {$first} ට යැව්වා";
        }

        $row = [
            'access_token' => Crypt::encryptString($token),
            'phone_number_id' => $numberId,
            'recipients' => implode(',', $numbers),
            'template_name' => $template !== '' ? $template : null,
            'template_lang' => $lang,
            'enabled' => (bool) ($v['enabled'] ?? true),
            'verified_at' => now(),
            'check_message' => mb_substr($check['message'], 0, 250),
            'updated_at' => now(),
        ];
        $current = $wa->settings();
        if ($current) {
            DB::table('whatsapp_settings')->where('id', $current->id)->update($row);
        } else {
            DB::table('whatsapp_settings')->insert($row + ['created_at' => now()]);
        }
        WhatsAppService::forgetSettings();

        return response()->json([
            'message' => '✅ Meta විස්තර තහවුරු කර සුරැකුණා · ' . $check['message'] . $testNote,
            'settings' => $this->getSettings($wa)->getData(true),
        ]);
    }

    public function logs(): JsonResponse
    {
        $logs = Schema::hasTable('whatsapp_logs')
            ? DB::table('whatsapp_logs')->orderByDesc('id')->limit(100)->get(['id', 'kind', 'phone', 'message', 'status', 'response', 'created_at'])
            : [];
        return response()->json(['logs' => $logs]);
    }
}
