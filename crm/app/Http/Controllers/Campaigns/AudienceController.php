<?php

namespace App\Http\Controllers\Campaigns;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CampaignAudience;
use App\Services\Campaigns\AudiencePresets;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Campaigns\FairCalendar;
use App\Services\Campaigns\Segment;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Públicos: ready-made and saved sets of filters to start a campaign from.
 */
class AudienceController extends Controller
{
    public function index(Request $request, AudiencePresets $presets): Response
    {
        return Inertia::render('campaigns/audiences', [
            'presets' => array_map(fn (array $p) => [...$p, 'count' => Segment::query($p['segment'])->count()], $presets->all()),
            'saved' => CampaignAudience::with('creator:id,name')->orderBy('name')->get()->map(fn (CampaignAudience $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'summary' => Segment::describe($a->segment),
                'segment' => (object) $a->segment,
                'count' => Segment::query($a->segment)->count(),
                'creator' => $a->creator?->name,
            ]),
            'spend' => Segment::spendSummary()['years'],
            'canEdit' => $request->user()->hasAnyRole(Roles::CAMPAIGN_EDITORS),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], ...Segment::rules()]);

        $audience = CampaignAudience::create([
            'name' => $data['name'],
            'segment' => Segment::clean($data['segment'] ?? []),
            'created_by' => $request->user()->id,
        ]);
        AuditLog::record('audience.created', $audience, ['filtros' => Segment::describe($audience->segment)]);

        return back()->with('success', "Público «{$audience->name}» guardado.");
    }

    public function destroy(CampaignAudience $audience): RedirectResponse
    {
        AuditLog::record('audience.deleted', $audience, ['nombre' => $audience->name]);
        $audience->delete();

        return back()->with('success', 'Público eliminado. Las campañas que lo usaron no cambian.');
    }

    /**
     * Dates of the fair that campaigns count from.
     */
    public function saveFair(Request $request, FairCalendar $fairs, CampaignDispatcher $dispatcher): RedirectResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);
        $year = (int) substr($data['start'], 0, 4);
        $fairs->save($year, $data['start'], $data['end']);
        AuditLog::record('campaign.fair-dates', null, ['feria' => $year, 'inicio' => $data['start'], 'cierre' => $data['end']]);

        $result = $dispatcher->followTheEvent();
        $message = 'Fechas guardadas.'
            .($result['moved'] ? " Campañas movidas: {$result['moved']}." : '')
            .($result['returned'] ? " Volvieron a borrador porque su día ya pasó: {$result['returned']}." : '');

        return back()->with('success', $message);
    }
}
