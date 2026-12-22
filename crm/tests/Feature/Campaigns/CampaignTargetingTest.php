<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\SendCampaignEmail;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactEdition;
use App\Models\EventActivity;
use App\Models\MailSetting;
use App\Models\Registration;
use App\Models\User;
use App\Services\Campaigns\AudiencePresets;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Campaigns\CampaignRenderer;
use App\Services\Campaigns\CampaignSales;
use App\Services\Campaigns\FairCalendar;
use App\Services\Campaigns\Segment;
use App\Services\Campaigns\SendWindow;
use App\Services\Contacts\ContactInsights;
use App\Support\Roles;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CampaignTargetingTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        // A Tuesday at 10:00 in Bogotá, between the 2026 and 2027 fairs.
        $this->travelTo(Carbon::parse('2027-01-19 10:00', 'America/Bogota'));
    }

    private function user(string $role = Roles::MARKETING): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function sender(array $overrides = []): void
    {
        $setting = MailSetting::forProfile(MailSetting::PROFILE_BROADCAST);
        $setting->fill(['from_address' => 'boletin@colombiabirdfair.com', 'from_name' => 'Colombia Birdfair', 'hourly_limit' => 60, ...$overrides]);
        $setting->active_config = ['transport' => 'array'];
        $setting->save();
    }

    private function campaign(array $attributes = []): Campaign
    {
        return Campaign::create(['name' => 'Preventa', 'subject' => 'Hola', 'body' => 'Hola', 'segment' => [], 'status' => Campaign::DRAFT, ...$attributes])->refresh();
    }

    /**
     * @param  array<int, array<string, string>>  $fairs  year => columns of the fair master
     */
    private function person(array $fairs = [], array $attributes = []): Contact
    {
        $contact = Contact::factory()->mailable()->create(['is_attendee' => $fairs !== [], ...$attributes]);
        foreach ($fairs as $year => $details) {
            ContactEdition::create(['contact_id' => $contact->id, 'year' => $year, 'role' => ContactEdition::ROLE_ATTENDEE, 'details' => $details]);
        }
        app(ContactInsights::class)->refresh($contact);

        return $contact;
    }

    /**
     * @param  array<string, float>  $activities  type => total
     */
    private function order(Contact $contact, array $activities, array $attributes = []): Registration
    {
        $n = ++$this->sequence;
        $registration = Registration::create([
            'wc_order_id' => $n, 'number' => (string) $n, 'status' => 'completed', 'currency' => 'COP', 'edition_year' => 2027,
            'total' => array_sum($activities), 'ordered_at' => now()->subDay(), 'buyer_contact_id' => $contact->id, ...$attributes,
        ]);
        $participant = $registration->participants()->create(['contact_id' => $contact->id, 'evr_order_participant_id' => $n, 'evr_participant_id' => $n, 'full_name' => 'Ana']);
        foreach ($activities as $type => $total) {
            $participant->activities()->create(['evr_assignment_id' => ++$this->sequence * 100, 'evr_activity_id' => 5, 'type' => $type, 'name' => $type, 'status' => 'confirmed', 'total' => $total]);
        }
        if ($registration->isPaid()) {
            ContactEdition::firstOrCreate(['contact_id' => $contact->id, 'year' => 2027, 'role' => ContactEdition::ROLE_ATTENDEE]);
        }
        app(ContactInsights::class)->refresh($contact->fresh());

        return $registration;
    }

    /** @return list<int> */
    private function ids(array $segment): array
    {
        return Segment::query($segment)->orderBy('id')->pluck('id')->all();
    }

    public function test_number_of_fairs_counts_only_the_ones_already_held(): void
    {
        $three = $this->person([2024 => [], 2025 => [], 2026 => []]);
        $two = $this->person([2025 => [], 2026 => []]);
        $one = $this->person([2024 => []]);
        $new = $this->person();
        $this->order($two, ['conference' => 100000]);
        $this->order($new, ['conference' => 100000]);

        $this->assertSame([$three->id], $this->ids(['min_visitas' => 3]));
        $this->assertSame([$three->id, $two->id], $this->ids(['min_visitas' => 2]));
        $this->assertSame([$two->id], $this->ids(['min_visitas' => 2, 'max_visitas' => 2]));
        $this->assertSame([$new->id], $this->ids(['max_visitas' => 0]));
        $this->assertSame([], $this->ids(['min_visitas' => 4]));

        // Once the 2027 fair is over, it counts.
        $this->travelTo(Carbon::parse('2027-10-04 10:00', 'America/Bogota'));
        $this->assertSame([$three->id, $two->id], $this->ids(['min_visitas' => 3]));
        $this->assertSame([$one->id, $new->id], $this->ids(['max_visitas' => 1]));
    }

    public function test_years_attended_all_and_none(): void
    {
        $both = $this->person([2025 => [], 2026 => []]);
        $last = $this->person([2026 => []]);
        $before = $this->person([2024 => []]);

        $this->assertSame([$both->id, $last->id], $this->ids(['anios' => [2025, 2026]]));
        $this->assertSame([$both->id], $this->ids(['anios' => [2025, 2026], 'anios_todos' => true]));
        $this->assertSame([$before->id], $this->ids(['no_anios' => [2025, 2026]]));
    }

    public function test_spend_adds_the_fair_masters_and_the_plugin_orders(): void
    {
        $big = $this->person([2025 => ['VALOR TOTAL' => '765000'], 2026 => ['VALOR TOTAL' => '=175000+290000']]);
        $this->order($big, ['conference' => 200000, 'birding' => 150000]);
        $courtesy = $this->person([2026 => ['VALOR TOTAL' => '0']]);
        $unknown = $this->person([2026 => ['REGISTRO' => 'Plan Solo Conferencias']]);

        $this->assertSame(
            [2027 => 350000.0, 2026 => 465000.0, 2025 => 765000.0],
            $big->editions()->pluck('spent', 'year')->map(fn ($v) => (float) $v)->all(),
        );
        $this->assertNull($unknown->editions()->first()->spent);

        $this->assertSame([$big->id], $this->ids(['gasto_min' => 1580000]));
        $this->assertSame([], $this->ids(['gasto_min' => 1580001]));
        $this->assertSame([$big->id], $this->ids(['gasto_min' => 460000, 'gasto_max' => 470000, 'gasto_anios' => [2026]]));
        $this->assertSame([$courtesy->id], $this->ids(['gasto_max' => 0]));
        $this->assertSame([$courtesy->id], $this->ids(['pago' => 'cortesia']));
        $this->assertSame([$big->id], $this->ids(['pago' => 'pago']));
    }

    #[DataProvider('amounts')]
    public function test_amounts_written_in_spreadsheets(string $text, ?float $expected): void
    {
        $this->assertSame($expected, ContactInsights::parseAmount($text));
    }

    public static function amounts(): array
    {
        return [
            ['175000', 175000.0], ['$ 175.000', 175000.0], ['1.061.000,00', 1061000.0], ['297,500', 297500.0], ['297500.0', 297500.0],
            ['=230000+140000+30000', 400000.0], ['0', 0.0], ['=', null], ['', null], ['CORTESIA', null], ['=R2+S2', null],
        ];
    }

    public function test_favorite_service_is_the_one_bought_in_most_fairs_then_most_seats(): void
    {
        $outings = $this->person([2026 => ['CONFERENCIAS' => 'SI', 'SALIDAS' => 'SI', 'VIERNES' => 'Sonso', 'SÁBADO' => 'Anchicayá']]);
        $talks = $this->person([2025 => ['CONFERENCIAS' => 'SI'], 2026 => ['CONFERENCIAS' => 'SI', 'SALIDAS' => 'SI', 'VIERNES' => 'Sonso', 'SÁBADO' => 'Anchicayá']]);
        $none = $this->person();

        $this->assertSame('salidas', $outings->fresh()->favorite_product);
        $this->assertSame('conferencias', $talks->fresh()->favorite_product);
        $this->assertNull($none->fresh()->favorite_product);
        $this->assertSame([$outings->id], $this->ids(['favorito' => ['salidas']]));
        $this->assertSame([$outings->id, $talks->id], $this->ids(['productos' => ['salidas']]));
        $this->assertSame([$outings->id, $talks->id, $none->id], $this->ids(['no_productos' => ['talleres']]));
        $this->assertSame([$none->id], $this->ids(['no_productos' => ['salidas']]));
    }

    public function test_what_a_buyer_still_lacks_unpaid_orders_and_groups(): void
    {
        $talks = $this->person();
        $this->order($talks, ['conference' => 100000]);
        $complete = $this->person();
        $group = $this->order($complete, ['conference' => 100000, 'birding' => 150000]);
        $group->participants()->create(['evr_order_participant_id' => 900, 'evr_participant_id' => 900, 'full_name' => 'Acompañante']);
        $unpaid = $this->person();
        $this->order($unpaid, ['birding' => 150000], ['status' => 'pending']);
        $paying = $this->person();
        $this->order($paying, ['birding' => 150000], ['status' => 'pending', 'ordered_at' => now()->subMinutes(10)]);

        $this->assertSame([$talks->id], $this->ids(['compro' => 2027, 'edicion_con' => ['conferencias'], 'edicion_sin' => ['salidas']]));
        $this->assertSame([$complete->id], $this->ids(['compro' => 2027, 'edicion_con' => ['conferencias', 'salidas']]));
        $this->assertSame([$unpaid->id], $this->ids(['sin_pagar' => 2027]));
        $this->assertSame([$complete->id], $this->ids(['grupo' => true]));
    }

    public function test_places_ignore_accents_and_capitals(): void
    {
        $a = $this->person([], ['city' => 'Bogotá']);
        $b = $this->person([], ['city' => 'BOGOTA D.C.']);
        $this->person([], ['city' => 'Cali']);

        $this->assertSame([$a->id, $b->id], $this->ids(['ciudades' => ['Bogotá']]));
        $this->assertContains(['value' => 'Cali', 'count' => 1], Segment::options()['places']['ciudades']);
        $this->assertCount(2, Segment::options()['places']['ciudades']);
    }

    public function test_reaction_to_another_campaign_and_rest_between_emails(): void
    {
        [$opened, $ignored, $never] = [$this->person(), $this->person(), $this->person()];
        $campaign = $this->campaign(['status' => Campaign::SENT, 'started_at' => now()]);
        $campaign->recipients()->create(['contact_id' => $opened->id, 'email' => $opened->email, 'status' => 'sent', 'sent_at' => now()->subDays(5), 'clicked_at' => now()]);
        $campaign->recipients()->create(['contact_id' => $ignored->id, 'email' => $ignored->email, 'status' => 'sent', 'sent_at' => now()->subDays(5)]);

        $by = fn (string $action) => $this->ids(['campana_id' => $campaign->id, 'campana_accion' => $action]);
        $this->assertSame([$opened->id], $by('abrio'));
        $this->assertSame([$ignored->id], $by('no_abrio'));
        $this->assertSame([$never->id], $by('no_recibio'));
        $this->assertSame([$never->id], $this->ids(['descanso_dias' => 7]));
        $this->assertCount(3, $this->ids(['descanso_dias' => 3]));

        $this->actingAs($this->user())->post("/campaigns/{$campaign->id}/follow-up", ['accion' => 'no_abrio'])->assertRedirect();
        $this->assertSame(['campana_id' => $campaign->id, 'campana_accion' => 'no_abrio'], Segment::clean(Campaign::latest('id')->first()->segment));
    }

    public function test_count_says_who_and_how_many_cannot_be_reached(): void
    {
        $this->person([2026 => ['VALOR TOTAL' => '500000', 'SALIDAS' => 'SI']], ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'city' => 'Cali']);
        $this->person([2026 => ['VALOR TOTAL' => '500000']], ['email' => null]);

        $this->actingAs($this->user())
            ->postJson('/campaigns/segment/count', ['segment' => ['gasto_min' => 100000], 'people' => true])
            ->assertOk()
            ->assertJson(['count' => 1, 'unreachable' => 1, 'summary' => ['Han gastado $100.000 o más en total']])
            ->assertJsonPath('people.0.name', 'Ana Ruiz')
            ->assertJsonPath('people.0.favorite', 'Salidas');
    }

    public function test_every_preset_can_be_counted_and_described(): void
    {
        $this->person([2024 => [], 2025 => [], 2026 => ['VALOR TOTAL' => '500000']]);

        foreach (app(AudiencePresets::class)->all() as $preset) {
            $this->assertSame($preset['segment'], array_intersect_key($preset['segment'], Segment::clean($preset['segment'])), $preset['name']);
            $this->assertNotSame(['Todos los contactos activos'], Segment::describe($preset['segment']), $preset['name']);
            Segment::query($preset['segment'])->count();
        }

        $this->actingAs($this->user(Roles::ANALYST))->get('/campaigns/audiences')->assertOk();
    }

    public function test_audiences_are_saved_and_start_a_campaign(): void
    {
        $user = $this->user();
        $this->actingAs($user)->post('/campaigns/audiences', ['name' => 'Fieles de Cali', 'segment' => ['min_visitas' => 3, 'ciudades' => ['Cali']]])->assertSessionHas('success');
        $audience = CampaignAudience::sole();
        $this->assertSame(['min_visitas' => 3, 'ciudades' => ['Cali']], array_replace(['min_visitas' => null, 'ciudades' => null], $audience->segment));

        $this->post('/campaigns', ['audience_name' => $audience->name, 'segment' => $audience->segment])->assertRedirect();
        $this->assertSame('Fieles de Cali', Campaign::sole()->name);
        $this->assertSame(3, Campaign::sole()->segment['min_visitas']);

        $this->delete("/campaigns/audiences/{$audience->id}");
        $this->assertSame(0, CampaignAudience::count());
        $this->actingAs($this->user(Roles::ANALYST))->post('/campaigns/audiences', ['name' => 'x'])->assertForbidden();
    }

    #[DataProvider('moments')]
    public function test_hours_allowed_for_advertising(string $at, bool $open, string $next): void
    {
        $moment = Carbon::parse($at, 'America/Bogota');

        $this->assertSame($open, SendWindow::isOpen($moment));
        $this->assertSame($next, SendWindow::nextOpen($moment)->setTimezone('America/Bogota')->format('Y-m-d H:i'));
    }

    public static function moments(): array
    {
        return [
            'weekday morning' => ['2027-01-19 10:00', true, '2027-01-19 10:00'],
            'before opening' => ['2027-01-19 06:59', false, '2027-01-19 07:00'],
            'at closing' => ['2027-01-19 19:00', false, '2027-01-20 07:00'],
            'saturday' => ['2027-01-23 14:59', true, '2027-01-23 14:59'],
            'saturday afternoon' => ['2027-01-23 15:00', false, '2027-01-25 07:00'],
            'sunday' => ['2027-01-24 10:00', false, '2027-01-25 07:00'],
            'moved holiday, Epiphany' => ['2027-01-11 10:00', false, '2027-01-12 07:00'],
            'holy thursday' => ['2027-03-25 10:00', false, '2027-03-27 08:00'],
            'christmas on a saturday' => ['2027-12-25 10:00', false, '2027-12-27 07:00'],
        ];
    }

    public function test_campaign_waits_for_the_allowed_hours_unless_told_otherwise(): void
    {
        Queue::fake();
        $this->sender();
        $this->person();
        $this->travelTo(Carbon::parse('2027-01-24 10:00', 'America/Bogota'));
        $this->campaign(['status' => Campaign::SENDING, 'started_at' => now()])->recipients()->create(['email' => 'a@example.com', 'status' => 'pending']);
        $anytime = $this->campaign(['status' => Campaign::SENDING, 'started_at' => now(), 'business_hours' => false]);
        $free = $anytime->recipients()->create(['email' => 'b@example.com', 'status' => 'pending']);

        $this->artisan('campaigns:send');
        Queue::assertPushed(SendCampaignEmail::class, 1);
        Queue::assertPushed(fn (SendCampaignEmail $job) => $job->recipientId === $free->id);

        $this->travelTo(Carbon::parse('2027-01-25 07:00', 'America/Bogota'));
        $this->artisan('campaigns:send');
        Queue::assertPushed(SendCampaignEmail::class, 2);
    }

    public function test_estimated_end_skips_the_night_and_the_weekend(): void
    {
        $this->sender(['hourly_limit' => 60, 'daily_limit' => null]);
        $dispatcher = app(CampaignDispatcher::class);
        $friday = Carbon::parse('2027-01-22 18:00', 'America/Bogota');
        $local = fn (Carbon $at) => $at->setTimezone('America/Bogota')->format('Y-m-d H:i');

        // 60 on Friday until 19:00, 420 on Saturday 8:00–15:00, 30 on Monday from 7:00.
        $this->assertSame('2027-01-25 07:30', $local($dispatcher->estimateFinish(510, $friday, true)));
        $this->assertSame('2027-01-23 02:30', $local($dispatcher->estimateFinish(510, $friday, false)));
    }

    public function test_a_campaign_dated_from_the_fair_moves_with_it(): void
    {
        Queue::fake();
        $this->sender();
        $this->person();
        $campaign = $this->campaign();
        $anchor = ['tipo' => 'inicio', 'anio' => 2027, 'dias' => -30, 'hora' => '09:00'];

        $this->actingAs($this->user())->post("/campaigns/{$campaign->id}/launch", ['anchor' => $anchor])->assertSessionMissing('error');
        $campaign->refresh();
        $this->assertSame(Campaign::SCHEDULED, $campaign->status);
        $this->assertSame('2027-08-31 14:00', $campaign->scheduled_at->format('Y-m-d H:i'));

        $this->put('/campaigns/fair', ['start' => '2027-10-07', 'end' => '2027-10-10'])->assertSessionHas('success');
        $this->artisan('campaigns:send');
        $this->assertSame('2027-09-07 14:00', $campaign->fresh()->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame('2027-10-07', app(FairCalendar::class)->next()['start']->toDateString());

        // Moved so close that the day already went by: back to draft, never sent at once.
        $this->put('/campaigns/fair', ['start' => '2027-02-04', 'end' => '2027-02-07'])->assertSessionHas('success');
        $this->artisan('campaigns:send');
        $this->assertSame(Campaign::DRAFT, $campaign->fresh()->status);
        $this->assertSame(0, $campaign->recipients()->count());

        // A date that already went by is refused instead of being sent at once.
        $late = $this->campaign();
        $this->post("/campaigns/{$late->id}/launch", ['anchor' => ['dias' => -300] + $anchor])->assertSessionHas('error');
        $this->assertSame(Campaign::DRAFT, $late->fresh()->status);
    }

    public function test_a_campaign_can_be_dated_from_an_activity(): void
    {
        $this->sender();
        $this->person();
        EventActivity::create(['evr_id' => 77, 'type' => 'birding', 'name' => 'Sonso', 'event_date' => '2027-10-01', 'status' => 'active', 'price' => 0]);
        $campaign = $this->campaign();

        $this->actingAs($this->user())->post("/campaigns/{$campaign->id}/launch", ['anchor' => ['tipo' => 'actividad', 'actividad' => 77, 'dias' => -2, 'hora' => '16:00']]);

        $this->assertSame('2027-09-29 21:00', $campaign->fresh()->scheduled_at->format('Y-m-d H:i'));
        $this->get('/campaigns')->assertOk()->assertInertia(fn ($page) => $page->where('campaigns.data.0.anchor', '2 días antes de «Sonso»'));
    }

    public function test_an_open_campaign_reaches_new_people_once_and_then_ends(): void
    {
        Queue::fake();
        $this->sender();
        $campaign = $this->campaign(['segment' => ['compro' => 2027]]);

        $this->actingAs($this->user())->post("/campaigns/{$campaign->id}/launch", ['continuous_until' => '2027-01-20'])->assertSessionMissing('error');
        $this->artisan('campaigns:send');
        $this->assertSame(Campaign::SENDING, $campaign->fresh()->status);

        $this->order($this->person(), ['conference' => 100000]);
        $this->travel(16)->minutes();
        $this->artisan('campaigns:send');
        $this->travel(16)->minutes();
        $this->artisan('campaigns:send');
        $this->assertSame(1, $campaign->recipients()->count());

        $campaign->recipients()->update(['status' => CampaignRecipient::SENT]);
        $this->travelTo(Carbon::parse('2027-01-21 08:00', 'America/Bogota'));
        $this->order($this->person(), ['conference' => 100000]);
        $this->artisan('campaigns:send');
        $this->assertSame(Campaign::SENT, $campaign->fresh()->status);
        $this->assertSame(1, $campaign->recipients()->count());
    }

    public function test_presale_by_loyalty_schedules_one_campaign_per_level_without_overlap(): void
    {
        $this->sender();
        $people = [$this->person([2024 => [], 2025 => [], 2026 => []]), $this->person([2025 => [], 2026 => []]), $this->person([2026 => []]), $this->person()];
        $campaign = $this->campaign(['segment' => ['pais' => 'colombia']]);

        $this->actingAs($this->user())->post("/campaigns/{$campaign->id}/stagger", ['levels' => [0, 3, 1], 'starts_at' => '2027-02-01T09:00', 'gap_days' => 2])
            ->assertRedirect('/campaigns');

        $waves = Campaign::orderBy('scheduled_at')->get();
        $this->assertSame(['Preventa · 3 o más ferias', 'Preventa · 1 a 2 ferias', 'Preventa · nunca han ido'], $waves->pluck('name')->all());
        $this->assertSame(['2027-02-01', '2027-02-03', '2027-02-05'], $waves->map(fn ($c) => $c->scheduled_at->toDateString())->all());
        $this->assertSame([[$people[0]->id], [$people[1]->id, $people[2]->id], [$people[3]->id]], $waves->map(fn ($c) => $this->ids($c->segment))->all());
        $this->assertSame('colombia', $waves[2]->segment['pais']);
    }

    public function test_sales_after_a_campaign(): void
    {
        [$buyer, $late, $before] = [$this->person(), $this->person(), $this->person()];
        $campaign = $this->campaign(['status' => Campaign::SENT, 'started_at' => now()->subDays(20)]);
        foreach ([$buyer, $late, $before] as $c) {
            $campaign->recipients()->create(['contact_id' => $c->id, 'email' => $c->email, 'status' => 'sent', 'sent_at' => now()->subDays(20)]);
        }
        $this->order($buyer, ['conference' => 100000], ['ordered_at' => now()->subDays(18)]);
        $this->order($late, ['conference' => 100000], ['ordered_at' => now()->subDay()]);
        $this->order($before, ['conference' => 100000], ['ordered_at' => now()->subDays(25)]);

        $this->assertSame(['orders' => 1, 'people' => 1, 'total' => 100000.0, 'days' => 14], app(CampaignSales::class)->after($campaign));
        $this->actingAs($this->user())->get("/campaigns/{$campaign->id}")->assertOk();
    }

    public function test_fair_fields_in_the_email(): void
    {
        $contact = $this->person([2025 => ['SALIDAS' => 'SI'], 2026 => ['SALIDAS' => 'SI']]);
        $renderer = app(CampaignRenderer::class);

        $this->assertSame(
            '2 ferias, la última en 2026; te gustan las salidas. Faltan 254 días: 30 de septiembre al 3 de octubre de 2027',
            $renderer->subject('{{ferias}} ferias, la última en {{ultima_feria}}; te gustan las {{servicio_favorito}}. Faltan {{dias_para_la_feria}} días: {{fecha_feria}}', $contact->fresh()),
        );
        $this->assertSame('Hola, varias', $renderer->subject('Hola, {{ferias|varias}}', $this->person()->fresh()));
    }
}
