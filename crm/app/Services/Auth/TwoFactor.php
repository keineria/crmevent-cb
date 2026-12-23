<?php

namespace App\Services\Auth;

use App\Models\User;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Two-step sign-in: after the password, a 6-digit code from an authenticator app (Google Authenticator, Microsoft
 * Authenticator, iPhone Passwords…) or one of the recovery codes given when it was turned on.
 */
class TwoFactor
{
    private const RECOVERY_CODES = 8;

    public function __construct(private readonly Google2FA $engine) {}

    /** Saves a new secret, still not in force until confirm() receives a valid code. */
    public function start(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $this->engine->generateSecretKey(32),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    /**
     * @return list<string>|null Recovery codes to show once, or null when the code is wrong.
     */
    public function confirm(User $user, string $code): ?array
    {
        if (! $user->two_factor_secret || ! $this->checkAppCode($user, $code)) {
            return null;
        }

        // A new remember token makes the other devices that kept the session go through the second step.
        $user->forceFill(['two_factor_confirmed_at' => now(), 'remember_token' => Str::random(60)])->save();

        return $this->newRecoveryCodes($user);
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    /**
     * @return list<string>
     */
    public function newRecoveryCodes(User $user): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
        $user->forceFill(['two_factor_recovery_codes' => array_map($this->hash(...), $codes)])->save();

        return $codes;
    }

    /**
     * @return 'app'|'recovery'|null How the person passed the second step.
     */
    public function verify(User $user, string $code): ?string
    {
        if ($this->checkAppCode($user, $code)) {
            return 'app';
        }

        $hash = $this->hash($code);
        $left = $user->two_factor_recovery_codes ?? [];
        if (! in_array($hash, $left, true)) {
            return null;
        }
        $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($left, [$hash]))])->save();

        return 'recovery';
    }

    public function otpAuthUrl(User $user): string
    {
        return $this->engine->getQRCodeUrl(config('app.name'), $user->email, $user->two_factor_secret);
    }

    public function qrSvg(User $user): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::CUSTOM,
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => true,
            'eccLevel' => EccLevel::M,
            'svgAddXmlHeader' => false,
            'connectPaths' => true,
        ])))->render($this->otpAuthUrl($user));
    }

    private function checkAppCode(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! $user->two_factor_secret || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $step = $this->engine->verifyKeyNewer($user->two_factor_secret, $code, $user->two_factor_last_step ?? 0, 1);
        if ($step === false) {
            return false;
        }

        // Only one request can move the step forward, so the same code sent twice at once passes once.
        $moved = User::whereKey($user->getKey())
            ->where(fn ($q) => $q->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update(['two_factor_last_step' => $step]);
        $user->setAttribute('two_factor_last_step', $step)->syncOriginalAttribute('two_factor_last_step');

        return $moved === 1;
    }

    private function hash(string $code): string
    {
        return hash('sha256', preg_replace('/[^a-z0-9]/', '', Str::lower($code)));
    }
}
