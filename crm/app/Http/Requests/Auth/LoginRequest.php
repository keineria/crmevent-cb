<?php

namespace App\Http\Requests\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Signs the person in, or returns them still signed out when their account asks for a second step.
     *
     * @throws ValidationException
     */
    public function authenticate(): ?User
    {
        $this->ensureIsNotRateLimited();

        $blocked = null;
        $secondStep = null;
        // Runs only once the password is right.
        $canEnter = function (User $user) use (&$blocked, &$secondStep) {
            $blocked = $user->isActive() ? null : $user;
            $secondStep = ! $blocked && $user->hasTwoFactor() ? $user : null;

            return ! $blocked && ! $secondStep;
        };

        if (! Auth::attemptWhen($this->only('email', 'password'), $canEnter, $this->boolean('remember'))) {
            if ($secondStep) {
                RateLimiter::clear($this->throttleKey());

                return $secondStep;
            }

            RateLimiter::hit($this->throttleKey());

            if ($blocked) {
                AuditLog::record('auth.blocked', $blocked, user: $blocked);

                throw ValidationException::withMessages([
                    'email' => 'Tu usuario está desactivado. Pide a un administrador que lo active.',
                ]);
            }

            $known = User::where('email', mb_strtolower($this->string('email')->trim()))->first();
            AuditLog::record('auth.failed', $known, ['correo' => Str::limit((string) $this->input('email'), 120)]);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        return null;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
