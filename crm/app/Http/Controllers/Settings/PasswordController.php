<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Auth\TwoFactor;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(Request $request, TwoFactor $twoFactor): Response
    {
        $user = $request->user();
        $pending = $user->two_factor_secret && ! $user->hasTwoFactor();

        return Inertia::render('settings/password', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'twoFactor' => [
                'enabled' => $user->hasTwoFactor(),
                'since' => $user->two_factor_confirmed_at?->toIso8601String(),
                'codes_left' => count($user->two_factor_recovery_codes ?? []),
                'setup' => $pending ? ['qr' => $twoFactor->qrSvg($user), 'secret' => $user->two_factor_secret] : null,
            ],
            'recoveryCodes' => $request->session()->get('recoveryCodes'),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);
        AuditLog::record('password.updated', $request->user());

        return back();
    }
}
