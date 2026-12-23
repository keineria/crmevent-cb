<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\RegistrationParticipant;
use App\Services\CheckIn\EmergencyContact;
use App\Services\Passes\PassLinks;
use App\Support\VisitorLanguage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Where people going on an outing leave someone to call, from the link in their QR email. The number already saved is
 * never shown, in case the email was forwarded.
 */
class EmergencyContactController extends Controller
{
    private const TEXTS = [
        'es' => [
            'title' => 'Contacto de emergencia',
            'intro' => '¿A quién llamamos si te pasa algo en la salida? Solo lo ve el equipo de la feria y el guía.',
            'for' => 'Inscripción de',
            'have' => 'Ya tenemos a :name. Llena el formulario si quieres cambiarlo.',
            'name' => 'Nombre de la persona',
            'phone' => 'Teléfono con indicativo del país',
            'save' => 'Guardar',
            'saved' => 'Listo, guardamos tu contacto de emergencia.',
            'errors' => ['name' => 'Escribe el nombre de la persona.', 'phone' => 'Escribe el teléfono con indicativo, por ejemplo +57 300 123 4567.'],
        ],
        'en' => [
            'title' => 'Emergency contact',
            'intro' => 'Who should we call if something happens to you during the outing? Only the fair team and your guide will see it.',
            'for' => 'Registration of',
            'have' => 'We already have :name. Fill in the form if you want to change it.',
            'name' => 'Name of the person',
            'phone' => 'Phone number with country code',
            'save' => 'Save',
            'saved' => 'Done, we saved your emergency contact.',
            'errors' => ['name' => 'Enter the name of the person.', 'phone' => 'Enter the phone number with its country code, for example +1 202 555 0123.'],
        ],
    ];

    public function show(Request $request, RegistrationParticipant $participant, string $token): View
    {
        abort_unless(PassLinks::valid($participant, PassLinks::EMERGENCY, $token), 404);
        $lang = VisitorLanguage::of($request);

        return view('public.emergency-contact', ['t' => self::TEXTS[$lang], 'lang' => $lang, 'participant' => $participant, 'title' => self::TEXTS[$lang]['title']]);
    }

    public function store(Request $request, RegistrationParticipant $participant, string $token): RedirectResponse
    {
        abort_unless(PassLinks::valid($participant, PassLinks::EMERGENCY, $token), 404);
        $errors = self::TEXTS[VisitorLanguage::of($request)]['errors'];

        $data = $request->validate(EmergencyContact::RULES, [
            'emergency_name.*' => $errors['name'],
            'emergency_phone.*' => $errors['phone'],
        ]);
        EmergencyContact::save($participant, $data['emergency_name'], $data['emergency_phone']);
        AuditLog::record('participant.emergency', $participant, ['desde' => 'enlace del correo']);

        return back()->with('saved', true);
    }
}
