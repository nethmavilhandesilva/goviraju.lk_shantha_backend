<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp alerts through Meta's WhatsApp Cloud API (graph.facebook.com).
 * When a printed customer bill is changed or deleted, a Sinhala message goes to the owner's number.
 *
 * Settings are entered on the WhatsApp screen (menu → WhatsApp) and kept in whatsapp_settings
 * (access token encrypted). Meta rules:
 *  - a plain text message is delivered only within 24 hours of the owner's last message TO the
 *    business number ("customer service window");
 *  - outside that window only an approved message template is delivered. If a template name is
 *    saved, alerts are sent with that template (one body variable {{1}} = the change details).
 */
class WhatsAppService
{
    public const GRAPH = 'https://graph.facebook.com/v21.0';
    public const DEFAULT_RECIPIENT = '94702758908';

    /** @var object|false|null */
    private static $settingsCache = null;

    public function settings(): ?object
    {
        if (self::$settingsCache === null) {
            $row = Schema::hasTable('whatsapp_settings') ? DB::table('whatsapp_settings')->orderBy('id')->first() : null;
            self::$settingsCache = $row ?: false;
        }
        return self::$settingsCache ?: null;
    }

    public static function forgetSettings(): void
    {
        self::$settingsCache = null;
    }

    public function token(): string
    {
        $s = $this->settings();
        if ($s && $s->access_token) {
            try {
                return (string) Crypt::decryptString($s->access_token);
            } catch (\Throwable $e) {
                return '';
            }
        }
        return (string) env('WHATSAPP_TOKEN', '');
    }

    public function phoneNumberId(): string
    {
        return (string) ($this->settings()->phone_number_id ?? env('WHATSAPP_PHONE_NUMBER_ID', ''));
    }

    /** Owner's numbers (comma separated in settings), as 94XXXXXXXXX */
    public function recipients(): array
    {
        $raw = (string) ($this->settings()->recipients ?? env('WHATSAPP_TO', self::DEFAULT_RECIPIENT));
        return array_values(array_unique(array_filter(array_map(
            fn ($p) => LoanSmsService::normalizePhone($p),
            explode(',', $raw)
        ))));
    }

    public function templateName(): string
    {
        return trim((string) ($this->settings()->template_name ?? env('WHATSAPP_TEMPLATE', '')));
    }

    public function templateLang(): string
    {
        return trim((string) ($this->settings()->template_lang ?? 'si')) ?: 'si';
    }

    public function enabled(): bool
    {
        $s = $this->settings();
        if ($s && !$s->enabled) {
            return false;
        }
        return $this->token() !== '' && $this->phoneNumberId() !== '' && $this->recipients() !== [];
    }

    /** Checks a token + phone number id with Meta: ['ok' => true|false|null, 'message' => ..., 'number' => ...] */
    public static function check(string $token, string $phoneNumberId): array
    {
        try {
            $res = Http::timeout(15)->withToken($token)->acceptJson()
                ->get(self::GRAPH . '/' . rawurlencode($phoneNumberId), ['fields' => 'display_phone_number,verified_name,quality_rating']);
            $body = $res->json() ?? [];
            if ($res->successful() && !empty($body['id'])) {
                $name = trim(($body['verified_name'] ?? '') . ' ' . ($body['display_phone_number'] ?? ''));
                return ['ok' => true, 'message' => 'Meta accepted the token' . ($name ? " · {$name}" : ''), 'number' => $body['display_phone_number'] ?? null];
            }
            $err = $body['error']['message'] ?? mb_substr($res->body(), 0, 200);
            return ['ok' => in_array($res->status(), [400, 401, 403, 404], true) ? false : null, 'message' => "Meta: {$err}"];
        } catch (\Throwable $e) {
            return ['ok' => null, 'message' => 'Could not reach Meta: ' . $e->getMessage()];
        }
    }

    /** WhatsApp template variables may not contain new lines, tabs or more than 4 spaces in a row */
    private static function oneLine(string $text): string
    {
        $t = preg_replace('/\s*\n\s*/u', ' | ', trim($text));
        return mb_substr(preg_replace('/[ \t]{2,}/u', ' ', $t), 0, 1000);
    }

    /**
     * Sends one message: the saved template (if any), otherwise plain text.
     * Returns [ok, responseText]. $overrides: token / phone_number_id / template_name / template_lang to test unsaved settings.
     */
    public function sendTo(string $phone, string $text, array $overrides = []): array
    {
        $token = $overrides['token'] ?? $this->token();
        $numberId = $overrides['phone_number_id'] ?? $this->phoneNumberId();
        $template = array_key_exists('template_name', $overrides) ? (string) $overrides['template_name'] : $this->templateName();
        $lang = $overrides['template_lang'] ?? $this->templateLang();

        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $phone];
        if ($template !== '') {
            $payload['type'] = 'template';
            $payload['template'] = [
                'name' => $template,
                'language' => ['code' => $lang],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [['type' => 'text', 'text' => self::oneLine($text)]],
                ]],
            ];
        } else {
            $payload['type'] = 'text';
            $payload['text'] = ['preview_url' => false, 'body' => mb_substr($text, 0, 4000)];
        }

        try {
            $res = Http::timeout(20)->withToken($token)->acceptJson()
                ->post(self::GRAPH . '/' . rawurlencode($numberId) . '/messages', $payload);
            $body = $res->json() ?? [];
            $ok = $res->successful() && !empty($body['messages'][0]['id']);
            return [$ok, mb_substr($res->body(), 0, 1000)];
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    private function log(string $kind, string $phone, string $text, bool $ok, string $resp): void
    {
        if (!Schema::hasTable('whatsapp_logs')) {
            return;
        }
        DB::table('whatsapp_logs')->insert([
            'kind' => $kind, 'phone' => $phone, 'message' => $text,
            'status' => $ok ? 'sent' : 'failed', 'response' => $resp,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Sends the message to every owner number now and logs it */
    public function notify(string $kind, string $text): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        if (!$this->enabled()) {
            return $out;
        }
        foreach ($this->recipients() as $phone) {
            [$ok, $resp] = $this->sendTo($phone, $text);
            $this->log($kind, $phone, $text, $ok, $resp);
            $out[$ok ? 'sent' : 'failed']++;
            if (!$ok) {
                Log::warning('WhatsApp alert failed', ['phone' => $phone, 'response' => $resp]);
            }
        }
        return $out;
    }

    /** Sends after the HTTP response, so saving a bill is never slowed down by Meta */
    public function notifyLater(string $kind, string $text): void
    {
        if (!$this->enabled()) {
            return;
        }
        app()->terminating(function () use ($kind, $text) {
            try {
                $this->notify($kind, $text);
            } catch (\Throwable $e) {
                Log::error('WhatsApp alert failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * Free "click to chat" link (wa.me) with the message filled in, for the first owner number.
     * Works without Meta: the cashier clicks it and presses send in WhatsApp.
     */
    public function clickToChat(string $text): ?array
    {
        $phone = $this->recipients()[0] ?? null;
        if (!$phone) {
            return null;
        }
        return ['phone' => $phone, 'text' => $text, 'url' => 'https://wa.me/' . $phone . '?text=' . rawurlencode($text)];
    }

    // ------------------------------------------------ printed bill alerts (Sinhala)

    private static function num($v, int $dec = 2): string
    {
        return number_format((float) $v, $dec);
    }

    private static function row(array $r): string
    {
        return ($r['item_name'] ?? $r['item_code'] ?? '') . ' (' . ($r['item_code'] ?? '') . ')'
            . ' · බර ' . self::num($r['weight'] ?? 0)
            . ' · මලු ' . self::num($r['packs'] ?? 0, 0)
            . ' · මිල ' . self::num($r['price_per_kg'] ?? 0)
            . ' · කුලිය ' . self::num($r['Kuliya'] ?? 0)
            . ' · එකතුව රු. ' . self::num($r['total'] ?? 0);
    }

    /** A printed bill line was changed */
    public function billChangedMessage(array $before, array $after): string
    {
        $diff = (float) ($after['total'] ?? 0) - (float) ($before['total'] ?? 0);
        return implode("\n", [
            '⚠️ මුද්‍රිත බිල්පතක් වෙනස් කරන ලදී',
            'වේලාව: ' . Carbon::now('Asia/Colombo')->format('Y-m-d h:i A'),
            'බිල් අංකය: ' . ($after['bill_no'] ?? $before['bill_no'] ?? '-'),
            'ගනුදෙනුකරු: ' . ($after['customer_code'] ?? $before['customer_code'] ?? '-'),
            'සැපයුම්කරු: ' . ($after['supplier_code'] ?? $before['supplier_code'] ?? '-'),
            'පෙර: ' . self::row($before),
            'පසු: ' . self::row($after),
            'එකතුවේ වෙනස: ' . ($diff >= 0 ? '+' : '−') . 'රු. ' . self::num(abs($diff)),
        ]);
    }

    /** A printed bill line was deleted */
    public function billDeletedMessage(array $sale): string
    {
        return implode("\n", [
            '❌ මුද්‍රිත බිල්පතකින් අයිතමයක් මකා දමන ලදී',
            'වේලාව: ' . Carbon::now('Asia/Colombo')->format('Y-m-d h:i A'),
            'බිල් අංකය: ' . ($sale['bill_no'] ?? '-'),
            'ගනුදෙනුකරු: ' . ($sale['customer_code'] ?? '-'),
            'සැපයුම්කරු: ' . ($sale['supplier_code'] ?? '-'),
            'මකූ අයිතමය: ' . self::row($sale),
        ]);
    }
}
