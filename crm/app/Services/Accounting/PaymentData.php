<?php

namespace App\Services\Accounting;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Reads what EVR CRM Bridge 1.3+ reports about how an order was paid and who it is billed to. Older bridges send
 * neither, and then nothing here changes what the CRM already has.
 */
final class PaymentData
{
    /** Billing keys kept on the registration (the first ten were already mirrored before Contabilidad). */
    public const BILLING_KEYS = [
        'first_name', 'last_name', 'company', 'email', 'phone', 'city', 'state', 'state_name', 'country', 'country_name',
        'address_1', 'address_2', 'postcode', 'extra',
    ];

    /** Billing keys that only bridge 1.3+ sends. */
    public const NEW_BILLING_KEYS = ['address_1', 'address_2', 'postcode', 'extra'];

    /**
     * @param  array<string, mixed>  $order  An item of GET /orders.
     * @return array<string, mixed>
     */
    public static function billing(array $order): array
    {
        $billing = Arr::only($order['billing'] ?? [], self::BILLING_KEYS);

        if (isset($billing['extra'])) {
            $billing['extra'] = self::strings($billing['extra'], 20);
            if ($billing['extra'] === []) {
                unset($billing['extra']);
            }
        }

        return $billing;
    }

    public static function hasPayment(array $order): bool
    {
        return isset($order['payment']) && is_array($order['payment']);
    }

    /**
     * Registration columns for the payment, or nothing when the bridge doesn't send it yet.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    public static function attributes(array $order): array
    {
        if (! self::hasPayment($order)) {
            return [];
        }
        $p = $order['payment'];

        $details = array_filter([
            'created_via' => self::text($p['created_via'] ?? null, 40),
            'customer_note' => self::text($p['customer_note'] ?? null, 1000),
            'tax_total' => is_numeric($p['tax_total'] ?? null) && (float) $p['tax_total'] != 0 ? (float) $p['tax_total'] : null,
            'completed_at' => self::text($p['completed_at'] ?? null, 40),
            'original_method' => self::text($p['original_method'] ?? null, 80),
            'original_title' => self::text($p['original_title'] ?? null, 150),
            'references' => self::strings($p['references'] ?? [], 10) ?: null,
        ], fn ($v) => $v !== null);

        return [
            'payment_method' => self::text($p['method'] ?? null, 80),
            'payment_method_title' => self::text($p['method_title'] ?? null, 150),
            'transaction_id' => self::text($p['transaction_id'] ?? null, 150),
            'payment_details' => $details ?: null,
            'refunded_total' => is_numeric($p['refunded_total'] ?? null) ? (float) $p['refunded_total'] : 0,
            'payment_synced_at' => now(),
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : Str::limit($value, $max, '');
    }

    /**
     * @return array<string, string>
     */
    private static function strings(mixed $values, int $max): array
    {
        if (! is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $key => $value) {
            $text = self::text($value, 200);
            if ($text !== null && is_string($key) && $key !== '') {
                $out[Str::limit($key, 60, '')] = $text;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }
}
