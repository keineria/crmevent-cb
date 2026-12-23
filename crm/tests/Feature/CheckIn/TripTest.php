<?php

namespace Tests\Feature\CheckIn;

use App\Jobs\SendTripNotice;
use App\Mail\CheckinQrMail;
use App\Mail\TripNoticeMail;
use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\EventActivity;
use App\Models\GuideSheet;
use App\Models\Registration;
use App\Models\RegistrationActivity;
use App\Models\RegistrationParticipant;
use App\Models\TripNotice;
use App\Models\TripNoticeDelivery;
use App\Models\User;
use App\Services\Passes\PassLinks;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Support\Roles;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Outings: the guide's sheet, emergency contacts and notices to the group. */
class TripTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2027-10-01';

    private int $seq = 0;

    private EventActivity $trip;

    private User $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        // 7 am in Bogotá, the day of the outing.
        Carbon::setTestNow(Carbon::parse(self::DAY.' 12:00:00', 'UTC'));
        $this->trip = EventActivity::create(['evr_id' => 10, 'type' => 'birding', 'name' => 'Laguna de Sonso', 'event_date' => self::DAY, 'start_time' => '05:00', 'capacity_total' => 20, 'status' => 'active']);
        EventActivity::create(['evr_id' => 11, 'type' => 'birding', 'name' => 'Km 18', 'event_date' => self::DAY, 'capacity_total' => 20, 'status' => 'active']);
        $this->desk = tap(User::factory()->create())->assignRole(Roles::TRIP_REGISTRATION);
    }

    private function seat(string $name, array $extra = [], int $trip = 10, string $order = 'processing', ?int $person = null): RegistrationActivity
    {
        $this->seq++;
        $registration = Registration::create(['wc_order_id' => $this->seq, 'number' => (string) $this->seq, 'status' => $order, 'currency' => 'COP', 'total' => 1, 'billing' => []]);
        $participant = RegistrationParticipant::create([
            'registration_id' => $registration->id, 'evr_order_participant_id' => $this->seq, 'evr_participant_id' => $person ?? $this->seq,
            'full_name' => $name, 'document_type' => 'cc', 'document_number' => '99887'.$this->seq,
        ] + $extra);

        return RegistrationActivity::create([
            'registration_participant_id' => $participant->id, 'evr_assignment_id' => $this->seq, 'evr_activity_id' => $trip,
            'name' => 'Laguna de Sonso', 'type' => 'birding', 'event_date' => self::DAY, 'status' => 'confirmed',
        ]);
    }

    private function sheet(?string $guide = 'Pedro'): GuideSheet
    {
        return GuideSheet::issue($this->trip, $guide, $this->desk);
    }

    public function test_the_guide_opens_the_list_without_a_user_and_without_documents(): void
    {
        $ana = $this->seat('Ana Pérez', ['whatsapp' => '+57 300 111 2233', 'allergies' => 'Maní', 'emergency_name' => 'Rosa', 'emergency_phone' => '+57 311 000 0000']);
        $this->seat('Luis Gil', ['allergies' => 'Ninguna']);
        $this->seat('Sin pagar', order: 'pending');
        $this->seat('Otra salida', trip: 11);

        $this->actingAs($this->desk)->post('/checkin/salida/10/hoja-guia', ['guide_name' => 'Pedro'])->assertRedirect();
        $url = GuideSheet::firstOrFail()->url();
        $this->post('/logout');

        $this->get($url)->assertOk()
            ->assertSee('Laguna de Sonso')
            ->assertViewHas('state', fn (array $s) => array_column($s['people'], 'name') === ['Ana Pérez', 'Luis Gil']
                && $s['people'][0]['allergies'] === 'Maní' && $s['people'][1]['allergies'] === null
                && $s['people'][0]['emergency']['phone'] === '+57 311 000 0000')
            ->assertDontSee($ana->participant->document_number);
        $this->assertNotNull(GuideSheet::first()->last_opened_at);
        $this->get('/guia/sw.js')->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=utf-8');
    }

    public function test_the_link_stops_working_when_cancelled_or_two_days_after(): void
    {
        $url = $this->sheet()->url();

        $this->travelTo(Carbon::parse('2027-10-03 23:00:00', 'America/Bogota'));
        $this->get($url)->assertOk();
        $this->travelTo(Carbon::parse('2027-10-04 01:00:00', 'America/Bogota'));
        $this->get($url)->assertStatus(410);
        $this->postJson("{$url}/llegadas", ['changes' => []])->assertStatus(410);

        $this->travelTo(Carbon::parse(self::DAY.' 12:00:00', 'UTC'));
        $this->actingAs($this->desk)->delete('/checkin/salida/10/hoja-guia');
        $this->get($url)->assertStatus(410);
    }

    public function test_arrivals_ticked_offline_reach_the_crm_once_with_their_real_time(): void
    {
        $ana = $this->seat('Ana');
        $luis = $this->seat('Luis');
        $other = $this->seat('Otra', trip: 11);
        $unpaid = $this->seat('Sin pagar', order: 'pending');
        $url = $this->sheet()->url().'/llegadas';

        $this->travelTo(Carbon::parse(self::DAY.' 18:00:00', 'UTC'));
        $body = ['changes' => [
            ['id' => $ana->id, 'arrived' => true, 'at' => '2027-10-01T12:10:00Z'],
            // The phone's clock is a day ahead.
            ['id' => $luis->id, 'arrived' => true, 'at' => '2027-10-02T12:10:00Z'],
            ['id' => $other->id, 'arrived' => true, 'at' => '2027-10-01T12:10:00Z'],
            ['id' => $unpaid->id, 'arrived' => true, 'at' => '2027-10-01T12:10:00Z'],
        ]];
        $this->postJson($url, $body)->assertOk()->assertJsonPath('people.0.arrived', true)->assertJsonCount(2, 'people');
        $this->postJson($url, $body)->assertOk();

        $this->assertSame(2, CheckIn::count());
        $this->assertSame('2027-10-01 12:10:00', $ana->checkIn()->first()->checked_in_at->toDateTimeString());
        $this->assertSame('2027-10-01 18:00:00', $luis->checkIn()->first()->checked_in_at->toDateTimeString());

        $this->actingAs($this->desk)->get('/checkin?modo=salidas&fecha='.self::DAY.'&salida=10')
            ->assertInertia(fn (Assert $page) => $page->where('roster.0.check_in.by', 'Pedro')->where('guide.guide_name', 'Pedro'));

        $this->postJson($url, ['changes' => [['id' => $ana->id, 'arrived' => false, 'at' => '2027-10-01T12:20:00Z']]])->assertOk();
        $this->assertSame(1, CheckIn::count());
    }

    public function test_the_guide_cannot_undo_an_arrival_registered_at_the_desk(): void
    {
        $ana = $this->seat('Ana');
        $this->actingAs($this->desk)->post('/checkin', ['modo' => 'salidas', 'participant' => $ana->registration_participant_id, 'activities' => [$ana->id], 'method' => 'lista']);

        $this->postJson($this->sheet()->url().'/llegadas', ['changes' => [['id' => $ana->id, 'arrived' => false, 'at' => now()->toIso8601String()]]])
            ->assertJsonPath('people.0.locked', true)->assertJsonPath('people.0.arrived', true);
        $this->assertSame(1, CheckIn::count());
    }

    public function test_the_printed_sheet_is_a_pdf_only_for_the_outing_desk(): void
    {
        $this->seat('Ana Ñañez', ['meal_type' => 'vegan']);

        $pdf = $this->actingAs($this->desk)->get('/checkin/salida/10/hoja-guia.pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs(tap(User::factory()->create())->assignRole(Roles::MARKETING))->get('/checkin/salida/10/hoja-guia.pdf')->assertForbidden();
    }

    public function test_a_participant_leaves_an_emergency_contact_from_the_email_link(): void
    {
        $first = $this->seat('Ana', person: 77)->participant;
        $second = $this->seat('Ana', person: 77)->participant;
        $url = PassLinks::emergency($first);

        $this->assertStringContainsString(e($url), (new CheckinQrMail($first))->bodyHtml());

        $this->withHeader('Accept-Language', 'en-US,en;q=0.9')->get($url)->assertOk()->assertSee('Emergency contact');
        $this->withHeader('Accept-Language', 'es-CO')->get($url)->assertOk()->assertSee('Contacto de emergencia');
        $this->get(PassLinks::calendar($first))->assertOk();
        $this->get(str_replace(PassLinks::token($first, PassLinks::EMERGENCY), PassLinks::token($first, PassLinks::CALENDAR), $url))->assertNotFound();

        $this->post($url, ['emergency_name' => 'Rosa', 'emergency_phone' => 'no sé'])->assertSessionHasErrors('emergency_phone');
        $this->post($url, ['emergency_name' => 'Rosa Gil', 'emergency_phone' => '+57 311 222 3344'])->assertSessionHasNoErrors();
        $this->assertSame('+57 311 222 3344', $second->refresh()->emergency_phone);

        // The saved number isn't shown to whoever opens the link later, and the email stops asking.
        $this->flushSession();
        $this->get($url)->assertDontSee('222 3344');
        $this->assertStringNotContainsString('emergencia', (new CheckinQrMail($first->refresh()))->bodyHtml());

        // Buying again keeps it.
        $this->assertSame('Rosa Gil', $this->seat('Ana', person: 77)->participant->emergency_name);

        $this->actingAs($this->desk)->put("/checkin/persona/{$first->id}/emergencia", ['emergency_name' => '', 'emergency_phone' => '']);
        $this->assertNull($second->refresh()->emergency_phone);
    }

    public function test_a_notice_goes_once_to_each_number_and_reports_failures(): void
    {
        $settings = app(WhatsAppSettings::class);
        $settings->save('clave', '573000000000', 'plantilla');
        $this->seat('Ana Pérez', ['whatsapp' => '300 111 2233']);
        $this->seat('Hijo de Ana', ['whatsapp' => '+57 3001112233']);
        $this->seat('Luis Gil', ['whatsapp' => '+1 (202) 555-0123']);
        $this->seat('Sin número', ['whatsapp' => null]);
        $body = ['message' => "Nos vemos a las 4:30\nen la portería", 'channels' => ['whatsapp']];
        $this->actingAs($this->desk);

        // Not before a test message goes out.
        $this->post('/checkin/salida/10/avisos', $body)->assertSessionHasErrors('channels');

        $settings->markVerified(true);
        Http::fake(fn ($request) => $request['to'] === '12025550123'
            ? Http::response(['error' => ['code' => 'WA_101', 'message' => 'Número sin WhatsApp']], 400)
            : Http::response(['request_id' => 'abc-1'], 200));
        $this->post('/checkin/salida/10/avisos', $body)->assertSessionHasNoErrors();

        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['to'] === '573001112233' && $r->hasHeader('Authorization', 'Zoho-enczapikey clave')
            && $r['merge_info'] === ['nombre' => 'Ana', 'salida' => 'Laguna de Sonso', 'mensaje' => 'Nos vemos a las 4:30 en la portería.']);
        $this->assertSame('abc-1', TripNoticeDelivery::where('status', 'sent')->sole()->provider_id);
        $this->assertStringContainsString('Número sin WhatsApp', TripNoticeDelivery::where('status', 'failed')->sole()->error);
        $this->assertTrue(AuditLog::where('action', 'trip.notified')->exists());

        $notice = TripNotice::sole();
        Queue::fake();
        $this->post("/checkin/salida/10/avisos/{$notice->id}/reintentar");
        Queue::assertPushed(SendTripNotice::class, 1);
        $this->post("/checkin/salida/11/avisos/{$notice->id}/reintentar")->assertNotFound();
    }

    public function test_a_notice_by_email_needs_the_transactional_account(): void
    {
        $this->seat('Ana Pérez', ['email' => 'ana@example.com']);
        $body = ['message' => 'Llevar botas <b>altas</b>', 'channels' => ['correo']];
        $this->actingAs($this->desk)->post('/checkin/salida/10/avisos', $body)->assertSessionHasErrors('channels');
        $this->assertSame(0, TripNotice::count());

        $html = (new TripNoticeMail(new TripNotice(['activity_name' => 'Sonso', 'message' => $body['message']]), 'Ana'))->render();
        $this->assertStringContainsString('Llevar botas &lt;b&gt;', $html);
    }

    public function test_whatsapp_is_active_only_after_a_test_and_changing_it_asks_for_another(): void
    {
        $admin = tap(User::factory()->create())->assignRole(Roles::ADMIN);
        $this->actingAs($this->desk)->get('/settings/whatsapp')->assertForbidden();
        $this->actingAs($admin)->put('/settings/whatsapp', ['token' => 'secreta', 'sender' => '57300', 'template' => 'k1'])->assertSessionHasNoErrors();
        $this->get('/settings/whatsapp')->assertInertia(fn (Assert $p) => $p->where('settings.has_token', true)->missing('settings.token')->where('settings.verified_at', null))->assertDontSee('secreta');

        Http::fakeSequence()->push(['error' => ['message' => 'Clave inválida']], 401)->push(['request_id' => '1'], 200);
        $this->post('/settings/whatsapp/test', ['to' => '3001112233'])->assertSessionHas('error');
        $this->assertFalse(app(WhatsAppSettings::class)->active());
        $this->post('/settings/whatsapp/test', ['to' => '3001112233'])->assertSessionHas('success');
        $this->assertTrue(app(WhatsAppSettings::class)->active());

        $this->put('/settings/whatsapp', ['token' => '', 'sender' => '57300', 'template' => 'k1']);
        $this->assertTrue(app(WhatsAppSettings::class)->active());
        $this->put('/settings/whatsapp', ['token' => '', 'sender' => '57300', 'template' => 'k2']);
        $this->assertFalse(app(WhatsAppSettings::class)->active());
    }

    public function test_phone_numbers_are_turned_into_whatsapp_numbers(): void
    {
        $this->assertSame('573001112233', PhoneNumber::digits('300 111-2233'));
        $this->assertSame('573001112233', PhoneNumber::digits('+57 300 111 2233'));
        $this->assertSame('447911123456', PhoneNumber::digits('0044 7911 123456'));
        $this->assertSame('3012345678', PhoneNumber::digits('+301 2345678'));
        $this->assertNull(PhoneNumber::digits('12345'));
        $this->assertNull(PhoneNumber::digits(null));
    }
}
