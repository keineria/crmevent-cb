<?php

namespace App\Http\Controllers\CheckIn;

use App\Http\Controllers\Controller;
use App\Jobs\SendTripNotice;
use App\Models\AuditLog;
use App\Models\EventActivity;
use App\Models\MailSetting;
use App\Models\RegistrationActivity;
use App\Models\TripNotice;
use App\Models\TripNoticeDelivery;
use App\Services\CheckIn\TripRoster;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\ZohoWhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Avisar a esta salida": the same message to everyone with a paid seat in the outing.
 */
class TripNoticeController extends Controller
{
    public function store(Request $request, int $trip, TripRoster $roster, WhatsAppSettings $whatsApp): RedirectResponse
    {
        $activity = EventActivity::where('evr_id', $trip)->where('type', 'birding')->firstOrFail();
        $data = $request->validate([
            'message' => ['required', 'string', 'min:5', 'max:'.ZohoWhatsApp::MAX_MESSAGE],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => [Rule::in(TripNoticeDelivery::CHANNELS)],
        ], ['message.*' => 'Escribe el aviso (hasta '.ZohoWhatsApp::MAX_MESSAGE.' letras).', 'channels.*' => 'Elige por dónde enviarlo.']);

        $channels = array_unique($data['channels']);
        if (in_array(TripNoticeDelivery::WHATSAPP, $channels, true) && ! $whatsApp->active()) {
            return back()->withErrors(['channels' => 'WhatsApp aún no está activo. Un administrador lo activa en Configuración › WhatsApp.']);
        }
        if (in_array(TripNoticeDelivery::MAIL, $channels, true) && ! MailSetting::where('profile', MailSetting::PROFILE_TRANSACTIONAL)->first()?->isActive()) {
            return back()->withErrors(['channels' => 'El correo transaccional no está activo. Un administrador lo activa en Configuración › Correo de envíos.']);
        }

        $rows = [];
        foreach ($roster->for($trip) as $seat) {
            foreach ($channels as $channel) {
                if ($address = $this->address($seat, $channel)) {
                    // Two people who share a phone or an email get it once.
                    $rows["{$channel}|".mb_strtolower($address)] ??= [
                        'registration_participant_id' => $seat->registration_participant_id,
                        'full_name' => $seat->participant->full_name,
                        'channel' => $channel,
                        'address' => $address,
                        'status' => TripNoticeDelivery::PENDING,
                    ];
                }
            }
        }
        if (! $rows) {
            return back()->withErrors(['channels' => 'Nadie en esta salida tiene ese dato para escribirle.']);
        }

        $notice = DB::transaction(function () use ($activity, $data, $request, $rows) {
            $notice = TripNotice::create([
                'evr_activity_id' => $activity->evr_id, 'activity_name' => $activity->name, 'message' => trim($data['message']),
                'user_id' => $request->user()->id, 'user_name' => $request->user()->name,
            ]);
            $notice->deliveries()->createMany(array_values($rows));

            return $notice;
        });
        $notice->deliveries->each(fn (TripNoticeDelivery $d) => SendTripNotice::dispatch($d));
        AuditLog::record('trip.notified', null, ['salida' => $activity->name, 'aviso' => $notice->message, 'mensajes' => count($rows)]);

        return back()->with('success', 'Aviso en camino. Abajo ves a quién le va llegando.');
    }

    public function retry(int $trip, TripNotice $notice): RedirectResponse
    {
        abort_unless($notice->evr_activity_id === $trip, 404);
        $failed = $notice->deliveries()->where('status', TripNoticeDelivery::FAILED)->get();
        foreach ($failed as $delivery) {
            $delivery->update(['status' => TripNoticeDelivery::PENDING, 'error' => null]);
            SendTripNotice::dispatch($delivery);
        }

        return back()->with('success', 'Reintentando los que fallaron.');
    }

    private function address(RegistrationActivity $seat, string $channel): ?string
    {
        return $channel === TripNoticeDelivery::WHATSAPP
            ? PhoneNumber::digits($seat->participant->whatsapp)
            : $seat->participant->qrEmail();
    }
}
