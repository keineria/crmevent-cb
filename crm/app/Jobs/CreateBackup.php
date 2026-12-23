<?php

namespace App\Jobs;

use App\Services\Backup\Backups;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** "Hacer una copia ahora": runs in the queue so a big copy doesn't hit the web server's time limit. */
class CreateBackup implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1900;

    public int $uniqueFor = 2000;

    public function handle(Backups $backups): void
    {
        $backups->create();
    }
}
