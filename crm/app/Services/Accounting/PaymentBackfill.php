<?php

namespace App\Services\Accounting;

use App\Models\PluginConnection;
use App\Models\Registration;
use App\Services\Plugin\EvrClient;
use Illuminate\Support\Arr;

/**
 * Brings the payment and billing details of the orders already in the CRM from the plugin (bridge 1.3+). It only
 * writes the Contabilidad columns and the billing keys the CRM didn't have: participants, activities, contacts and
 * fair history stay exactly as they are, and orders deleted in WordPress are left for the hourly check to handle.
 */
class PaymentBackfill
{
    /** Orders asked per request, the bridge's limit. */
    private const CHUNK = 100;

    /**
     * @param  bool  $all  Also refresh orders that already have payment data.
     * @return array{checked: int, updated: int, outdated: int}
     */
    public function run(PluginConnection $connection, bool $all = false, ?EvrClient $client = null): array
    {
        $client ??= EvrClient::for($connection);
        $result = ['checked' => 0, 'updated' => 0, 'outdated' => 0];

        $ids = Registration::query()
            ->when(! $all, fn ($q) => $q->whereNull('payment_synced_at'))
            ->orderBy('id')
            ->pluck('wc_order_id');

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $batch = $client->lookupOrders($chunk->map(fn ($id) => (int) $id)->values()->all());

            foreach ($batch['data'] as $order) {
                $result['checked']++;
                if (! PaymentData::hasPayment($order)) {
                    // The site still runs bridge 1.2 or older.
                    $result['outdated']++;

                    continue;
                }

                $registration = Registration::firstWhere('wc_order_id', (int) ($order['id'] ?? 0));
                if (! $registration) {
                    continue;
                }

                // Add the billing keys that were missing; never overwrite what is already there.
                $billing = $registration->billing ?? [];
                foreach (Arr::only(PaymentData::billing($order), PaymentData::NEW_BILLING_KEYS) as $key => $value) {
                    if (! array_key_exists($key, $billing) || blank($billing[$key])) {
                        $billing[$key] = $value;
                    }
                }

                $registration->forceFill([...PaymentData::attributes($order), 'billing' => $billing])->save();
                $result['updated']++;
            }

            // If the bridge is old, every order answers the same: no need to ask for the rest.
            if ($result['updated'] === 0 && $result['outdated'] > 0) {
                break;
            }
        }

        return $result;
    }
}
