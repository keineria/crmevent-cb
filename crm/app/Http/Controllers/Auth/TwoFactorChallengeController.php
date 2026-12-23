<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Second step of the sign-in. The password was already checked; who it was is kept in the session for 10 minutes.
 */
class TwoFactorChallengeController extends Controller
{
    public const SESSION_KEY = 'two_factor.pending';

    private const MINUTES = 10;

    private const ATTEMPTS = 5;

    public static function begin(Request $request, User $user, bool $remember): void
    {
        $request->session()->put(self::SESSION_KEY, ['id' => $user->id, 'remember' => $remember, 'at' => now()->timestamp]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        return $this->pendingUser($request)
            ? Inertia::render('auth/two-factor-challenge')
            : redirect()->route('login');
    }

    public function store(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Pasó mucho tiempo. Ingresa de nuevo tu correo y contraseña.']);
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => 'Escribe el código.']);

        $key = "two-factor:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            throw ValidationException::withMessages(['code' => 'Demasiados intentos. Espera '.ceil(RateLimiter::availableIn($key) / 60).' minutos y vuelve a probar.']);
        }

        $how = $twoFactor->verify($user, $data['code']);
        if (! $how) {
            RateLimiter::hit($key, 15 * 60);
            AuditLog::record('auth.two_factor_failed', $user, user: $user);

            throw ValidationException::withMessages(['code' => 'El código no es correcto o ya venció. Escribe el que muestra la aplicación en este momento.']);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull(self::SESSION_KEY)['remember'];
        Auth::login($user, $remember);
        $request->session()->regenerate();

        if ($how === 'recovery') {
            AuditLog::record('auth.two_factor_recovery', $user, ['codigos_restantes' => count($user->two_factor_recovery_codes ?? [])]);
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        if (! $pending || $pending['at'] < now()->subMinutes(self::MINUTES)->timestamp) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        $user = User::find($pending['id']);

        return $user?->isActive() && $user->hasTwoFactor() ? $user : null;
    }
}
