<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Each person turns their own two-step sign-in on and off in Configuración › Contraseña y seguridad.
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function start(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        if ($request->user()->hasTwoFactor()) {
            return back()->with('error', 'La verificación en dos pasos ya está activa.');
        }
        $this->twoFactor->start($request->user());

        return back();
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => 'Escribe el código de 6 números.']);
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            return back();
        }

        $codes = $this->twoFactor->confirm($user, $data['code']);
        if (! $codes) {
            return back()->withErrors(['code' => 'El código no coincide. Revisa que la hora del celular sea automática y escribe el código que se ve en este momento.']);
        }
        AuditLog::record('user.two_factor_enabled', $user);

        return back()->with('success', 'Verificación en dos pasos activada.')->with('recoveryCodes', $codes);
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $this->checkPassword($request);
        abort_unless($request->user()->hasTwoFactor(), 404);
        $codes = $this->twoFactor->newRecoveryCodes($request->user());
        AuditLog::record('user.two_factor_codes', $request->user());

        return back()->with('success', 'Códigos nuevos listos. Los anteriores ya no sirven.')->with('recoveryCodes', $codes);
    }

    /** Also cancels a setup that was started and never confirmed. */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            $this->checkPassword($request);
            AuditLog::record('user.two_factor_disabled', $user);
        }
        $this->twoFactor->disable($user);

        return back()->with('success', 'La verificación en dos pasos quedó apagada.');
    }

    private function checkPassword(Request $request): void
    {
        $request->validate(['password' => ['required', 'current_password']], [
            'password.required' => 'Escribe tu contraseña.',
            'password.current_password' => 'La contraseña no es correcta.',
        ]);
    }
}
