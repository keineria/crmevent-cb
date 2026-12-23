<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Console\Command;

/**
 * Way back in for the only admin when the phone and the recovery codes are both lost.
 */
class DisableTwoFactor extends Command
{
    protected $signature = 'crm:disable-2fa {email}';

    protected $description = 'Apaga la verificación en dos pasos de un usuario';

    public function handle(TwoFactor $twoFactor): int
    {
        $user = User::where('email', mb_strtolower($this->argument('email')))->first();
        if (! $user) {
            $this->error('No hay un usuario con ese correo.');

            return self::FAILURE;
        }

        $twoFactor->disable($user);
        AuditLog::record('user.two_factor_reset', $user, ['desde' => 'servidor']);
        $this->info("Listo: {$user->email} entra solo con su contraseña.");

        return self::SUCCESS;
    }
}
