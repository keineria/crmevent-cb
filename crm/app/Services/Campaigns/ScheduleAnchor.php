<?php

namespace App\Services\Campaigns;

use App\Models\EventActivity;
use Illuminate\Support\Carbon;

/**
 * A send date counted from the event instead of the calendar: "30 días antes del inicio de la feria, 9:00". When the
 * fair or the activity moves, the campaign moves with it.
 *
 * Shape: tipo (inicio | fin | actividad), anio (edition, for inicio and fin), actividad (plugin id), dias (negative =
 * before), hora (HH:MM in Bogotá).
 */
class ScheduleAnchor
{
    public const TYPES = ['inicio', 'fin', 'actividad'];

    public function __construct(private FairCalendar $fairs) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'anchor' => ['nullable', 'array'],
            'anchor.tipo' => ['required_with:anchor', 'in:'.implode(',', self::TYPES)],
            'anchor.anio' => ['required_if:anchor.tipo,inicio,fin', 'nullable', 'integer', 'between:2000,2100'],
            'anchor.actividad' => ['required_if:anchor.tipo,actividad', 'nullable', 'integer'],
            'anchor.dias' => ['required_with:anchor', 'integer', 'between:-365,365'],
            'anchor.hora' => ['required_with:anchor', 'date_format:H:i'],
        ];
    }

    /**
     * @param  array<string, mixed>  $anchor
     */
    public function resolve(array $anchor): ?Carbon
    {
        $day = match ($anchor['tipo'] ?? null) {
            'inicio' => $this->fairs->dates((int) $anchor['anio'])['start'] ?? null,
            'fin' => $this->fairs->dates((int) $anchor['anio'])['end'] ?? null,
            'actividad' => EventActivity::where('evr_id', $anchor['actividad'])->first()?->event_date,
            default => null,
        };

        return $day ? Carbon::parse($day->toDateString().' '.$anchor['hora'], SendWindow::TIMEZONE)->addDays((int) $anchor['dias'])->utc() : null;
    }

    /**
     * @param  array<string, mixed>  $anchor
     */
    public function describe(array $anchor): string
    {
        $days = (int) ($anchor['dias'] ?? 0);
        $what = match ($anchor['tipo'] ?? null) {
            'inicio' => "del inicio de la feria {$anchor['anio']}",
            'fin' => "del cierre de la feria {$anchor['anio']}",
            default => 'de «'.(EventActivity::where('evr_id', $anchor['actividad'] ?? 0)->value('name') ?? 'actividad eliminada').'»',
        };

        return match (true) {
            $days === 0 => "El día {$what}",
            default => abs($days).(abs($days) === 1 ? ' día ' : ' días ').($days < 0 ? 'antes ' : 'después ').$what,
        };
    }
}
