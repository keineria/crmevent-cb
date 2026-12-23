<?php

namespace App\Services\Reports;

use App\Models\CheckIn;
use App\Models\ContactEdition;
use App\Models\RegistrationParticipant;
use App\Services\Campaigns\FairCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Registrations and sales accumulated day by day in each fair, to tell whether the current one runs ahead or behind
 * the past ones. The page lines the fairs up by days since each one opened sales, or by days left to each fair.
 *
 * Counts the same people as Reportes. Money is what each person paid for their own activities: the plugin's active
 * activities, or the total kept from the past fairs' spreadsheets (contact_editions.spent).
 */
class SalesComparison
{
    /** The current fair and up to three past ones: more lines can't be told apart. */
    private const EDITIONS = 4;

    /** Purchase dates further than this from the fair are typing mistakes in the spreadsheets. */
    private const MAX_DAYS_BEFORE = 540;

    public function __construct(private readonly FairCalendar $calendar) {}

    /**
     * Newest edition first.
     *
     * @return list<array<string, mixed>>
     */
    public function editions(bool $withMoney): array
    {
        return collect(EditionReport::editions())
            ->map(fn (int $year) => $this->edition($year, $withMoney))
            ->filter()
            ->take(self::EDITIONS)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null Null when no one in that edition has a purchase date.
     */
    private function edition(int $year, bool $withMoney): ?array
    {
        $people = (new EditionReport($year))->participants();
        $fair = $this->calendar->dates($year);
        $today = now(CheckIn::TIMEZONE)->startOfDay();
        $spent = $withMoney ? $this->importedSpent($year, $people) : collect();

        $byDay = $people->groupBy(fn (RegistrationParticipant $p) => $this->day($p, $fair) ?? '');
        $undated = $byDay->pull('')?->count() ?? 0;
        if ($byDay->isEmpty()) {
            return null;
        }

        $first = Carbon::parse($byDay->keys()->min(), CheckIn::TIMEZONE);
        $last = Carbon::parse($byDay->keys()->max(), CheckIn::TIMEZONE);
        // The line runs flat to the fair (or to today while it's still on sale), so its end is the real total.
        $end = $fair ? $fair['start']->copy()->min($today) : $last;
        $end = $end->max($last);

        $cumulative = ['people' => [], 'money' => []];
        $count = 0;
        $money = 0.0;
        for ($d = $first->copy(); $d->lte($end); $d->addDay()) {
            foreach ($byDay->get($d->toDateString(), []) as $p) {
                $count++;
                $money += $withMoney ? $this->paid($p, $spent) : 0;
            }
            $cumulative['people'][] = $count;
            $cumulative['money'][] = (int) round($money);
        }

        return [
            'year' => $year,
            'opened' => $first->toDateString(),
            'fair' => $fair ? $fair['start']->toDateString() : null,
            'open' => $fair ? $fair['start']->gt($today) : false,
            'undated' => $undated,
            'people' => $cumulative['people'],
            'money' => $withMoney ? $cumulative['money'] : null,
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon}|null  $fair
     */
    private function day(RegistrationParticipant $p, ?array $fair): ?string
    {
        $day = $p->registration->ordered_at?->copy()->setTimezone(CheckIn::TIMEZONE)->startOfDay();
        if (! $day || ! $fair) {
            return $day?->toDateString();
        }

        return $day->betweenIncluded($fair['start']->copy()->subDays(self::MAX_DAYS_BEFORE), $fair['end']) ? $day->toDateString() : null;
    }

    /**
     * @param  Collection<int, float>  $spent
     */
    private function paid(RegistrationParticipant $p, Collection $spent): float
    {
        // Imported people have negative ids and no plugin prices.
        return (float) ($p->id < 0 ? ($spent[$p->contact_id] ?? 0) : $p->activities->sum('total'));
    }

    /**
     * @param  Collection<int, RegistrationParticipant>  $people
     * @return Collection<int, float> Contact id => COP.
     */
    private function importedSpent(int $year, Collection $people): Collection
    {
        return $people->contains(fn ($p) => $p->id < 0)
            ? ContactEdition::where('year', $year)->where('role', ContactEdition::ROLE_ATTENDEE)->whereNotNull('spent')->pluck('spent', 'contact_id')
            : collect();
    }
}
