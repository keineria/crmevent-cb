<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Private link that opens an outing's list on the guide's phone, without a CRM user. One per outing; it stops working
 * two days after the outing, or when someone cancels it.
 */
#[Fillable(['evr_activity_id', 'token', 'guide_name', 'created_by', 'expires_at', 'last_opened_at'])]
class GuideSheet extends Model
{
    private const DAYS_AFTER = 2;

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_opened_at' => 'datetime'];
    }

    public static function issue(EventActivity $trip, ?string $guide, User $user): self
    {
        $day = $trip->event_date?->toDateString() ?? now(CheckIn::TIMEZONE)->addWeek()->toDateString();

        return static::updateOrCreate(['evr_activity_id' => $trip->evr_id], [
            'token' => Str::random(40),
            'guide_name' => $guide,
            'created_by' => $user->id,
            'expires_at' => Carbon::parse($day, CheckIn::TIMEZONE)->addDays(self::DAYS_AFTER)->endOfDay()->utc(),
            'last_opened_at' => null,
        ]);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    public function url(): string
    {
        return route('guide.show', $this->token);
    }
}
