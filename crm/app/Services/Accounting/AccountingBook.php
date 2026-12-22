<?php

namespace App\Services\Accounting;

use App\Models\CheckIn;
use App\Models\EventActivity;
use App\Models\Registration;
use App\Models\RegistrationActivity;
use App\Models\RegistrationParticipant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Contabilidad: every purchase in the order it was paid, with who to bill, what was bought, where the money came
 * in and whether the invoice went out. Reads the mirrored orders; the only thing it writes is the invoice follow-up.
 */
class AccountingBook
{
    /** Order states the accountant can list. Pending checkouts and failed payments never brought money in. */
    public const STATUS_GROUPS = [
        'pagadas' => 'Pagadas',
        'en-espera' => 'Pagadas por revisar (en espera)',
        'reembolsadas' => 'Reembolsadas o canceladas después de pagar',
        'todas' => 'Todas las que tuvieron pago',
    ];

    public const INVOICE_FILTERS = [
        'pendientes' => 'Factura pendiente',
        'enviadas' => 'Factura enviada',
        'todas' => 'Con y sin factura',
    ];

    /** Value of the gateway filter for orders without payment data. */
    public const NO_GATEWAY = 'sin-dato';

    /** Fields of the invoice data the accountant can correct. */
    public const PARTY_FIELDS = [
        'name' => 'Nombre o razón social',
        'document_type' => 'Tipo de documento',
        'document_number' => 'Número de documento o NIT',
        'email' => 'Correo para la factura',
        'phone' => 'Teléfono',
        'address' => 'Dirección',
        'city' => 'Ciudad',
        'state' => 'Departamento o estado',
        'country' => 'País',
    ];

    /** Short names, as they go on an invoice. */
    private const DOCUMENT_TYPES = ['cc' => 'CC', 'ce' => 'CE', 'ti' => 'TI', 'nit' => 'NIT', 'passport' => 'Pasaporte', 'pp' => 'Pasaporte', 'dni' => 'DNI', 'other' => 'Otro documento'];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function query(array $filters): Builder
    {
        $tz = CheckIn::TIMEZONE;
        $paidAt = 'COALESCE(registrations.paid_at, registrations.ordered_at)';

        return Registration::query()
            ->where(fn (Builder $q) => match ($filters['estado'] ?? 'pagadas') {
                'en-espera' => $q->where('status', 'on-hold'),
                'reembolsadas' => $this->refunded($q),
                'todas' => $q->whereIn('status', [...Registration::PAID_STATUSES, 'on-hold'])->orWhere(fn (Builder $r) => $this->refunded($r)),
                default => $q->whereIn('status', Registration::PAID_STATUSES),
            })
            ->when($filters['edicion'] ?? null, fn (Builder $q, $year) => $q->where('edition_year', (int) $year))
            ->when($filters['desde'] ?? null, fn (Builder $q, $d) => $q->whereRaw("{$paidAt} >= ?", [Carbon::parse($d, $tz)->startOfDay()->utc()]))
            ->when($filters['hasta'] ?? null, fn (Builder $q, $d) => $q->whereRaw("{$paidAt} <= ?", [Carbon::parse($d, $tz)->endOfDay()->utc()]))
            ->when(($filters['factura'] ?? 'todas') === 'pendientes', fn (Builder $q) => $q->whereNull('invoice_sent_at'))
            ->when(($filters['factura'] ?? 'todas') === 'enviadas', fn (Builder $q) => $q->whereNotNull('invoice_sent_at'))
            ->when($filters['pasarela'] ?? null, fn (Builder $q, string $g) => $g === self::NO_GATEWAY
                ? $q->where(fn (Builder $w) => $w->whereNull('payment_method')->orWhere('payment_method', ''))
                : $q->where('payment_method', $g))
            ->when($filters['q'] ?? null, function (Builder $query, string $term) {
                $like = "%{$term}%";
                $query->where(fn (Builder $q) => $q
                    ->where('number', 'like', $like)
                    ->orWhere('transaction_id', 'like', $like)
                    ->orWhere('invoice_number', 'like', $like)
                    ->orWhere('billing', 'like', $like)
                    ->orWhere('invoice_data', 'like', $like)
                    ->orWhereHas('participants', fn (Builder $p) => $p
                        ->where('full_name', 'like', $like)
                        ->orWhere('document_number', 'like', $like)
                        ->orWhere('email', 'like', $like)));
            })
            ->orderByRaw("{$paidAt} ".(($filters['orden'] ?? 'asc') === 'desc' ? 'desc' : 'asc'))
            ->orderBy('id', ($filters['orden'] ?? 'asc') === 'desc' ? 'desc' : 'asc');
    }

    /** Refunded, or cancelled after the payment went through. */
    private function refunded(Builder $q): Builder
    {
        return $q->where(fn (Builder $r) => $r->where('status', 'refunded')->orWhere(fn (Builder $c) => $c->where('status', 'cancelled')->whereNotNull('paid_at')));
    }

    /**
     * Relations an entry needs, for eager loading.
     *
     * @return array<int|string, mixed>
     */
    public static function with(): array
    {
        return [
            'participants' => fn ($q) => $q->orderBy('id'),
            'participants.activities',
            'invoiceSender:id,name',
        ];
    }

    /**
     * Totals of the listed orders, and how much came in through each gateway.
     *
     * @return array{orders: int, total: float, refunded: float, net: float, invoiced: int, invoiced_total: float, pending: int, pending_total: float, missing_payment: int, gateways: list<array{key: string, filter: string, label: string, detail: string|null, orders: int, total: float}>}
     */
    public function summary(Builder $query): array
    {
        $rows = (clone $query)->reorder()->get(['id', 'status', 'total', 'refunded_total', 'payment_method', 'payment_method_title', 'payment_synced_at', 'invoice_sent_at']);

        $gateways = $rows
            ->groupBy(fn (Registration $r) => $r->payment_method ?: ($r->payment_synced_at ? self::NO_GATEWAY : 'sin-traer'))
            ->map(function (Collection $group, string $key) {
                $first = $group->first();
                $titles = $group->pluck('payment_method_title')->filter()->unique()->values();

                return [
                    'key' => $key,
                    'filter' => $first->payment_method ?: self::NO_GATEWAY,
                    'label' => match ($key) {
                        'sin-traer' => 'Sin traer del plugin',
                        self::NO_GATEWAY => 'Sin pasarela (cortesías, valor $0 o sin dato)',
                        default => self::gatewayLabel($first->payment_method, $first->payment_method_title, true),
                    },
                    'detail' => in_array($key, ['sin-traer', self::NO_GATEWAY], true) ? null : ($titles->implode(' · ') ?: $key),
                    'orders' => $group->count(),
                    'total' => round((float) $group->sum('total') - (float) $group->sum('refunded_total'), 2),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        $total = (float) $rows->sum('total');
        $refunded = (float) $rows->sum('refunded_total');
        [$sent, $pending] = $rows->partition(fn (Registration $r) => $r->invoice_sent_at !== null);

        return [
            'orders' => $rows->count(),
            'total' => round($total, 2),
            'refunded' => round($refunded, 2),
            'net' => round($total - $refunded, 2),
            'invoiced' => $sent->count(),
            'invoiced_total' => round((float) $sent->sum('total'), 2),
            'pending' => $pending->count(),
            'pending_total' => round((float) $pending->sum('total'), 2),
            'missing_payment' => $rows->whereNull('payment_synced_at')->count(),
            'gateways' => $gateways,
        ];
    }

    /**
     * Everything shown for one purchase.
     *
     * @return array<string, mixed>
     */
    public function entry(Registration $r): array
    {
        $lines = $this->lines($r);
        $details = $r->payment_details ?? [];

        return [
            'id' => $r->id,
            'number' => $r->number,
            'wc_order_id' => $r->wc_order_id,
            'status' => $r->status,
            'status_label' => Registration::STATUS_LABELS[$r->status] ?? $r->status,
            'paid_at' => ($r->paid_at ?? $r->ordered_at)?->toIso8601String(),
            'ordered_at' => $r->ordered_at?->toIso8601String(),
            'edition_year' => $r->edition_year,
            'currency' => $r->currency,
            'total' => (float) $r->total,
            'refunded' => (float) ($r->refunded_total ?? 0),
            'subtotal' => round(array_sum(array_column($lines, 'price')), 2),
            'discount' => round(array_sum(array_column($lines, 'discount')), 2),
            'party' => $this->party($r),
            'buyer_contact_id' => $r->buyer_contact_id,
            'lines' => $lines,
            'payment' => [
                'synced' => $r->payment_synced_at !== null,
                'gateway' => self::gatewayLabel($r->payment_method, $r->payment_method_title, $r->payment_synced_at !== null, (float) $r->total),
                'method' => $r->payment_method,
                'title' => $r->payment_method_title,
                'transaction_id' => $r->transaction_id,
                'references' => $details['references'] ?? [],
                'original' => ($details['original_title'] ?? null) ?: ($details['original_method'] ?? null),
                'created_via' => $details['created_via'] ?? null,
                'note' => $details['customer_note'] ?? null,
                'tax_total' => $details['tax_total'] ?? null,
            ],
            'invoice' => [
                'sent' => $r->invoice_sent_at !== null,
                'sent_at' => $r->invoice_sent_at?->toIso8601String(),
                'by' => $r->invoiceSender?->name,
                'number' => $r->invoice_number,
                'note' => $r->invoice_note,
            ],
        ];
    }

    /**
     * Who to bill: the checkout's billing data, the document from an extra checkout field or else from the buyer's
     * participant row, and whatever the accountant corrected on top (kept apart, the order is never changed).
     *
     * @return array<string, mixed>
     */
    public function party(Registration $r): array
    {
        $b = $r->billing ?? [];
        $buyer = $this->buyer($r);
        [$docType, $docNumber, $docFrom] = $this->document($b['extra'] ?? [], $buyer);

        $original = [
            'name' => trim(($b['first_name'] ?? '').' '.($b['last_name'] ?? '')) ?: ($buyer?->full_name ?? ''),
            'company' => $b['company'] ?? '',
            'document_type' => $docType,
            'document_number' => $docNumber,
            'email' => ($b['email'] ?? '') ?: ($buyer?->email ?? ''),
            'phone' => ($b['phone'] ?? '') ?: ($buyer?->whatsapp ?? ''),
            'address' => trim(($b['address_1'] ?? '').' '.($b['address_2'] ?? '')),
            'postcode' => $b['postcode'] ?? '',
            'city' => isset($b['city']) ? Str::title(Str::lower($b['city'])) : '',
            'state' => ($b['state_name'] ?? '') ?: ($b['state'] ?? ''),
            'country' => ($b['country_name'] ?? '') ?: ($b['country'] ?? ''),
        ];
        $edited = array_filter($r->invoice_data ?? [], fn ($v) => filled($v));
        $party = [...$original, ...$edited];

        return [
            ...$party,
            'document_label' => $party['document_type'] ? (self::DOCUMENT_TYPES[Str::lower($party['document_type'])] ?? Str::upper($party['document_type'])) : '',
            'document_from' => isset($edited['document_number']) ? 'edited' : $docFrom,
            'edited' => array_keys($edited),
            'original' => $original,
            'extra' => $b['extra'] ?? [],
        ];
    }

    /**
     * The participant row of the person who paid (same email or name as the billing data), or the first one.
     */
    private function buyer(Registration $r): ?RegistrationParticipant
    {
        $b = $r->billing ?? [];
        $email = Str::lower(trim($b['email'] ?? ''));
        $name = Str::lower(Str::ascii(trim(($b['first_name'] ?? '').' '.($b['last_name'] ?? ''))));

        return $r->participants->first(fn (RegistrationParticipant $p) => $email !== '' && Str::lower((string) $p->email) === $email)
            ?? $r->participants->first(fn (RegistrationParticipant $p) => $name !== '' && Str::lower(Str::ascii($p->full_name)) === $name)
            ?? $r->participants->first();
    }

    /**
     * @param  array<string, string>  $extra
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function document(array $extra, ?RegistrationParticipant $buyer): array
    {
        $type = $number = '';
        foreach ($extra as $key => $value) {
            $isDoc = (bool) preg_match('/(document|documento|dni|nit|cedula|identifica|tax_?id|vat)/i', $key);
            if ($isDoc && preg_match('/(type|tipo)/i', $key)) {
                $type = $type ?: $value;
            } elseif ($isDoc) {
                $number = $number ?: $value;
                if (preg_match('/(^|_)nit($|_)/i', $key) && $type === '') {
                    $type = 'nit';
                }
            }
        }
        if ($number !== '') {
            return [$type, $number, 'checkout'];
        }

        if ($buyer?->document_number) {
            return [(string) $buyer->document_type, (string) $buyer->document_number, 'participant'];
        }

        return ['', '', null];
    }

    /**
     * What was bought: each activity still held in the order, and the difference with what was paid when the
     * activities changed afterwards (switching to a cheaper outing gives no refund) or a different amount was accepted.
     *
     * @return list<array{participant: string, document: string, concept: string, type: string, date: string|null, price: float, discount: float, total: float, discount_label: string|null}>
     */
    private function lines(Registration $r): array
    {
        $lines = [];
        foreach ($r->participants as $p) {
            foreach ($p->activities as $a) {
                if (! in_array($a->status, RegistrationActivity::ACTIVE_STATUSES, true)) {
                    continue;
                }
                $lines[] = [
                    'participant' => $p->full_name,
                    'document' => trim(Str::upper((string) $p->document_type).' '.$p->document_number),
                    'concept' => $a->name ?: 'Actividad',
                    'type' => EventActivity::TYPE_LABELS[$a->type] ?? (string) $a->type,
                    'date' => $a->event_date?->toDateString(),
                    'price' => (float) $a->price,
                    'discount' => (float) $a->discount,
                    'total' => (float) $a->total,
                    'discount_label' => $a->discount_label,
                ];
            }
        }

        $difference = round((float) $r->total - array_sum(array_column($lines, 'total')), 2);
        if (abs($difference) >= 1) {
            $lines[] = [
                'participant' => '',
                'document' => '',
                'concept' => $difference > 0
                    ? 'Ajuste: valor pagado por actividades que se cambiaron o retiraron (sin reembolso)'
                    : 'Ajuste: el pedido se pagó por un valor menor al de sus actividades',
                'type' => 'Ajuste',
                'date' => null,
                'price' => $difference,
                'discount' => 0.0,
                'total' => $difference,
                'discount_label' => null,
            ];
        }

        return $lines;
    }

    /**
     * Readable name of where the money came in.
     */
    public static function gatewayLabel(?string $method, ?string $title, bool $synced, float $total = 1): string
    {
        $code = Str::lower((string) $method);

        return match (true) {
            $code === '' && ! $synced => 'Sin traer del plugin',
            $code === '' && $total == 0 => 'Sin pago (valor $0)',
            $code === '' => $title ?: 'Sin pasarela',
            str_contains($code, 'wompi') => 'Wompi',
            str_contains($code, 'payu') => 'PayU',
            $code === 'evr_external' => 'Pago externo',
            $code === 'bacs' => 'Transferencia bancaria',
            $code === 'cod' => 'Pago contra entrega',
            $code === 'cheque' => 'Cheque',
            default => $title ?: (string) $method,
        };
    }
}
