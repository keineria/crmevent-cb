<?php

namespace App\Services\CheckIn;

use App\Models\RegistrationParticipant;

/**
 * Who to call if something happens to a participant on an outing. Kept in the CRM, on every order of the person.
 */
class EmergencyContact
{
    public const RULES = [
        'emergency_name' => ['required', 'string', 'min:2', 'max:120'],
        'emergency_phone' => ['required', 'string', 'max:40', 'regex:/^\+?[\d\s\-().]{7,30}$/'],
    ];

    public static function save(RegistrationParticipant $participant, ?string $name, ?string $phone): void
    {
        RegistrationParticipant::query()
            ->when(
                $participant->evr_participant_id > 0,
                fn ($q) => $q->where('evr_participant_id', $participant->evr_participant_id),
                fn ($q) => $q->whereKey($participant->id),
            )
            ->update(['emergency_name' => $name, 'emergency_phone' => $phone]);
    }
}
