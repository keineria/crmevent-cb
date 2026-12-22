<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactEdition;
use App\Models\EventActivity;
use App\Models\Registration;
use App\Models\RegistrationActivity;
use App\Services\Contacts\ImportFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who a campaign goes to. Every filter narrows the list, and it always stops at contacts
 * who may receive broadcasts (consent given, not unsubscribed).
 *
 * Keys:
 * - tipos (asistentes|interesados|suscriptores, any of), usuario (cliente|suscriptor).
 * - Fairs: min_visitas and max_visitas (fairs attended, only the ones already held), anios (was in any of these, or in
 *   all of them with anios_todos), no_anios (was in none of these).
 * - Spend, in COP for the person's own registrations: gasto_min, gasto_max, gasto_anios (only those fairs; empty = all),
 *   pago (pago = paid something, cortesia = attended and the recorded value is 0).
 * - Services: productos (bought any), favorito (the one they buy most is any of these), no_productos (never bought).
 * - An edition's sales (plugin): compro, no_compro and sin_pagar (started an order and never paid), each a year;
 *   edicion_con and edicion_sin (services they have or lack in the `compro` edition); grupo (paid for two people or more);
 *   actividades (bought any of these plugin activities).
 * - Person: pais (colombia|internacional), paises, departamentos, ciudades, generos, perfiles, idiomas.
 * - Email: min_estrellas, max_estrellas, campana_id with campana_accion (what they did with that campaign), and
 *   descanso_dias (leave out whoever got another campaign in the last N days).
 */
class Segment
{
    public const TYPES = ['asistentes' => 'is_attendee', 'interesados' => 'is_interested', 'suscriptores' => 'is_subscriber'];

    public const PAYMENTS = ['pago' => 'Pagaron alguna inscripción', 'cortesia' => 'Solo han ido con cortesía (valor 0)'];

    public const CAMPAIGN_ACTIONS = [
        'recibio' => 'Recibieron',
        'abrio' => 'Abrieron',
        'no_abrio' => 'Recibieron y no abrieron',
        'clic' => 'Hicieron clic en',
        'no_clic' => 'Abrieron sin hacer clic en',
        'no_recibio' => 'No recibieron',
    ];

    /** Order statuses of a purchase that was started and never paid. */
    private const UNPAID_STATUSES = ['pending', 'failed', 'on-hold', 'cancelled'];

    /** Service => activity type in the plugin. */
    private const PLUGIN_TYPES = ['conferencias' => 'conference', 'salidas' => 'birding', 'talleres' => 'workshop', 'otras' => 'other'];

    private const INT_LISTS = ['anios', 'no_anios', 'gasto_anios', 'actividades'];

    private const TEXT_LISTS = ['tipos', 'productos', 'favorito', 'no_productos', 'edicion_con', 'edicion_sin', 'paises', 'departamentos', 'ciudades', 'generos', 'perfiles', 'idiomas'];

    private const INTS = ['min_visitas', 'compro', 'no_compro', 'sin_pagar', 'min_estrellas', 'max_estrellas', 'campana_id', 'descanso_dias', 'gasto_min'];

    /** Numbers where 0 is a choice of its own ("never came", "spent nothing"). */
    private const INTS_WITH_ZERO = ['max_visitas', 'gasto_max'];

    private const STRINGS = ['pais', 'usuario', 'pago', 'campana_accion'];

    private const FLAGS = ['anios_todos', 'grupo'];

    /** Free-text columns filtered by a list of values, compared without accents or capitals. */
    private const PLACE_COLUMNS = [
        'paises' => 'country', 'departamentos' => 'state', 'ciudades' => 'city',
        'generos' => 'gender', 'perfiles' => 'profile', 'idiomas' => 'language',
    ];

    /**
     * Validation rules for a segment sent as `segment`.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $year = ['nullable', 'integer', 'between:2000,2100'];
        $products = 'in:'.implode(',', array_keys(Contact::PRODUCTS));
        $rules = [
            'segment' => ['nullable', 'array'],
            'segment.tipos.*' => ['string', 'in:'.implode(',', array_keys(self::TYPES))],
            'segment.usuario' => ['nullable', 'in:'.implode(',', array_keys(Contact::USER_LABELS))],
            'segment.min_visitas' => ['nullable', 'integer', 'between:1,50'],
            'segment.max_visitas' => ['nullable', 'integer', 'between:0,50'],
            'segment.anios.*' => ['integer', 'between:2000,2100'],
            'segment.no_anios.*' => ['integer', 'between:2000,2100'],
            'segment.gasto_min' => ['nullable', 'integer', 'between:0,1000000000'],
            'segment.gasto_max' => ['nullable', 'integer', 'between:0,1000000000'],
            'segment.gasto_anios.*' => ['integer', 'between:2000,2100'],
            'segment.pago' => ['nullable', 'in:'.implode(',', array_keys(self::PAYMENTS))],
            'segment.productos.*' => ['string', $products],
            'segment.favorito.*' => ['string', $products],
            'segment.no_productos.*' => ['string', $products],
            'segment.compro' => $year,
            'segment.no_compro' => $year,
            'segment.sin_pagar' => $year,
            'segment.edicion_con.*' => ['string', 'in:'.implode(',', array_keys(self::PLUGIN_TYPES))],
            'segment.edicion_sin.*' => ['string', 'in:'.implode(',', array_keys(self::PLUGIN_TYPES))],
            'segment.actividades.*' => ['integer'],
            'segment.pais' => ['nullable', 'in:colombia,internacional'],
            'segment.min_estrellas' => ['nullable', 'integer', 'between:1,5'],
            'segment.max_estrellas' => ['nullable', 'integer', 'between:1,5'],
            'segment.campana_id' => ['nullable', 'integer'],
            'segment.campana_accion' => ['nullable', 'in:'.implode(',', array_keys(self::CAMPAIGN_ACTIONS))],
            'segment.descanso_dias' => ['nullable', 'integer', 'between:1,365'],
        ];
        foreach ([...self::INT_LISTS, ...self::TEXT_LISTS] as $list) {
            $rules["segment.{$list}"] = ['nullable', 'array', 'max:300'];
        }
        foreach (array_keys(self::PLACE_COLUMNS) as $list) {
            $rules["segment.{$list}.*"] = ['string', 'max:120'];
        }
        foreach (self::FLAGS as $flag) {
            $rules["segment.{$flag}"] = ['nullable', 'boolean'];
        }

        return $rules;
    }

    /**
     * Drops empty filters so stored segments stay small and comparable.
     *
     * @param  array<string, mixed>|null  $segment
     * @return array<string, mixed>
     */
    public static function clean(?array $segment): array
    {
        $segment ??= [];
        $clean = [];

        foreach ([...self::INT_LISTS, ...self::TEXT_LISTS] as $list) {
            $values = array_values(array_unique(array_filter((array) ($segment[$list] ?? []), fn ($v) => $v !== null && $v !== '')));
            if ($values) {
                $clean[$list] = in_array($list, self::INT_LISTS, true) ? array_map('intval', $values) : $values;
            }
        }
        foreach (self::INTS as $int) {
            if (! empty($segment[$int])) {
                $clean[$int] = (int) $segment[$int];
            }
        }
        foreach (self::INTS_WITH_ZERO as $int) {
            if (isset($segment[$int]) && $segment[$int] !== '') {
                $clean[$int] = (int) $segment[$int];
            }
        }
        foreach (self::STRINGS as $string) {
            if (! empty($segment[$string])) {
                $clean[$string] = $segment[$string];
            }
        }
        foreach (self::FLAGS as $flag) {
            if (filter_var($segment[$flag] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $clean[$flag] = true;
            }
        }

        // Filters that only mean something next to another one.
        if (! isset($clean['campana_id'], $clean['campana_accion'])) {
            unset($clean['campana_id'], $clean['campana_accion']);
        }
        if (! isset($clean['compro'])) {
            unset($clean['edicion_con'], $clean['edicion_sin']);
        }
        if (count($clean['anios'] ?? []) < 2) {
            unset($clean['anios_todos']);
        }
        if (! isset($clean['gasto_min']) && ! isset($clean['gasto_max'])) {
            unset($clean['gasto_anios']);
        }

        return $clean;
    }

    /**
     * Contacts in the segment who may receive broadcasts.
     *
     * @param  array<string, mixed>|null  $segment
     * @return Builder<Contact>
     */
    public static function query(?array $segment): Builder
    {
        return self::matching($segment)->mailable();
    }

    /**
     * Everyone in the segment, also people without an email or who unsubscribed. Only to count them.
     *
     * @param  array<string, mixed>|null  $segment
     * @return Builder<Contact>
     */
    public static function matching(?array $segment): Builder
    {
        $s = self::clean($segment);
        $query = Contact::query();

        self::filterFairs($query, $s);
        self::filterSpend($query, $s);
        self::filterServices($query, $s);
        self::filterSales($query, $s);
        self::filterPerson($query, $s);
        self::filterEmail($query, $s);

        return $query;
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterFairs(Builder $query, array $s): void
    {
        $attended = fn (array $years) => fn (Builder $e) => $e->where('role', ContactEdition::ROLE_ATTENDEE)->whereIn('year', $years);

        if (isset($s['min_visitas']) || isset($s['max_visitas'])) {
            $held = app(FairCalendar::class)->heldYears();
            // One attendee row per contact and year, so rows are fairs.
            if (isset($s['min_visitas'])) {
                $query->whereHas('editions', $attended($held), '>=', $s['min_visitas']);
            }
            if (isset($s['max_visitas'])) {
                $query->whereHas('editions', $attended($held), '<=', $s['max_visitas']);
            }
        }
        if ($years = $s['anios'] ?? null) {
            $query->whereHas('editions', $attended($years), '>=', ($s['anios_todos'] ?? false) ? count($years) : 1);
        }
        if ($years = $s['no_anios'] ?? null) {
            $query->whereDoesntHave('editions', $attended($years));
        }
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterSpend(Builder $query, array $s): void
    {
        $spent = fn (?array $years = null) => ContactEdition::query()
            ->selectRaw('sum(spent)')
            ->whereColumn('contact_id', 'contacts.id')
            ->where('role', ContactEdition::ROLE_ATTENDEE)
            ->when($years, fn (Builder $q) => $q->whereIn('year', $years));

        // sum() of nothing known is null, so people without a recorded value never pass a spend filter.
        if (isset($s['gasto_min'])) {
            $query->where($spent($s['gasto_anios'] ?? null), '>=', $s['gasto_min']);
        }
        if (isset($s['gasto_max'])) {
            $query->where($spent($s['gasto_anios'] ?? null), '<=', $s['gasto_max']);
        }
        if (isset($s['pago'])) {
            $query->where($spent(), $s['pago'] === 'pago' ? '>' : '=', 0);
        }
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterServices(Builder $query, array $s): void
    {
        if ($products = $s['productos'] ?? null) {
            $query->where(function (Builder $q) use ($products) {
                foreach ($products as $product) {
                    $q->orWhereJsonContains('preferred_products', $product);
                }
            });
        }
        if ($products = $s['no_productos'] ?? null) {
            $query->where(fn (Builder $q) => $q->whereNull('preferred_products')->orWhere(function (Builder $q) use ($products) {
                foreach ($products as $product) {
                    $q->whereJsonDoesntContain('preferred_products', $product);
                }
            }));
        }
        if ($products = $s['favorito'] ?? null) {
            $query->whereIn('favorite_product', $products);
        }
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterSales(Builder $query, array $s): void
    {
        $paid = fn (int $year) => fn (Builder $r) => $r->whereIn('status', Registration::PAID_STATUSES)->where('edition_year', $year);
        $bought = fn (int $year, string $product) => fn (Builder $p) => $p
            ->whereHas('registration', $paid($year))
            ->whereHas('activities', fn (Builder $a) => $a->where('type', self::PLUGIN_TYPES[$product])->whereIn('status', RegistrationActivity::ACTIVE_STATUSES));

        if ($year = $s['compro'] ?? null) {
            $query->whereHas('registrationParticipants.registration', $paid($year));
            foreach ($s['edicion_con'] ?? [] as $product) {
                $query->whereHas('registrationParticipants', $bought($year, $product));
            }
            foreach ($s['edicion_sin'] ?? [] as $product) {
                $query->whereDoesntHave('registrationParticipants', $bought($year, $product));
            }
        }
        if ($year = $s['no_compro'] ?? null) {
            $query->whereDoesntHave('registrationParticipants.registration', $paid($year));
        }
        if ($year = $s['sin_pagar'] ?? null) {
            $query
                ->whereHas('registrationParticipants.registration', fn (Builder $r) => $r
                    ->whereIn('status', self::UNPAID_STATUSES)
                    ->where('edition_year', $year)
                    // Someone may still be paying: the plugin holds seats for 30 minutes.
                    ->where('ordered_at', '<=', now()->subHours(2)))
                ->whereDoesntHave('registrationParticipants.registration', $paid($year));
        }
        if ($s['grupo'] ?? false) {
            $query->whereHas('purchases', fn (Builder $r) => $r->whereIn('status', Registration::PAID_STATUSES)->has('participants', '>=', 2));
        }
        if ($ids = $s['actividades'] ?? null) {
            $query->whereHas('registrationParticipants', fn (Builder $p) => $p
                ->whereHas('registration', fn (Builder $r) => $r->whereIn('status', Registration::PAID_STATUSES))
                ->whereHas('activities', fn (Builder $a) => $a->whereIn('evr_activity_id', $ids)->whereIn('status', RegistrationActivity::ACTIVE_STATUSES)));
        }
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterPerson(Builder $query, array $s): void
    {
        if ($types = $s['tipos'] ?? null) {
            $query->where(function (Builder $q) use ($types) {
                foreach ($types as $type) {
                    $q->orWhere(self::TYPES[$type], true);
                }
            });
        }
        if ($type = $s['usuario'] ?? null) {
            $query->ofUserType($type);
        }
        if ($country = $s['pais'] ?? null) {
            $country === 'colombia'
                ? $query->where(fn (Builder $c) => $c->whereNull('country')->orWhere('country', '')->orWhere('country', 'like', 'colombia%'))
                : $query->whereNotNull('country')->where('country', '!=', '')->where('country', 'not like', 'colombia%');
        }
        foreach (self::PLACE_COLUMNS as $key => $column) {
            if ($values = $s[$key] ?? null) {
                $wanted = array_flip(array_map(self::placeKey(...), $values));
                $query->whereIn($column, self::distinct($column)->keys()->filter(fn ($v) => isset($wanted[self::placeKey((string) $v)]))->values());
            }
        }
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<string, mixed>  $s
     */
    private static function filterEmail(Builder $query, array $s): void
    {
        if (isset($s['min_estrellas'])) {
            $query->where('engagement_stars', '>=', $s['min_estrellas']);
        }
        if (isset($s['max_estrellas'])) {
            $query->where('engagement_stars', '<=', $s['max_estrellas']);
        }
        if (isset($s['campana_id'])) {
            $sent = fn (Builder $r) => $r->where('campaign_id', $s['campana_id'])->where('status', CampaignRecipient::SENT);
            match ($s['campana_accion']) {
                'recibio' => $query->whereHas('campaignRecipients', $sent),
                'no_recibio' => $query->whereDoesntHave('campaignRecipients', $sent),
                // A click proves they opened it even when the images were blocked.
                'abrio' => $query->whereHas('campaignRecipients', fn (Builder $r) => $sent($r)->where(fn (Builder $o) => $o->whereNotNull('opened_at')->orWhereNotNull('clicked_at'))),
                'no_abrio' => $query->whereHas('campaignRecipients', fn (Builder $r) => $sent($r)->whereNull('opened_at')->whereNull('clicked_at')),
                'clic' => $query->whereHas('campaignRecipients', fn (Builder $r) => $sent($r)->whereNotNull('clicked_at')),
                'no_clic' => $query->whereHas('campaignRecipients', fn (Builder $r) => $sent($r)->whereNotNull('opened_at')->whereNull('clicked_at')),
            };
        }
        if (isset($s['descanso_dias'])) {
            $query->whereDoesntHave('campaignRecipients', fn (Builder $r) => $r
                ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::QUEUED])
                ->orWhere(fn (Builder $q) => $q->where('status', CampaignRecipient::SENT)->where('sent_at', '>=', now()->subDays($s['descanso_dias']))));
        }
    }

    /**
     * One line per filter, for lists and the confirmation dialog.
     *
     * @param  array<string, mixed>|null  $segment
     * @return list<string>
     */
    public static function describe(?array $segment): array
    {
        $s = self::clean($segment);
        $lines = [];
        $products = fn (array $keys) => implode(' o ', array_map(fn ($p) => Contact::PRODUCTS[$p] ?? $p, $keys));
        $list = fn (array $values) => implode(', ', array_slice($values, 0, 4)).(count($values) > 4 ? ' y '.(count($values) - 4).' más' : '');
        $money = fn (int $value) => '$'.number_format($value, 0, ',', '.');
        $fairs = fn (int $n) => $n === 1 ? '1 feria' : "{$n} ferias";

        if ($s['tipos'] ?? null) {
            $lines[] = 'Tipo: '.implode(' o ', $s['tipos']);
        }
        if ($s['usuario'] ?? null) {
            $lines[] = $s['usuario'] === Contact::USER_CLIENT ? 'Solo clientes (ya compraron)' : 'Solo suscriptores (aún no compran)';
        }

        $min = $s['min_visitas'] ?? null;
        $max = $s['max_visitas'] ?? null;
        $lines[] = match (true) {
            $max === 0 => 'Nunca han ido a la feria',
            $min !== null && $min === $max => "Fueron exactamente a {$fairs($min)}",
            $min !== null && $max !== null => "Fueron a entre {$min} y {$fairs($max)}",
            $min !== null => "Fueron a {$min} o más ferias",
            $max !== null => "Fueron a {$fairs($max)} o menos",
            default => null,
        };
        if ($s['anios'] ?? null) {
            $lines[] = 'Estuvieron en '.implode(($s['anios_todos'] ?? false) ? ' y ' : ' o ', $s['anios']);
        }
        if ($s['no_anios'] ?? null) {
            $lines[] = 'No estuvieron en '.implode(' ni ', $s['no_anios']);
        }

        $min = $s['gasto_min'] ?? null;
        $max = $s['gasto_max'] ?? null;
        $where = ($s['gasto_anios'] ?? null) ? ' en '.implode(' + ', $s['gasto_anios']) : ' en total';
        $lines[] = match (true) {
            $min !== null && $max !== null => "Han gastado entre {$money($min)} y {$money($max)}{$where}",
            $min !== null => "Han gastado {$money($min)} o más{$where}",
            $max !== null => "Han gastado {$money($max)} o menos{$where}",
            default => null,
        };
        if ($s['pago'] ?? null) {
            $lines[] = self::PAYMENTS[$s['pago']];
        }

        if ($s['productos'] ?? null) {
            $lines[] = 'Han comprado: '.$products($s['productos']);
        }
        if ($s['favorito'] ?? null) {
            $lines[] = 'Servicio favorito: '.$products($s['favorito']);
        }
        if ($s['no_productos'] ?? null) {
            $lines[] = 'Nunca han comprado: '.$products($s['no_productos']);
        }

        if ($s['compro'] ?? null) {
            $lines[] = "Ya compraron en {$s['compro']}"
                .(isset($s['edicion_con']) ? ' con '.str($products($s['edicion_con']))->lower()->replace(' o ', ' y ') : '')
                .(isset($s['edicion_sin']) ? (isset($s['edicion_con']) ? ' y' : '').' sin '.str($products($s['edicion_sin']))->lower()->replace(' o ', ' ni ') : '');
        }
        if ($s['no_compro'] ?? null) {
            $lines[] = "Aún no compran en {$s['no_compro']}";
        }
        if ($s['sin_pagar'] ?? null) {
            $lines[] = "Empezaron la compra de {$s['sin_pagar']} y no pagaron";
        }
        if ($s['grupo'] ?? null) {
            $lines[] = 'Compraron para dos o más personas';
        }
        if ($s['actividades'] ?? null) {
            $names = EventActivity::whereIn('evr_id', $s['actividades'])->pluck('name');
            $lines[] = 'Inscritos en: '.($names->isNotEmpty() ? $names->implode(', ') : count($s['actividades']).' actividades');
        }

        if ($s['pais'] ?? null) {
            $lines[] = $s['pais'] === 'colombia' ? 'Solo Colombia' : 'Solo fuera de Colombia';
        }
        foreach (['paises' => 'País', 'departamentos' => 'Departamento', 'ciudades' => 'Ciudad', 'generos' => 'Género', 'perfiles' => 'Perfil', 'idiomas' => 'Idioma'] as $key => $label) {
            if ($s[$key] ?? null) {
                $lines[] = "{$label}: {$list($s[$key])}";
            }
        }

        if ($s['min_estrellas'] ?? null) {
            $lines[] = "{$s['min_estrellas']} estrellas o más";
        }
        if ($s['max_estrellas'] ?? null) {
            $lines[] = $s['max_estrellas'] === 1 ? '1 estrella (casi nunca abren)' : "{$s['max_estrellas']} estrellas o menos";
        }
        if ($s['campana_id'] ?? null) {
            $lines[] = self::CAMPAIGN_ACTIONS[$s['campana_accion']].' «'.(Campaign::whereKey($s['campana_id'])->value('name') ?? 'campaña eliminada').'»';
        }
        if ($s['descanso_dias'] ?? null) {
            $lines[] = "Sin otra campaña en los últimos {$s['descanso_dias']} días";
        }

        return array_values(array_filter($lines)) ?: ['Todos los contactos activos'];
    }

    /**
     * Choices for the segment builder.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        $calendar = app(FairCalendar::class);
        $years = ContactEdition::query()->where('role', ContactEdition::ROLE_ATTENDEE)->distinct()->pluck('year')
            ->merge(Registration::query()->whereNotNull('edition_year')->distinct()->pluck('edition_year'))
            ->map(fn ($y) => (int) $y)->unique()->sortDesc()->values();

        $activities = EventActivity::query()
            ->orderByDesc('event_date')->orderBy('name')
            ->get(['evr_id', 'name', 'type', 'event_date'])
            ->map(fn (EventActivity $a) => [
                'id' => $a->evr_id,
                'name' => $a->name,
                'type' => $a->type,
                'date' => $a->event_date?->toDateString(),
            ])->values();

        return [
            'years' => $years,
            'heldYears' => $calendar->heldYears(),
            'sellingYear' => $calendar->sellingYear(),
            'activities' => $activities,
            'products' => Contact::PRODUCTS,
            'payments' => self::PAYMENTS,
            'places' => collect(self::PLACE_COLUMNS)->map(fn (string $column) => self::placeOptions($column)),
            'spend' => self::spendSummary(),
            'campaigns' => Campaign::query()->whereNotNull('started_at')->orderByDesc('started_at')->limit(50)->get(['id', 'name', 'started_at'])
                ->map(fn (Campaign $c) => ['id' => $c->id, 'name' => $c->name, 'date' => $c->started_at->toIso8601String()]),
            'campaignActions' => self::CAMPAIGN_ACTIONS,
        ];
    }

    /**
     * How many people have a recorded value in each fair, and what the 20 % and 50 % who spend most have spent, so the
     * person writing the campaign knows what a spend filter covers.
     *
     * @return array{years: list<array{year: int, people: int, known: int, paid: int}>, top20: int|null, top50: int|null}
     */
    public static function spendSummary(): array
    {
        $years = ContactEdition::query()->where('role', ContactEdition::ROLE_ATTENDEE)->groupBy('year')->orderByDesc('year')->toBase()
            ->selectRaw('year, count(*) as people, count(spent) as known, sum(case when spent > 0 then 1 else 0 end) as paid')
            ->get()->map(fn ($r) => ['year' => (int) $r->year, 'people' => (int) $r->people, 'known' => (int) $r->known, 'paid' => (int) $r->paid])->all();

        $totals = ContactEdition::query()->where('role', ContactEdition::ROLE_ATTENDEE)->groupBy('contact_id')
            ->selectRaw('sum(spent) as total')->havingRaw('sum(spent) > 0')->toBase()->pluck('total')
            ->map(fn ($t) => (float) $t)->sortDesc()->values();
        // Rounded down to the thousand: people at the cut stay in.
        $cut = fn (float $share) => $totals->isEmpty() ? null : (int) (floor($totals[max(0, (int) ceil($totals->count() * $share) - 1)] / 1000) * 1000);

        return ['years' => $years, 'top20' => $cut(0.2), 'top50' => $cut(0.5)];
    }

    /**
     * Values of a free-text column with how many people have each; spellings that only differ in accents or capitals
     * ("Bogotá", "BOGOTA D.C.") count as one, shown as the most common one.
     *
     * @return list<array{value: string, count: int}>
     */
    private static function placeOptions(string $column): array
    {
        return self::distinct($column)
            ->map(fn (int $count, string|int $value) => ['value' => (string) $value, 'count' => $count])
            ->groupBy(fn (array $o) => self::placeKey($o['value']))
            ->map(fn (Collection $same) => ['value' => $same->sortByDesc('count')->first()['value'], 'count' => $same->sum('count')])
            ->sortByDesc('count')->take(300)->values()->all();
    }

    /**
     * @return Collection<array-key, int> value => contacts
     */
    private static function distinct(string $column): Collection
    {
        return Contact::query()->whereNotNull($column)->where($column, '!=', '')->groupBy($column)
            ->selectRaw("{$column} as value, count(*) as people")->toBase()->pluck('people', 'value')->map(fn ($n) => (int) $n);
    }

    private static function placeKey(string $value): string
    {
        $key = ImportFields::normalize($value);

        return preg_replace('/^(bogota) (d c|dc)$/', '$1', $key) ?: $value;
    }
}
