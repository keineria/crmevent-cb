<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Models\EventActivity;
use App\Models\GuideSheet;
use App\Models\RegistrationActivity;
use App\Services\CheckIn\CheckInDesk;
use App\Services\CheckIn\CheckInRefused;
use App\Services\CheckIn\TripRoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * The outing's list on the guide's phone. Opens with a private link, keeps working without signal (service worker) and
 * sends the arrivals when the phone is back online.
 */
class GuideSheetController extends Controller
{
    public function __construct(private readonly TripRoster $roster) {}

    public function show(string $token): Response
    {
        $sheet = GuideSheet::open()->where('token', $token)->first();
        $trip = $sheet ? EventActivity::where('evr_id', $sheet->evr_activity_id)->first() : null;
        if (! $sheet || ! $trip) {
            return response()->view('public.message', [
                'title' => 'Este enlace ya no está activo',
                'message' => 'La lista de una salida se cierra dos días después, o antes si la organización anula el enlace. Pide uno nuevo.',
            ], 410);
        }

        $sheet->forceFill(['last_opened_at' => now()])->save();
        $seats = $this->roster->for($trip->evr_id);

        return response()->view('public.guide-sheet', [
            'trip' => $trip,
            'when' => collect([
                $trip->event_date?->locale('es')->translatedFormat('l j \d\e F'),
                $trip->start_time ? substr($trip->start_time, 0, 5) : null,
                $trip->destination,
            ])->filter()->implode(' · '),
            'state' => [
                'token' => $token,
                'expires' => $sheet->expires_at->toIso8601String(),
                'syncUrl' => route('guide.sync', $token),
                'people' => $this->people($seats),
                'meals' => TripRoster::meals($seats),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Arrivals ticked or unticked on the phone, maybe hours ago. Sending the same ones twice changes nothing.
     */
    public function sync(Request $request, string $token, CheckInDesk $desk): JsonResponse
    {
        $sheet = GuideSheet::open()->where('token', $token)->first() ?? abort(410);
        $data = $request->validate([
            'changes' => ['present', 'array', 'max:200'],
            'changes.*.id' => ['required', 'integer'],
            'changes.*.arrived' => ['required', 'boolean'],
            'changes.*.at' => ['required', 'date'],
        ]);

        $seats = $this->roster->for($sheet->evr_activity_id)->keyBy('id');
        foreach ($data['changes'] as $change) {
            /** @var RegistrationActivity|null $seat */
            $seat = $seats->get($change['id']);
            if (! $seat) {
                continue;
            }

            if ($change['arrived']) {
                try {
                    $desk->checkInFromGuide($seat, $sheet->guide_name, $this->clamp($change['at'], $sheet));
                } catch (CheckInRefused) {
                    // The seat was cancelled meanwhile; the fresh list sent back shows it.
                }
            } elseif ($seat->checkIn?->method === CheckIn::METHOD_GUIDE) {
                $desk->undo($seat->checkIn);
            }
        }

        return response()->json(['people' => $this->people($this->roster->for($sheet->evr_activity_id))]);
    }

    public function worker(): Response
    {
        return response()->view('public.guide-worker', [], 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /** A phone with the wrong date can't write an arrival in the future or before the link existed. */
    private function clamp(string $at, GuideSheet $sheet): Carbon
    {
        $time = Carbon::parse($at);

        return $time->isFuture() || $time->lt($sheet->created_at) ? now() : $time;
    }

    /**
     * Only what a guide needs in the field: no document number, no email, no order.
     *
     * @return list<array<string, mixed>>
     */
    private function people($seats): array
    {
        $meals = ['traditional' => 'Tradicional', 'vegetarian' => 'Vegetariana', 'vegan' => 'Vegana'];

        return $seats->map(fn (RegistrationActivity $a) => [
            'id' => $a->id,
            'name' => $a->participant->full_name,
            'whatsapp' => $a->participant->whatsapp,
            'meal' => $meals[$a->participant->meal_type] ?? null,
            'allergies' => TripRoster::allergies($a->participant->allergies),
            'emergency' => $a->participant->emergency_phone
                ? ['name' => $a->participant->emergency_name, 'phone' => $a->participant->emergency_phone]
                : null,
            'arrived' => $a->checkIn !== null,
            // Arrivals registered by the desk can only be undone there.
            'locked' => $a->checkIn !== null && $a->checkIn->method !== CheckIn::METHOD_GUIDE,
            'at' => $a->checkIn?->checked_in_at->toIso8601String(),
        ])->values()->all();
    }
}
