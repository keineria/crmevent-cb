<?php

namespace App\Services\Campaigns;

use App\Models\AppSetting;
use App\Models\ContactEdition;
use App\Models\EventActivity;
use Illuminate\Support\Carbon;

/**
 * Dates of each fair, so campaigns can count from them and tell the fairs already held from the one being sold.
 *
 * Taken from, in order: the dates saved in Campañas › Próxima feria, config('crm.fair_start_dates') (Thursday to
 * Sunday), and the first and last activity of the plugin that year.
 */
class FairCalendar
{
    public const SETTING = 'campaigns.fair_dates';

    /**
     * @return array{year: int, start: Carbon, end: Carbon}|null dates at midnight in Bogotá
     */
    public function dates(int $year): ?array
    {
        if ($saved = $this->saved()[$year] ?? null) {
            return $this->fair($year, $saved['start'], $saved['end']);
        }

        if ($start = config('crm.fair_start_dates')[$year] ?? null) {
            return $this->fair($year, $start, Carbon::parse($start)->addDays(3)->toDateString());
        }

        $range = $this->activities()->whereYear('event_date', $year)->selectRaw('min(event_date) as first_day, max(event_date) as last_day')->toBase()->first();

        return $range?->first_day ? $this->fair($year, substr($range->first_day, 0, 10), substr($range->last_day, 0, 10)) : null;
    }

    /**
     * The fair going on or the closest one to come.
     *
     * @return array{year: int, start: Carbon, end: Carbon}|null
     */
    public function next(): ?array
    {
        $years = [
            ...array_keys($this->saved()),
            ...array_keys(config('crm.fair_start_dates') ?? []),
            ...$this->activities()->where('event_date', '>=', $this->today()->toDateString())->pluck('event_date')->map(fn ($d) => $d->year)->all(),
        ];
        $years = array_unique(array_filter($years, fn ($y) => $y >= $this->today()->year));
        sort($years);

        foreach ($years as $year) {
            $fair = $this->dates($year);
            if ($fair && $fair['end']->gte($this->today())) {
                return $fair;
            }
        }

        return null;
    }

    /** The edition on sale: the next fair, or next year's while it has no dates. */
    public function sellingYear(): int
    {
        return $this->next()['year'] ?? $this->today()->year + 1;
    }

    /** Whether that year's fair already took place. Buying the next edition is not having been there. */
    public function isHeld(int $year): bool
    {
        $fair = $this->dates($year);

        return $fair ? $fair['end']->lt($this->today()) : $year < $this->today()->year;
    }

    /**
     * Past fairs with attendees in the CRM, newest first.
     *
     * @return list<int>
     */
    public function heldYears(): array
    {
        return ContactEdition::query()->where('role', ContactEdition::ROLE_ATTENDEE)->distinct()->orderByDesc('year')
            ->pluck('year')->map(fn ($y) => (int) $y)->filter(fn (int $y) => $this->isHeld($y))->values()->all();
    }

    public function save(int $year, string $start, string $end): void
    {
        AppSetting::put(self::SETTING, json_encode([$year => ['start' => $start, 'end' => $end]] + $this->saved()));
    }

    /**
     * @return array<int, array{start: string, end: string}>
     */
    private function saved(): array
    {
        return json_decode(AppSetting::get(self::SETTING) ?? '[]', true) ?: [];
    }

    private function activities()
    {
        return EventActivity::query()->whereNotNull('event_date')->whereNotIn('status', ['draft', 'archived']);
    }

    /**
     * @return array{year: int, start: Carbon, end: Carbon}
     */
    private function fair(int $year, string $start, string $end): array
    {
        return ['year' => $year, 'start' => Carbon::parse($start, SendWindow::TIMEZONE)->startOfDay(), 'end' => Carbon::parse($end, SendWindow::TIMEZONE)->startOfDay()];
    }

    private function today(): Carbon
    {
        return now(SendWindow::TIMEZONE)->startOfDay();
    }
}
