<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\ZohoWhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Zoho CPaaS account that sends the notices to an outing. Admin only. */
class WhatsAppSettingsController extends Controller
{
    public function __construct(private readonly WhatsAppSettings $settings) {}

    public function edit(): Response
    {
        $saved = $this->settings->get();

        return Inertia::render('settings/whatsapp', [
            'settings' => [
                'has_token' => filled($saved['token']),
                'sender' => $saved['sender'],
                'template' => $saved['template'],
                'verified_at' => $saved['verified_at'],
            ],
            'templateText' => ZohoWhatsApp::TEMPLATE,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => [$this->settings->get()['token'] ? 'nullable' : 'required', 'string', 'max:500'],
            'sender' => ['required', 'string', 'max:120'],
            'template' => ['required', 'string', 'max:190'],
        ], ['required' => 'Este dato es obligatorio.']);

        $this->settings->save(trim((string) ($data['token'] ?? '')), trim($data['sender']), trim($data['template']));
        AuditLog::record('whatsapp.updated');

        return back()->with('success', $this->settings->active() ? 'Guardado.' : 'Guardado. Envía un mensaje de prueba para activarlo.');
    }

    public function test(Request $request, ZohoWhatsApp $whatsApp): RedirectResponse
    {
        $to = PhoneNumber::digits($request->validate(['to' => ['required', 'string', 'max:40']])['to']);
        if (! $to) {
            return back()->withErrors(['to' => 'Escribe el número con indicativo, por ejemplo +57 300 123 4567.']);
        }

        try {
            $whatsApp->send($to, $request->user()->name, 'Laguna de Sonso', 'Este es un mensaje de prueba del CRM.');
        } catch (RuntimeException $e) {
            $this->settings->markVerified(false);
            AuditLog::record('whatsapp.test_failed', null, ['motivo' => $e->getMessage()]);

            return back()->with('error', $e->getMessage());
        }

        $this->settings->markVerified(true);
        AuditLog::record('whatsapp.activated');

        return back()->with('success', "Zoho aceptó el mensaje para +{$to}. WhatsApp quedó activo. Revisa que haya llegado al celular.");
    }
}
