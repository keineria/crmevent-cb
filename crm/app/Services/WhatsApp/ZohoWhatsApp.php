<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends a WhatsApp template message through Zoho CPaaS (https://www.zoho.com/cpaas/whatsapp-business-api.html).
 *
 * WhatsApp only lets a business start a conversation with a template approved by Meta. Ours has three fields:
 * nombre, salida and mensaje (see TEMPLATE, the text to register in Zoho).
 */
class ZohoWhatsApp
{
    public const TEMPLATE = 'Hola {{nombre}}, te escribimos de Colombia Birdfair sobre tu salida {{salida}}. {{mensaje}} Si tienes dudas, responde este mensaje.';

    private const URL = 'https://cpaas.zoho.com/v1.1/whatsapp';

    /** Zoho takes up to 1,000 characters in all the fields together. */
    public const MAX_MESSAGE = 600;

    public function __construct(private readonly WhatsAppSettings $settings) {}

    /**
     * @return string|null Zoho's id of the request.
     *
     * @throws RuntimeException With the reason, in words staff can act on.
     */
    public function send(string $to, string $name, string $trip, string $message): ?string
    {
        $config = $this->settings->get();
        if (! $config['token'] || ! $config['sender'] || ! $config['template']) {
            throw new RuntimeException('Falta configurar WhatsApp en Configuración › WhatsApp.');
        }

        try {
            $response = Http::withHeaders(['Authorization' => $this->authorization($config['token'])])
                ->acceptJson()->asJson()->timeout(20)
                ->post(self::URL, [
                    'from' => $config['sender'],
                    'to' => $to,
                    'template_key' => $config['template'],
                    'merge_info' => [
                        'nombre' => $this->field($name, 60),
                        'salida' => $this->field($trip, 120),
                        // The template goes on after this field: close the sentence.
                        'mensaje' => preg_replace('/(?<![.!?…])$/u', '.', $this->field($message, self::MAX_MESSAGE), 1),
                    ],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Zoho no respondió. No sabemos si el mensaje salió; revisa en Zoho antes de reintentar.');
        }

        if ($response->failed() || $response->json('error')) {
            throw new RuntimeException($this->reason($response));
        }

        $id = $response->json('request_id') ?? $response->json('data.0.message_id') ?? $response->json('data.message_id');

        return is_scalar($id) ? Str::limit((string) $id, 180, '') : null;
    }

    /** Zoho shows the key both alone and with its prefix; either one can be pasted. */
    private function authorization(string $token): string
    {
        return str_contains($token, ' ') ? $token : "Zoho-enczapikey {$token}";
    }

    /** Template fields can't have line breaks, tabs or long runs of spaces. */
    private function field(string $value, int $max): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', $value)), $max, '');
    }

    private function reason(Response $response): string
    {
        $details = $response->json('error.details.0.message') ?? $response->json('error.details.0.target');
        $text = collect([$response->json('error.message'), $details, $response->json('error.code')])
            ->filter(fn ($v) => is_string($v) && $v !== '')->unique()->implode(' · ');

        return Str::limit("Zoho respondió {$response->status()}: ".($text ?: $response->body() ?: 'sin explicación'), 480);
    }
}
