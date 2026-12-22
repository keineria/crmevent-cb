<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Registration;

/**
 * Paid orders placed after a campaign's email by the people who got it (as buyer or as participant). It shows what
 * happened after the email, not that the email caused it: some would have bought anyway.
 */
class CampaignSales
{
    public const DAYS = 14;

    /**
     * @return array{orders: int, people: int, total: float, days: int}
     */
    public function after(Campaign $campaign): array
    {
        $sentAt = $campaign->recipients()->where('status', CampaignRecipient::SENT)->whereNotNull('contact_id')->whereNotNull('sent_at')
            ->get(['contact_id', 'sent_at'])->mapWithKeys(fn (CampaignRecipient $r) => [$r->contact_id => $r->sent_at]);
        $result = ['orders' => 0, 'people' => 0, 'total' => 0.0, 'days' => self::DAYS];

        if ($sentAt->isEmpty()) {
            return $result;
        }

        $people = [];
        $orders = Registration::query()
            ->whereIn('status', Registration::PAID_STATUSES)
            ->whereBetween('ordered_at', [$sentAt->min(), $sentAt->max()->copy()->addDays(self::DAYS)])
            ->with('participants:id,registration_id,contact_id')
            ->get(['id', 'buyer_contact_id', 'ordered_at', 'total']);

        foreach ($orders as $order) {
            $reached = collect([$order->buyer_contact_id, ...$order->participants->pluck('contact_id')])->filter()->unique()
                ->filter(fn (int $id) => $sentAt->has($id) && $order->ordered_at->between($sentAt[$id], $sentAt[$id]->copy()->addDays(self::DAYS)));

            if ($reached->isNotEmpty()) {
                $result['orders']++;
                $result['total'] += (float) $order->total;
                $people += array_flip($reached->all());
            }
        }
        $result['people'] = count($people);

        return $result;
    }
}
