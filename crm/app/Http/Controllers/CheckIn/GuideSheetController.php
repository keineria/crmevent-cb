<?php

namespace App\Http\Controllers\CheckIn;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EventActivity;
use App\Models\GuideSheet;
use App\Services\CheckIn\GuideSheetPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * "Hoja del guía" of an outing: the PDF to print and the private link for the guide's phone.
 */
class GuideSheetController extends Controller
{
    public function pdf(int $trip, GuideSheetPdf $pdf): Response
    {
        $activity = $this->trip($trip);
        AuditLog::record('guide.printed', null, ['salida' => $activity->name]);

        return response($pdf->render($activity), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="hoja-guia-'.Str::slug($activity->name).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** A new link always replaces the previous one. */
    public function store(Request $request, int $trip): RedirectResponse
    {
        $activity = $this->trip($trip);
        $data = $request->validate(['guide_name' => ['nullable', 'string', 'max:120']]);
        GuideSheet::issue($activity, $data['guide_name'] ?? null, $request->user());
        AuditLog::record('guide.created', null, ['salida' => $activity->name, 'guia' => $data['guide_name'] ?? null]);

        return back();
    }

    public function destroy(int $trip): RedirectResponse
    {
        $activity = $this->trip($trip);
        GuideSheet::where('evr_activity_id', $trip)->delete();
        AuditLog::record('guide.revoked', null, ['salida' => $activity->name]);

        return back()->with('success', 'El enlace del guía ya no abre la lista.');
    }

    private function trip(int $evrId): EventActivity
    {
        return EventActivity::where('evr_id', $evrId)->where('type', 'birding')->firstOrFail();
    }
}
