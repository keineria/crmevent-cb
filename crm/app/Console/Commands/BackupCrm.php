<?php

namespace App\Console\Commands;

use App\Models\MailSetting;
use App\Models\User;
use App\Services\Backup\Backups;
use App\Services\Mail\CrmMailer;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Throwable;

class BackupCrm extends Command
{
    protected $signature = 'crm:backup';

    protected $description = 'Guarda una copia de la base de datos y de los archivos subidos';

    public function handle(Backups $backups, CrmMailer $mailer): int
    {
        try {
            $this->info('Copia lista: '.$backups->create());

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            $this->warnAdmins($mailer, $e->getMessage());

            return self::FAILURE;
        }
    }

    private function warnAdmins(CrmMailer $mailer, string $reason): void
    {
        $emails = User::role(Roles::ADMIN)->whereNull('deactivated_at')->pluck('email')->all();
        if (! $emails) {
            return;
        }

        try {
            $mailer->firstActive(MailSetting::PROFILE_TRANSACTIONAL, MailSetting::PROFILE_BROADCAST)->raw(
                "La copia de seguridad de esta noche no se pudo hacer.\n\nMotivo: {$reason}\n\nRevisa ".route('backups.index'),
                fn (Message $m) => $m->to($emails)->subject('El CRM no pudo hacer su copia de seguridad'),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
