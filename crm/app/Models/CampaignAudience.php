<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A set of campaign filters saved with a name. A campaign copies the filters, so editing or deleting an audience never
 * changes the campaigns that used it.
 */
#[Fillable(['name', 'segment', 'created_by'])]
class CampaignAudience extends Model
{
    protected function casts(): array
    {
        return ['segment' => 'array'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
