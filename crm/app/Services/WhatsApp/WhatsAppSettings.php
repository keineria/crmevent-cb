<?php

namespace App\Services\WhatsApp;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Crypt;

/**
 * Zoho CPaaS account for WhatsApp, from Configuración › WhatsApp. It is used only after a test message goes out with
 * the exact values saved; changing any of them asks for a new test.
 */
class WhatsAppSettings
{
    private const KEY = 'whatsapp.zoho';

    /**
     * @return array{token: ?string, sender: ?string, template: ?string, verified_at: ?string}
     */
    public function get(): array
    {
        $raw = AppSetting::get(self::KEY);
        $saved = $raw ? json_decode(Crypt::decryptString($raw), true) : [];

        return $saved + ['token' => null, 'sender' => null, 'template' => null, 'verified_at' => null];
    }

    public function active(): bool
    {
        return $this->get()['verified_at'] !== null;
    }

    /** An empty token keeps the saved one. */
    public function save(?string $token, string $sender, string $template): void
    {
        $before = $this->get();
        $next = ['token' => $token ?: $before['token'], 'sender' => $sender, 'template' => $template];
        $same = array_intersect_key($before, $next) == $next;
        $this->write($next + ['verified_at' => $same ? $before['verified_at'] : null]);
    }

    public function markVerified(bool $ok): void
    {
        $this->write(['verified_at' => $ok ? now()->toIso8601String() : null] + $this->get());
    }

    /** @param array<string, mixed> $values */
    private function write(array $values): void
    {
        AppSetting::put(self::KEY, Crypt::encryptString(json_encode($values)));
    }
}
