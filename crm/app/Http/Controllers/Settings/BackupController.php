<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\CreateBackup;
use App\Models\AuditLog;
use App\Services\Backup\Backups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Admin only. A copy holds the personal data of every attendee, so downloading asks for the password again.
 */
class BackupController extends Controller
{
    private const UNLOCK_KEY = 'backups.unlocked_until';

    private const UNLOCK_MINUTES = 10;

    public function index(Request $request, Backups $backups): Response
    {
        return Inertia::render('settings/backups', [
            'backups' => $backups->all(),
            'status' => $backups->status(),
            'keepDays' => config('crm.backups.keep_days'),
            'unlocked' => $this->unlocked($request),
        ]);
    }

    public function store(): RedirectResponse
    {
        CreateBackup::dispatch();
        AuditLog::record('backup.requested');

        return back()->with('success', 'Copia en marcha. En unos segundos aparece en la lista.');
    }

    public function unlock(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']], [
            'password.required' => 'Escribe tu contraseña.',
            'password.current_password' => 'La contraseña no es correcta.',
        ]);
        $request->session()->put(self::UNLOCK_KEY, now()->addMinutes(self::UNLOCK_MINUTES)->timestamp);
        AuditLog::record('backup.unlocked');

        return back();
    }

    public function download(Request $request, Backups $backups, string $file): BinaryFileResponse|RedirectResponse
    {
        if (! $this->unlocked($request)) {
            return redirect()->route('backups.index')->with('error', 'Confirma tu contraseña para descargar la copia.');
        }

        $path = $backups->find($file) ?? abort(404);
        AuditLog::record('backup.downloaded', null, ['archivo' => $file]);

        return response()->download($path, $file, ['Cache-Control' => 'no-store, private']);
    }

    private function unlocked(Request $request): bool
    {
        return (int) $request->session()->get(self::UNLOCK_KEY) > now()->timestamp;
    }
}
