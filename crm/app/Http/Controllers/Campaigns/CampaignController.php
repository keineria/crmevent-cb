<?php

namespace App\Http\Controllers\Campaigns;

use App\Http\Controllers\Controller;
use App\Mail\CampaignMail;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\CampaignClick;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactEdition;
use App\Models\MailSetting;
use App\Models\MailTemplate;
use App\Services\Campaigns\AudiencePresets;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Campaigns\CampaignRenderer;
use App\Services\Campaigns\CampaignSales;
use App\Services\Campaigns\FairCalendar;
use App\Services\Campaigns\ScheduleAnchor;
use App\Services\Campaigns\Segment;
use App\Services\Campaigns\SendWindow;
use App\Services\Mail\CrmMailer;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CampaignController extends Controller
{
    /** Dates in forms are typed in the fair's time zone. */
    public const TIMEZONE = 'America/Bogota';

    public function __construct(private CampaignDispatcher $dispatcher, private FairCalendar $fairs, private ScheduleAnchor $anchors) {}

    public function index(Request $request): Response
    {
        $campaigns = Campaign::query()
            ->withStats()
            ->with('creator:id,name')
            ->orderByRaw('case when status in (?, ?, ?) then 0 else 1 end', [Campaign::SENDING, Campaign::PAUSED, Campaign::SCHEDULED])
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->through(fn (Campaign $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'subject' => $c->subject,
                'status' => $c->status,
                'segment' => Segment::describe($c->segment),
                'scheduled_at' => $c->scheduled_at?->toIso8601String(),
                'anchor' => $c->schedule_anchor ? $this->anchors->describe($c->schedule_anchor) : null,
                'open_until' => $c->status === Campaign::SENDING && $c->isOpen() ? $c->continuous_until->toDateString() : null,
                'started_at' => $c->started_at?->toIso8601String(),
                'updated_at' => $c->updated_at->toIso8601String(),
                'creator' => $c->creator?->name,
                ...$this->stats($c),
            ]);

        return Inertia::render('campaigns/index', [
            'campaigns' => $campaigns,
            'templates' => MailTemplate::forCampaigns()->orderBy('name')->get(['id', 'name']),
            'canEdit' => $request->user()->hasAnyRole(Roles::CAMPAIGN_EDITORS),
            'senderReady' => $this->senderReady(),
            'fair' => $this->fair(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'template_id' => ['nullable', 'integer', 'exists:mail_templates,id'],
            'audience_name' => ['nullable', 'string', 'max:120'],
            ...Segment::rules(),
        ]);
        $template = isset($data['template_id']) ? MailTemplate::forCampaigns()->find($data['template_id']) : null;

        $campaign = Campaign::create([
            'name' => $template ? "{$template->name} · ".now(self::TIMEZONE)->translatedFormat('j M Y') : ($data['audience_name'] ?? 'Nueva campaña'),
            'subject' => $template->subject ?? '',
            'preheader' => $template?->preheader,
            'body' => $template->body ?? "# Hola {{nombre|amigo}}\n\nEscribe aquí tu mensaje.\n\n[[Ver más|https://colombiabirdfair.com]]",
            'body_format' => $template->body_format ?? CampaignRenderer::FORMAT_MARKDOWN,
            'segment' => Segment::clean($data['segment'] ?? []),
            'status' => Campaign::DRAFT,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        AuditLog::record('campaign.created', $campaign, $template ? ['plantilla' => $template->name] : []);

        return to_route('campaigns.edit', $campaign);
    }

    public function edit(Request $request, Campaign $campaign): Response|RedirectResponse
    {
        if (! $campaign->isEditable()) {
            return to_route('campaigns.show', $campaign);
        }

        $broadcast = MailSetting::where('profile', MailSetting::PROFILE_BROADCAST)->first();
        [$hourly, $daily] = $this->dispatcher->limits();

        return Inertia::render('campaigns/edit', [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'subject' => $campaign->subject,
                'preheader' => $campaign->preheader,
                'body' => $campaign->body,
                'body_format' => $campaign->body_format,
                'segment' => (object) Segment::clean($campaign->segment),
                'status' => $campaign->status,
                'scheduled_at' => $campaign->scheduled_at?->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i'),
                'anchor' => $campaign->schedule_anchor,
                'anchor_label' => $campaign->schedule_anchor ? $this->anchors->describe($campaign->schedule_anchor) : null,
                'business_hours' => $campaign->business_hours ?? true,
                'continuous_until' => $campaign->continuous_until?->toDateString(),
            ],
            'options' => Segment::options(),
            'audiences' => [
                ...CampaignAudience::orderBy('name')->get()->map(fn (CampaignAudience $a) => ['group' => 'Guardados', 'name' => $a->name, 'segment' => (object) $a->segment]),
                ...array_map(fn (array $p) => ['group' => $p['group'], 'name' => $p['name'], 'segment' => (object) $p['segment']], app(AudiencePresets::class)->all()),
            ],
            'fair' => $this->fair(),
            'window' => SendWindow::LABEL,
            'fields' => CampaignRenderer::FIELDS,
            'sender' => [
                'ready' => $this->senderReady(),
                'from' => $broadcast?->from_address ? trim("{$broadcast->from_name} <{$broadcast->from_address}>") : null,
                'hourly' => $hourly,
                'daily' => $daily,
            ],
            'testEmail' => $request->user()->email,
        ]);
    }

    public function update(Request $request, Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isEditable(), 409, 'La campaña ya empezó a enviarse.');

        $data = $request->validate([...self::contentRules(), ...Segment::rules()]);

        $campaign->fill([
            'name' => $data['name'],
            'subject' => $data['subject'] ?? '',
            'preheader' => $data['preheader'] ?? null,
            'body' => $data['body'] ?? '',
            'body_format' => $data['body_format'] ?? CampaignRenderer::FORMAT_MARKDOWN,
            'segment' => Segment::clean($data['segment'] ?? []),
        ]);
        $changed = array_keys($campaign->getDirty());
        $campaign->updated_by = $request->user()->id;
        $campaign->save();
        if ($changed) {
            AuditLog::record('campaign.updated', $campaign, ['campos' => $changed]);
        }

        return back()->with('success', 'Campaña guardada.');
    }

    public function destroy(Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === Campaign::DRAFT, 409, 'Solo se pueden borrar borradores.');

        AuditLog::record('campaign.deleted', $campaign, ['nombre' => $campaign->name]);
        $campaign->delete();

        return to_route('campaigns.index')->with('success', 'Borrador eliminado.');
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:200'],
            'preheader' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:100000'],
            'body_format' => ['nullable', 'in:markdown,html'],
        ]);

        $mail = new CampaignMail($this->sampleContact(), $data['subject'] ?? '', $data['preheader'] ?? null, $data['body'] ?? '',
            format: $data['body_format'] ?? CampaignRenderer::FORMAT_MARKDOWN);

        return response()->json([
            'subject' => app(CampaignRenderer::class)->subject($data['subject'] ?? '', $mail->contact),
            'html' => $mail->renderHtml(),
        ]);
    }

    public function count(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...Segment::rules(),
            'people' => ['nullable', 'boolean'],
            'business_hours' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $segment = $data['segment'] ?? [];
        $count = Segment::query($segment)->count();
        $startsAt = isset($data['starts_at']) ? $this->localTime($data['starts_at']) : now();

        return response()->json([
            'count' => $count,
            'unreachable' => Segment::matching($segment)->count() - $count,
            'summary' => Segment::describe($segment),
            'finishes_at' => $count
                ? $this->dispatcher->estimateFinish($count, $startsAt->isPast() ? now() : $startsAt, $request->boolean('business_hours', true))->toIso8601String()
                : null,
            'people' => $request->boolean('people') ? $this->people($segment) : [],
        ]);
    }

    /**
     * A look at who is in the segment, the biggest spenders first.
     *
     * @param  array<string, mixed>  $segment
     * @return list<array<string, mixed>>
     */
    private function people(array $segment): array
    {
        $held = $this->fairs->heldYears();

        return Segment::query($segment)
            ->withCount(['editions as fairs' => fn ($q) => $q->where('role', ContactEdition::ROLE_ATTENDEE)->whereIn('year', $held)])
            ->withSum(['editions as spent_total' => fn ($q) => $q->where('role', ContactEdition::ROLE_ATTENDEE)], 'spent')
            ->orderByDesc('spent_total')->orderByDesc('fairs')->orderBy('id')
            ->limit(20)->get()
            ->map(fn (Contact $c) => [
                'id' => $c->id,
                'name' => $c->fullName() ?: $c->email,
                'city' => $c->city,
                'fairs' => (int) $c->fairs,
                'spent' => $c->spent_total === null ? null : (float) $c->spent_total,
                'favorite' => Contact::PRODUCTS[$c->favorite_product] ?? null,
            ])->all();
    }

    public function test(Request $request, Campaign $campaign, CrmMailer $mailer): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        if (! $this->senderReady()) {
            return back()->with('error', 'Primero configura y verifica el correo de difusión en Configuración › Correo de envíos.');
        }

        $mail = new CampaignMail($this->sampleContact(), "[Prueba] {$campaign->subject}", $campaign->preheader, $campaign->body, format: $campaign->body_format);

        try {
            $mailer->for(MailSetting::PROFILE_BROADCAST)->to($data['email'])->send($mail);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'El servidor de correo rechazó la prueba: '.$e->getMessage());
        }

        AuditLog::record('campaign.tested', $campaign, ['correo' => $data['email']]);

        return back()->with('success', "Prueba enviada a {$data['email']}. Revisa también la carpeta de spam.");
    }

    public function launch(Request $request, Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isEditable(), 409, 'La campaña ya empezó a enviarse.');

        $data = $request->validate([
            'scheduled_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'business_hours' => ['nullable', 'boolean'],
            'continuous_until' => ['nullable', 'date_format:Y-m-d'],
            ...ScheduleAnchor::rules(),
        ]);

        if ($problem = $this->notReady($campaign)) {
            return back()->with('error', $problem);
        }

        $anchor = $data['anchor'] ?? null;
        $scheduledAt = isset($data['scheduled_at']) ? $this->localTime($data['scheduled_at']) : null;
        if ($scheduledAt && $scheduledAt->isPast()) {
            $scheduledAt = null;
        }
        if ($anchor) {
            $scheduledAt = $this->anchors->resolve($anchor);
            if (! $scheduledAt) {
                return back()->with('error', 'Esa feria o actividad aún no tiene fecha en el CRM.');
            }
            if ($scheduledAt->isPast()) {
                return back()->with('error', $this->anchors->describe($anchor).' ya pasó ('.$scheduledAt->setTimezone(self::TIMEZONE)->locale('es')->translatedFormat('j M Y').'). Elige otra fecha.');
            }
        }

        $until = $data['continuous_until'] ?? null;
        $starts = ($scheduledAt ?? now())->copy()->setTimezone(self::TIMEZONE)->toDateString();
        if ($until && $until < $starts) {
            return back()->with('error', 'La fecha final de la campaña abierta debe ser posterior al envío.');
        }
        // An open or scheduled campaign may start with nobody: people enter the audience later.
        if (! $until && ! $scheduledAt && ! Segment::query($campaign->segment)->exists()) {
            return back()->with('error', 'Nadie del público elegido acepta difusiones. Cambia los filtros.');
        }

        $campaign->update([
            'scheduled_at' => $scheduledAt,
            'schedule_anchor' => $anchor,
            'business_hours' => $request->boolean('business_hours', true),
            'continuous_until' => $until,
            'updated_by' => $request->user()->id,
        ]);
        $this->dispatcher->launch($campaign);
        AuditLog::record($scheduledAt ? 'campaign.scheduled' : 'campaign.launched', $campaign, array_filter([
            'programada' => $scheduledAt?->toIso8601String(),
            'publico' => $campaign->recipients()->count() ?: null,
        ]));

        return to_route('campaigns.show', $campaign)->with('success', $scheduledAt
            ? 'Campaña programada para el '.$scheduledAt->setTimezone(self::TIMEZONE)->translatedFormat('j \d\e F \a \l\a\s g:i a').'.'
            : 'La campaña empezó a enviarse.');
    }

    public function pause(Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === Campaign::SENDING, 409);

        $campaign->update(['status' => Campaign::PAUSED]);
        AuditLog::record('campaign.paused', $campaign);

        return back()->with('success', 'Envío en pausa. Los correos que ya estaban en cola pueden salir en el próximo minuto.');
    }

    public function resume(Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === Campaign::PAUSED, 409);

        $campaign->update(['status' => Campaign::SENDING]);
        AuditLog::record('campaign.resumed', $campaign);

        return back()->with('success', 'Envío reanudado.');
    }

    public function cancel(Campaign $campaign): RedirectResponse
    {
        if ($campaign->status === Campaign::SCHEDULED) {
            $campaign->update(['status' => Campaign::DRAFT, 'scheduled_at' => null, 'schedule_anchor' => null]);
            AuditLog::record('campaign.unscheduled', $campaign);

            return to_route('campaigns.edit', $campaign)->with('success', 'Se quitó la programación. La campaña volvió a borrador.');
        }

        abort_unless(in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED], true), 409);

        DB::transaction(function () use ($campaign) {
            $campaign->update(['status' => Campaign::CANCELLED, 'finished_at' => now()]);
            $campaign->recipients()->where('status', CampaignRecipient::PENDING)->update(['status' => CampaignRecipient::SKIPPED, 'error' => 'Campaña cancelada.']);
        });
        AuditLog::record('campaign.cancelled', $campaign);

        return back()->with('success', 'Campaña cancelada. No saldrán más correos.');
    }

    /**
     * Splits a draft into one scheduled campaign per loyalty level: those who came to more fairs get it first.
     */
    public function stagger(Request $request, Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === Campaign::DRAFT, 409, 'Solo se puede escalonar un borrador.');

        $data = $request->validate([
            'levels' => ['required', 'array', 'min:2', 'max:8'],
            'levels.*' => ['integer', 'between:0,20', 'distinct'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'gap_days' => ['required', 'integer', 'between:1,30'],
            'business_hours' => ['nullable', 'boolean'],
        ]);
        if ($problem = $this->notReady($campaign)) {
            return back()->with('error', $problem);
        }
        $start = $this->localTime($data['starts_at']);
        if ($start->isPast()) {
            return back()->with('error', 'La primera fecha ya pasó. Elige otra.');
        }

        $levels = collect($data['levels'])->map(fn ($l) => (int) $l)->sortDesc()->values();
        $name = $campaign->name;

        DB::transaction(function () use ($campaign, $levels, $start, $data, $request, $name) {
            foreach ($levels as $i => $level) {
                $max = $i === 0 ? null : $levels[$i - 1] - 1;
                $wave = $i === 0 ? $campaign : new Campaign([
                    ...$campaign->only(['subject', 'preheader', 'body', 'body_format']), 'created_by' => $request->user()->id,
                ]);
                $wave->fill([
                    'name' => mb_substr($name, 0, 90).' · '.match (true) {
                        $max === null => "{$level} o más ferias",
                        $max === 0 => 'nunca han ido',
                        $level === $max => $level === 1 ? '1 feria' : "{$level} ferias",
                        default => "{$level} a {$max} ferias",
                    },
                    'segment' => Segment::clean([...($campaign->segment ?? []), 'min_visitas' => $level, 'max_visitas' => $max]),
                    'status' => Campaign::SCHEDULED,
                    'scheduled_at' => $start->copy()->addDays($i * $data['gap_days']),
                    'schedule_anchor' => null,
                    'continuous_until' => null,
                    'business_hours' => $request->boolean('business_hours', true),
                    'updated_by' => $request->user()->id,
                ])->save();
            }
        });
        AuditLog::record('campaign.staggered', $campaign, ['niveles' => $levels->all(), 'días entre envíos' => $data['gap_days']]);

        return to_route('campaigns.index')->with('success', "Quedaron programadas {$levels->count()} campañas, una por nivel de fidelidad.");
    }

    /**
     * Closes an open campaign: nobody new is added and it ends when the emails in line have gone out.
     */
    public function finish(Campaign $campaign): RedirectResponse
    {
        abort_unless(in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED], true) && $campaign->continuous_until, 409);

        $campaign->update(['continuous_until' => null]);
        $this->dispatcher->finishIfDone($campaign);
        AuditLog::record('campaign.closed', $campaign);

        return back()->with('success', 'La campaña ya no agrega personas nuevas.');
    }

    /**
     * A draft with the same email for the people who did (or didn't do) something with this campaign.
     */
    public function followUp(Request $request, Campaign $campaign): RedirectResponse
    {
        $data = $request->validate(['accion' => ['required', 'in:no_abrio,no_clic,clic']]);

        $copy = Campaign::create([
            ...$campaign->only(['subject', 'preheader', 'body', 'body_format']),
            'name' => mb_substr($campaign->name, 0, 90).' · '.['no_abrio' => 'no abrieron', 'no_clic' => 'abrieron sin clic', 'clic' => 'hicieron clic'][$data['accion']],
            'segment' => ['campana_id' => $campaign->id, 'campana_accion' => $data['accion']],
            'status' => Campaign::DRAFT,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        AuditLog::record('campaign.duplicated', $copy, ['original' => $campaign->name]);

        return to_route('campaigns.edit', $copy)->with('success', 'Borrador listo con ese público. Cambia el asunto antes de enviarlo.');
    }

    public function retry(Campaign $campaign): RedirectResponse
    {
        abort_unless(in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED, Campaign::SENT], true), 409);

        $count = $campaign->recipients()->where('status', CampaignRecipient::FAILED)->update(['status' => CampaignRecipient::PENDING, 'error' => null]);

        if ($count && $campaign->status === Campaign::SENT) {
            $campaign->update(['status' => Campaign::SENDING, 'finished_at' => null]);
        }
        if ($count) {
            AuditLog::record('campaign.retried', $campaign, ['correos' => $count]);
        }

        return back()->with('success', $count ? "Se volverán a intentar {$count} correos." : 'No hay correos fallidos.');
    }

    public function duplicate(Request $request, Campaign $campaign): RedirectResponse
    {
        $copy = Campaign::create([
            ...$campaign->only(['subject', 'preheader', 'body', 'body_format', 'segment']),
            'name' => "{$campaign->name} (copia)",
            'status' => Campaign::DRAFT,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        AuditLog::record('campaign.duplicated', $copy, ['original' => $campaign->name]);

        return to_route('campaigns.edit', $copy)->with('success', 'Copia creada como borrador.');
    }

    public function show(Request $request, Campaign $campaign, CampaignSales $sales): Response|RedirectResponse
    {
        $canEdit = $request->user()->hasAnyRole(Roles::CAMPAIGN_EDITORS);

        if ($campaign->status === Campaign::DRAFT && $canEdit) {
            return to_route('campaigns.edit', $campaign);
        }

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'estado' => ['nullable', 'in:sent,failed,skipped,pending,opened,clicked,unsubscribed,bounced'],
        ]);

        $campaign->loadMissing('creator:id,name');
        $stats = $this->stats(Campaign::withStats()->findOrFail($campaign->id));
        $stats['unsubscribed'] = $this->unsubscribed($campaign)->count();
        $stats['bounced'] = $campaign->recipients()->whereNotNull('bounced_at')->count();

        $recipients = $campaign->recipients()
            ->with('contact:id,first_name,last_name')
            ->when($filters['q'] ?? null, fn (Builder $q, string $term) => $q->where('email', 'like', "%{$term}%"))
            ->when($filters['estado'] ?? null, fn (Builder $q, string $status) => match ($status) {
                'opened' => $q->whereNotNull('opened_at'),
                'clicked' => $q->whereNotNull('clicked_at'),
                'bounced' => $q->whereNotNull('bounced_at'),
                'pending' => $q->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::QUEUED]),
                'unsubscribed' => $q->whereIn('id', $this->unsubscribed($campaign)->select('campaign_recipients.id')),
                default => $q->where('status', $status),
            })
            ->orderByRaw('case when status = ? then 0 else 1 end', [CampaignRecipient::FAILED])
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (CampaignRecipient $r) => [
                'id' => $r->id,
                'contact_id' => $r->contact_id,
                'name' => $r->contact?->fullName() ?: null,
                'email' => $r->email,
                'status' => $r->status,
                'error' => $r->error,
                'sent_at' => $r->sent_at?->toIso8601String(),
                'opened_at' => $r->opened_at?->toIso8601String(),
                'clicked_at' => $r->clicked_at?->toIso8601String(),
                'click_count' => $r->click_count,
                'bounce' => $r->bounce_type,
            ]);

        $links = CampaignClick::query()
            ->join('campaign_recipients as r', 'r.id', '=', 'campaign_clicks.campaign_recipient_id')
            ->where('r.campaign_id', $campaign->id)
            ->groupBy('campaign_clicks.url')
            ->selectRaw('campaign_clicks.url, count(*) as clicks, count(distinct r.id) as people')
            ->orderByDesc('people')
            ->limit(10)
            ->get();

        [$hourly, $daily] = $this->dispatcher->limits();

        return Inertia::render('campaigns/show', [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'subject' => $campaign->subject,
                'status' => $campaign->status,
                'segment' => Segment::describe($campaign->segment),
                'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
                'started_at' => $campaign->started_at?->toIso8601String(),
                'finished_at' => $campaign->finished_at?->toIso8601String(),
                'creator' => $campaign->creator?->name,
                'anchor' => $campaign->schedule_anchor ? $this->anchors->describe($campaign->schedule_anchor) : null,
                'open_until' => $campaign->isOpen() ? $campaign->continuous_until->toDateString() : null,
                'waiting_until' => $campaign->status === Campaign::SENDING && $campaign->business_hours && $stats['pending'] > 0 && ! SendWindow::isOpen()
                    ? SendWindow::nextOpen()->toIso8601String() : null,
            ],
            'stats' => $stats,
            'sales' => $sales->after($campaign),
            'links' => $links->map(fn ($l) => ['url' => $l->url, 'clicks' => (int) $l->clicks, 'people' => (int) $l->people]),
            'recipients' => $recipients,
            'filters' => (object) $filters,
            'pace' => ['hourly' => $hourly, 'daily' => $daily],
            'tracking' => [
                'opens' => (bool) MailSetting::where('profile', MailSetting::PROFILE_BROADCAST)->value('track_opens'),
                'clicks' => (bool) MailSetting::where('profile', MailSetting::PROFILE_BROADCAST)->value('track_clicks'),
            ],
            'canEdit' => $canEdit,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function contentRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:200'],
            'preheader' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:100000'],
            'body_format' => ['nullable', 'in:markdown,html'],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function stats(Campaign $c): array
    {
        return [
            'recipients' => (int) $c->recipients_count,
            'sent' => (int) $c->sent_count,
            'failed' => (int) $c->failed_count,
            'skipped' => (int) $c->skipped_count,
            'pending' => (int) $c->pending_count,
            'opened' => (int) $c->opened_count,
            'clicked' => (int) $c->clicked_count,
        ];
    }

    /**
     * Recipients who unsubscribed after this campaign reached them.
     *
     * @return Builder<CampaignRecipient>
     */
    private function unsubscribed(Campaign $campaign): Builder
    {
        return CampaignRecipient::query()
            ->join('contacts', 'contacts.id', '=', 'campaign_recipients.contact_id')
            ->where('campaign_recipients.campaign_id', $campaign->id)
            ->whereNotNull('campaign_recipients.sent_at')
            ->whereColumn('contacts.unsubscribed_at', '>=', 'campaign_recipients.sent_at');
    }

    /** What still keeps a campaign from being sent, or null when it can go. */
    private function notReady(Campaign $campaign): ?string
    {
        $missing = collect(['subject' => 'el asunto', 'body' => 'el contenido'])->filter(fn ($label, $field) => trim((string) $campaign->{$field}) === '');

        return match (true) {
            $missing->isNotEmpty() => 'Falta '.$missing->implode(' y ').'.',
            ! $this->senderReady() => 'Primero configura y verifica el correo de difusión en Configuración › Correo de envíos.',
            default => null,
        };
    }

    /** A date typed in a form, in the fair's time zone. */
    private function localTime(string $value): Carbon
    {
        return Carbon::createFromFormat('Y-m-d\TH:i', $value, self::TIMEZONE)->utc();
    }

    /**
     * @return array{year: int, start: string, end: string, days: int}|null
     */
    private function fair(): ?array
    {
        $fair = $this->fairs->next();

        return $fair ? [
            'year' => $fair['year'],
            'start' => $fair['start']->toDateString(),
            'end' => $fair['end']->toDateString(),
            'days' => max(0, (int) now(self::TIMEZONE)->startOfDay()->diffInDays($fair['start'])),
        ] : null;
    }

    private function senderReady(): bool
    {
        return (bool) MailSetting::where('profile', MailSetting::PROFILE_BROADCAST)->first()?->isActive();
    }

    private function sampleContact(): Contact
    {
        // Always the same made-up person, so the preview doesn't jump around and tests never show real data.
        return CampaignRenderer::sampleContact();
    }
}
