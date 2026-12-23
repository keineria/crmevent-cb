<?php

namespace App\Services\CheckIn;

use App\Models\Registration;
use App\Models\RegistrationActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * People with a paid seat in one outing: the list of the check-in page, the guide's sheet and the notices to the group.
 */
class TripRoster
{
    /**
     * Active seats in paid orders.
     *
     * @return Builder<RegistrationActivity>
     */
    public static function seats(): Builder
    {
        return RegistrationActivity::query()
            ->whereIn('status', RegistrationActivity::ACTIVE_STATUSES)
            ->whereHas('participant.registration', fn (Builder $r) => $r->whereIn('status', Registration::PAID_STATUSES));
    }

    /**
     * By name.
     *
     * @return Collection<int, RegistrationActivity>
     */
    public function for(int $evrId): Collection
    {
        return self::seats()->where('evr_activity_id', $evrId)
            ->with(['participant.registration:id,billing', 'checkIn.user:id,name'])
            ->get()
            ->sortBy(fn (RegistrationActivity $a) => mb_strtolower((string) $a->participant->full_name))
            ->values();
    }

    /** What people write when they have no allergies. */
    public static function allergies(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || preg_match('/^(no|ninguna?|ninguno|n\/?a|-+|none|no aplica|no tengo)\.?$/iu', $value) ? null : $value;
    }

    /**
     * @param  Collection<int, RegistrationActivity>  $seats
     * @return array<string, int> Meal label => people, only the meals someone eats.
     */
    public static function meals(Collection $seats): array
    {
        $labels = ['traditional' => 'Tradicional', 'vegetarian' => 'Vegetariana', 'vegan' => 'Vegana'];
        $counts = $seats->countBy(fn (RegistrationActivity $a) => $labels[$a->participant->meal_type] ?? 'Sin dato');

        return collect([...array_values($labels), 'Sin dato'])->mapWithKeys(fn ($l) => [$l => $counts[$l] ?? 0])->filter()->all();
    }
}
