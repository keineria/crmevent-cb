<?php

namespace App\Services\CheckIn;

use App\Models\EventActivity;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * The outing's list on paper, for places with no signal: A4 landscape with a box to tick each arrival.
 */
class GuideSheetPdf
{
    public function __construct(private readonly TripRoster $roster) {}

    public function render(EventActivity $trip): string
    {
        $fonts = storage_path('app/private/dompdf-fonts');
        if (! is_dir($fonts)) {
            mkdir($fonts, 0775, true);
        }

        $options = new Options;
        $options->setChroot([resource_path('fonts/certificates')]);
        $options->setFontDir($fonts);
        $options->setFontCache($fonts);
        $options->setTempDir(sys_get_temp_dir());
        $options->setIsRemoteEnabled(false);

        $people = $this->roster->for($trip->evr_id);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('checkin.guide-pdf', [
            'trip' => $trip,
            'people' => $people,
            'meals' => TripRoster::meals($people),
            'fonts' => resource_path('fonts/certificates'),
        ])->render(), 'UTF-8');
        $dompdf->setPaper('a4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
