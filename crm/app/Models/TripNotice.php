<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A message sent to everyone in one outing: a new time, another meeting point, rain. */
#[Fillable(['evr_activity_id', 'activity_name', 'message', 'user_id', 'user_name'])]
class TripNotice extends Model
{
    public function deliveries(): HasMany
    {
        return $this->hasMany(TripNoticeDelivery::class);
    }
}
