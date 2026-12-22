<?php

namespace App\Services\Contacts;

use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactEdition;
use App\Models\Registration;
use App\Models\RegistrationActivity;
use Illuminate\Support\Collection;

/**
 * Values the CRM works out for each contact instead of asking for them:
 *
 * - Preferred products: what they bought, from the plugin (paid orders) and from the fair masters (the
 *   CONFERENCIAS / SALIDAS / TALLERES / STAND columns, or the plan name). Left alone once staff set it by hand.
 * - Favorite product: the one bought in the most fairs; when two tie, the one with the most seats (3 outings beat one
 *   conference pass), then the order of Contact::PRODUCTS.
 * - Spent per fair (contact_editions.spent, COP): the person's own activities in paid plugin orders, or the VALOR TOTAL
 *   column of the fair master for the fairs before the plugin. Null when neither says; 0 is a courtesy.
 * - Stars (1 to 5): how much they engage with campaigns. Opening counts 70 % and clicking 30 %, over the campaigns
 *   they were sent; someone who opens and clicks every email gets 5, someone who never opens gets 1. Without any
 *   campaign sent there are no stars yet.
 */
class ContactInsights
{
    private const PLUGIN_TYPES = ['conference' => 'conferencias', 'birding' => 'salidas', 'workshop' => 'talleres', 'other' => 'otras'];

    /** Fair-master columns that say "SI" when the person bought that product. */
    private const MASTER_COLUMNS = ['conferencias' => 'conferencias', 'salidas' => 'salidas', 'talleres' => 'talleres', 'stand' => 'stand'];

    /** Words in a plan name ("Plan Conferencias + 2 Salidas de Pajareo") and the product they point to. */
    private const PLAN_WORDS = ['conferencia' => 'conferencias', 'salida' => 'salidas', 'taller' => 'talleres', 'stand' => 'stand', 'networking' => 'otras'];

    private const PLAN_COLUMNS = ['registro', 'plan'];

    /** Fair-master columns with the outing or workshop of each day. */
    private const DAY_COLUMNS = [
        'viernes' => 'salidas', 'sabado' => 'salidas', 'domingo' => 'salidas',
        'jueves' => 'talleres', 'jueves taller' => 'talleres', 'vie taller' => 'talleres', 'sab taller' => 'talleres', 'dom taller' => 'talleres',
    ];

    private const SPENT_COLUMN = 'valor total';

    public function refresh(Contact $contact): void
    {
        $contact->load(['editions', 'registrationParticipants.registration', 'registrationParticipants.activities']);
        $engagement = $this->engagement(collect([$contact->id]))->get($contact->id);

        $this->apply($contact, $engagement);
    }

    /**
     * Recomputes every contact; saves only the ones that changed. Returns how many changed.
     */
    public function refreshAll(): int
    {
        $changed = 0;

        Contact::query()
            ->with(['editions', 'registrationParticipants.registration', 'registrationParticipants.activities'])
            ->chunkById(300, function (Collection $contacts) use (&$changed) {
                $engagement = $this->engagement($contacts->pluck('id'));
                foreach ($contacts as $contact) {
                    $changed += $this->apply($contact, $engagement->get($contact->id)) ? 1 : 0;
                }
            });

        return $changed;
    }

    /**
     * Products a contact bought, in the order of Contact::PRODUCTS.
     *
     * @return list<string>
     */
    public function products(Contact $contact): array
    {
        return self::sortProducts(array_keys($this->history($contact)));
    }

    /**
     * The product they buy most; null when they have not bought any.
     */
    public function favorite(Contact $contact): ?string
    {
        $history = $this->history($contact);
        $best = null;

        foreach (array_intersect(array_keys(Contact::PRODUCTS), array_keys($history)) as $product) {
            $rank = [count($history[$product]['years']), $history[$product]['seats']];
            if ($best === null || $rank > $best[1]) {
                $best = [$product, $rank];
            }
        }

        return $best[0] ?? null;
    }

    /**
     * What a person paid for their own registration in one of their fairs, in COP.
     */
    public function spent(Contact $contact, ContactEdition $edition): ?float
    {
        if ($edition->role !== ContactEdition::ROLE_ATTENDEE) {
            return null;
        }

        $orders = $contact->registrationParticipants->filter(fn ($p) => $p->registration
            && in_array($p->registration->status, Registration::PAID_STATUSES, true)
            && (int) $p->registration->edition_year === (int) $edition->year);

        if ($orders->isNotEmpty()) {
            return (float) $orders->sum(fn ($p) => $p->activities->whereIn('status', RegistrationActivity::ACTIVE_STATUSES)->sum(fn ($a) => (float) $a->total));
        }

        foreach ($edition->details ?? [] as $column => $value) {
            if (ImportFields::normalize((string) $column) === self::SPENT_COLUMN) {
                return self::parseAmount((string) $value);
            }
        }

        return null;
    }

    /**
     * Pesos written in a spreadsheet: "175000", "$ 175.000", "1.061.000,00" or a sum left as a formula ("=230000+140000").
     */
    public static function parseAmount(string $value): ?float
    {
        $value = trim(ltrim(trim($value), '='));
        if ($value === '' || ! preg_match('/^[\d\s.,+$]+$/', $value) || ! preg_match('/\d/', $value)) {
            return null;
        }

        return (float) array_sum(array_map(function (string $part) {
            // A trailing ".00" or ",5" is cents; any other separator groups thousands.
            $part = preg_replace('/[.,]\d{1,2}$/', '', trim($part));

            return (float) preg_replace('/\D/', '', $part);
        }, explode('+', $value)));
    }

    /**
     * Fairs and seats of each product a contact bought.
     *
     * @return array<string, array{years: array<int, true>, seats: int}>
     */
    private function history(Contact $contact): array
    {
        $history = [];
        $add = function (string $product, int $year, int $seats) use (&$history) {
            $history[$product] ??= ['years' => [], 'seats' => 0];
            $history[$product]['years'][$year] = true;
            $history[$product]['seats'] += $seats;
        };

        foreach ($contact->editions as $edition) {
            if ($edition->role !== ContactEdition::ROLE_ATTENDEE) {
                continue;
            }
            $found = [];
            $seats = ['salidas' => 0, 'talleres' => 0];
            foreach ($edition->details ?? [] as $column => $value) {
                $column = ImportFields::normalize((string) $column);
                $value = ImportFields::normalize((string) $value);

                if (isset(self::MASTER_COLUMNS[$column]) && in_array($value, ['si', 'x', '1', 'yes'], true)) {
                    $found[self::MASTER_COLUMNS[$column]] = true;
                }
                if (in_array($column, self::PLAN_COLUMNS, true)) {
                    foreach (self::PLAN_WORDS as $word => $product) {
                        if (str_contains($value, $word)) {
                            $found[$product] = true;
                        }
                    }
                }
                // Each day column holds the name of the outing or workshop taken that day.
                if (isset(self::DAY_COLUMNS[$column]) && ! in_array($value, ['', 'no', '0'], true) && ! preg_match('/lanzamiento|concierto/', $value)) {
                    $seats[self::DAY_COLUMNS[$column]]++;
                }
            }
            foreach (array_keys($found) as $product) {
                $add($product, (int) $edition->year, max(1, $seats[$product] ?? 1));
            }
        }

        foreach ($contact->registrationParticipants as $participant) {
            if (! in_array($participant->registration?->status, Registration::PAID_STATUSES, true)) {
                continue;
            }
            foreach ($participant->activities as $activity) {
                if (in_array($activity->status, RegistrationActivity::ACTIVE_STATUSES, true) && isset(self::PLUGIN_TYPES[$activity->type])) {
                    $add(self::PLUGIN_TYPES[$activity->type], (int) $participant->registration->edition_year, 1);
                }
            }
        }

        return $history;
    }

    public static function stars(int $sent, int $opened, int $clicked): ?int
    {
        if ($sent === 0) {
            return null;
        }

        $score = 0.7 * min(1, $opened / $sent) + 0.3 * min(1, $clicked / $sent);

        return max(1, min(5, 1 + (int) round($score * 4)));
    }

    /**
     * Turns free text ("Conferencias y Salidas", "talleres; stand") into product keys.
     *
     * @return list<string>
     */
    public static function parseProducts(string $text): array
    {
        $found = [];
        $normalized = ImportFields::normalize($text);
        $words = [...self::PLAN_WORDS, 'otra' => 'otras', 'actividad' => 'otras'];

        foreach ($words as $word => $product) {
            if (str_contains($normalized, $word)) {
                $found[$product] = true;
            }
        }

        return self::sortProducts(array_keys($found));
    }

    /**
     * @param  list<string>  $products
     * @return list<string>
     */
    public static function sortProducts(array $products): array
    {
        return array_values(array_intersect(array_keys(Contact::PRODUCTS), $products));
    }

    /**
     * @param  array{sent: int, opened: int, clicked: int}|null  $engagement
     */
    private function apply(Contact $contact, ?array $engagement): bool
    {
        $engagement ??= ['sent' => 0, 'opened' => 0, 'clicked' => 0];

        $contact->forceFill([
            'emails_sent' => min(65535, $engagement['sent']),
            'emails_opened' => min(65535, $engagement['opened']),
            'emails_clicked' => min(65535, $engagement['clicked']),
            'engagement_stars' => self::stars($engagement['sent'], $engagement['opened'], $engagement['clicked']),
        ]);

        if (! $contact->preferred_products_manual) {
            $products = $this->products($contact);
            $contact->preferred_products = $products ?: null;
        }

        // Someone who has not bought yet but whose interest staff wrote down: a single interest is the favorite.
        $contact->favorite_product = $this->favorite($contact)
            ?? (count($contact->preferred_products ?? []) === 1 ? $contact->preferred_products[0] : null);

        $changed = false;
        foreach ($contact->editions as $edition) {
            $edition->spent = $this->spent($contact, $edition);
            if ($edition->isDirty('spent')) {
                $edition->timestamps = false;
                $edition->save();
                $edition->timestamps = true;
                $changed = true;
            }
        }

        if (! $contact->isDirty()) {
            return $changed;
        }

        // Derived values only: keep updated_at as the last time someone changed the person's data.
        $contact->timestamps = false;
        $contact->save();
        $contact->timestamps = true;

        return true;
    }

    /**
     * Campaigns sent, opened (a click counts as an open) and clicked, per contact.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, array{sent: int, opened: int, clicked: int}>
     */
    private function engagement(Collection $ids): Collection
    {
        return CampaignRecipient::query()
            ->whereIn('contact_id', $ids)
            ->where('status', CampaignRecipient::SENT)
            ->groupBy('contact_id')
            ->select('contact_id')
            ->selectRaw('count(*) as sent')
            ->selectRaw('sum(case when opened_at is not null or clicked_at is not null then 1 else 0 end) as opened')
            ->selectRaw('sum(case when clicked_at is not null then 1 else 0 end) as clicked')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->contact_id => ['sent' => (int) $r->sent, 'opened' => (int) $r->opened, 'clicked' => (int) $r->clicked]]);
    }
}
