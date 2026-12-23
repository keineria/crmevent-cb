<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\HumanCheck;
use App\Services\Portal\ParticipantPortal;
use App\Support\VisitorLanguage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Inscritos": participants check their own registration with their document number. Read only.
 */
class PortalController extends Controller
{
    /** How long a result stays on screen before the document has to be typed again. */
    private const RESULT_MINUTES = 15;

    /** Lookups of one document in ten minutes, so nobody walks through someone else's number by retrying. */
    private const LOOKUPS_PER_DOCUMENT = 5;

    private const MESSAGES = [
        'es' => [
            'not_found' => 'No encontramos una inscripción pagada con ese documento. Revisa el número; si pagaste hace poco, puede tardar unos minutos en aparecer.',
            'too_many' => 'Demasiadas consultas para este documento. Espera unos minutos e intenta de nuevo.',
            'human' => 'La verificación no es correcta. Inténtalo de nuevo.',
            'human_required' => 'Confirma que no eres un robot.',
            'document' => 'Escribe solo el número del documento, sin otros signos.',
        ],
        'en' => [
            'not_found' => 'We couldn’t find a paid registration with that document. Check the number; if you paid recently, it can take a few minutes to show up.',
            'too_many' => 'Too many searches for this document. Wait a few minutes and try again.',
            'human' => 'The verification is not correct. Try again.',
            'human_required' => 'Confirm that you are not a robot.',
            'document' => 'Enter only the document number, without other signs.',
        ],
    ];

    public function __construct(private ParticipantPortal $portal, private HumanCheck $human) {}

    public function show(Request $request): Response|RedirectResponse
    {
        // The language button: remember the choice on this device and come back to a clean address.
        if (in_array($request->query('idioma'), VisitorLanguage::ALL, true)) {
            return redirect()->route('portal.show')->withCookie(cookie(VisitorLanguage::COOKIE, $request->query('idioma'), 60 * 24 * 365));
        }
        $lang = $this->useLanguage($request);

        $lookup = $request->session()->get(ParticipantPortal::SESSION_KEY);
        $fresh = is_array($lookup) && ($lookup['at'] ?? 0) > now()->subMinutes(self::RESULT_MINUTES)->getTimestamp();
        $people = $fresh ? $this->portal->lookup((string) $lookup['document']) : [];

        if (! $people) {
            $request->session()->forget(ParticipantPortal::SESSION_KEY);
        }

        return Inertia::render('portal/index', [
            'lang' => $lang,
            'people' => $people,
            'challenge' => $people ? null : $this->human->challenge($request),
            'helpEmail' => config('crm.portal_help_email'),
        ]);
    }

    public function lookup(Request $request): RedirectResponse
    {
        $messages = self::MESSAGES[$this->useLanguage($request)];

        // Honeypot: people never see this field.
        if (filled($request->input('website'))) {
            return back()->with('error', $messages['not_found']);
        }

        $data = $request->validate([
            'document' => ['required', 'string', 'min:4', 'max:32', 'regex:/^[A-Za-z0-9.\-\s]+$/'],
            'human' => ['required', 'string', 'max:4096'],
        ], [
            'document.*' => $messages['document'],
            'human.required' => $messages['human_required'],
        ]);

        if (! $this->human->passes($request, $data['human'])) {
            return back()->withErrors(['human' => $messages['human']])->withInput($request->only('document'));
        }

        $document = ParticipantPortal::normalize($data['document']);
        $key = 'portal-lookup:'.sha1($document);
        if (RateLimiter::tooManyAttempts($key, self::LOOKUPS_PER_DOCUMENT)) {
            return back()->with('error', $messages['too_many']);
        }
        RateLimiter::hit($key, 600);

        if (! $this->portal->lookup($document)) {
            return back()->with('error', $messages['not_found'])
                ->withInput($request->only('document'));
        }

        $request->session()->put(ParticipantPortal::SESSION_KEY, ['document' => $document, 'at' => now()->getTimestamp()]);

        return redirect()->route('portal.show');
    }

    public function clear(Request $request): RedirectResponse
    {
        $request->session()->forget(ParticipantPortal::SESSION_KEY);

        return redirect()->route('portal.show');
    }

    private function useLanguage(Request $request): string
    {
        $lang = VisitorLanguage::of($request);
        app()->setLocale($lang);

        return $lang;
    }
}
