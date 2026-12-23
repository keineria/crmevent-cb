<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person and one channel of a notice. */
#[Fillable(['trip_notice_id', 'registration_participant_id', 'full_name', 'channel', 'address', 'status', 'provider_id', 'error', 'sent_at'])]
class TripNoticeDelivery extends Model
{
    public const WHATSAPP = 'whatsapp';

    public const MAIL = 'correo';

    public const CHANNELS = [self::WHATSAPP, self::MAIL];

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function notice(): BelongsTo
    {
        return $this->belongsTo(TripNotice::class, 'trip_notice_id');
    }
}
