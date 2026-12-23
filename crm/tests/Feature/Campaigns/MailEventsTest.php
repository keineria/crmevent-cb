<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\MailSetting;
use App\Models\User;
use App\Services\Mail\MailEvents;
use App\Support\Roles;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailEventsTest extends TestCase
{
    use RefreshDatabase;

    private Contact $contact;

    private CampaignRecipient $recipient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contact = Contact::create(['first_name' => 'Ana', 'email' => 'ana@example.com', 'source' => Contact::SOURCE_MANUAL, 'is_attendee' => true, 'marketing_consent' => true]);
        $campaign = Campaign::create(['name' => 'Preventa', 'subject' => 'Hola', 'body' => 'x', 'status' => Campaign::SENT, 'segment' => []]);
        $this->recipient = CampaignRecipient::create(['campaign_id' => $campaign->id, 'contact_id' => $this->contact->id, 'email' => 'ana@example.com',
            'status' => CampaignRecipient::SENT, 'sent_at' => now()]);
    }

    /** As documented in https://www.zoho.com/campaigns/help/emailapi/events/bounce.html */
    private function campaigns(string $type): array
    {
        return ['webhook_name' => 'CRM', 'webhook_id' => '1', 'action' => 'bounce', 'actionType' => $type, 'data' => [[
            'bounce_code' => '554', 'bounce_type' => strtolower($type), 'bounce_reason' => 'bad-domain', 'contact_email' => 'Ana@Example.com', 'message_id' => 'x',
        ]]];
    }

    /** As documented in https://www.zoho.com/cpaas/webhooks-instant-notification.html */
    private function cpaas(string $event): array
    {
        return ['event_name' => [$event], 'event_message' => [[
            'email_info' => ['to' => [['email_address' => ['address' => 'ana@example.com']]], 'client_reference' => 'x'],
            'event_data' => [['object' => $event, 'details' => [['bounced_recipient' => 'ana@example.com', 'reason' => 'bad-mailbox', 'diagnostic_message' => '550 no such user']]]],
        ]], 'webhook_request_id' => 'x'];
    }

    public function test_a_hard_bounce_takes_the_address_out_of_campaigns_until_it_is_corrected(): void
    {
        $this->postJson(MailEvents::url(), $this->campaigns('hardBounce'))->assertOk()->assertJson(['applied' => 1]);

        $this->assertNotNull($this->contact->fresh()->bounced_at);
        $this->assertSame('bad-domain 554', $this->contact->fresh()->bounce_reason);
        $this->assertSame('hard', $this->recipient->fresh()->bounce_type);
        $this->assertSame(0, Contact::mailable()->count());

        $this->contact->fresh()->update(['email' => 'ana.perez@example.com']);
        $this->assertSame(1, Contact::mailable()->count());
    }

    public function test_cpaas_events_arrive_as_json_or_inside_a_form(): void
    {
        $this->postJson(MailEvents::url(), $this->cpaas('softbounce'))->assertJson(['applied' => 1]);
        $this->assertNull($this->contact->fresh()->bounced_at);
        $this->assertSame('soft', $this->recipient->fresh()->bounce_type);

        $this->post(MailEvents::url(), ['payload' => json_encode($this->cpaas('hardbounce'))])->assertJson(['applied' => 1]);
        $this->assertSame('550 no such user', $this->contact->fresh()->bounce_reason);
    }

    public function test_a_spam_complaint_unsubscribes(): void
    {
        $this->postJson(MailEvents::url(), ['action' => 'spam', 'data' => [['contact_email' => 'ana@example.com']]])->assertOk();

        $this->assertNotNull($this->contact->fresh()->unsubscribed_at);
        $this->assertNull($this->contact->fresh()->bounced_at);
    }

    public function test_only_the_secret_address_works_and_unknown_events_do_nothing(): void
    {
        $this->postJson('/api/v1/webhooks/mail/otra', $this->campaigns('hardBounce'))->assertNotFound();
        $this->postJson(MailEvents::url(), ['prueba' => true])->assertOk()->assertJson(['applied' => 0]);
        $this->postJson(MailEvents::url(), ['action' => 'email_delivered', 'data' => [['contact_email' => 'ana@example.com']]])->assertJson(['applied' => 0]);
        $this->postJson(MailEvents::url(), ['event_name' => 'x', 'event_message' => ['y', ['event_data' => 'z']]])->assertOk();

        $this->assertNull($this->contact->fresh()->bounced_at);
    }

    public function test_cpaas_is_refused_for_campaigns_and_its_limit_paces_the_transactional_emails(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = tap(User::factory()->create())->assignRole(Roles::ADMIN);
        $data = ['provider' => 'zoho_cpaas', 'host' => 'smtp.zeptomail.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'emailapikey', 'password' => 'k',
            'from_name' => 'CBF', 'from_address' => 'info@colombiabirdfair.com', 'hourly_limit' => 2000, 'footer_text' => 'Pie'];

        $this->actingAs($admin)->put('/settings/mail/broadcast', $data)->assertSessionHasErrors('provider');
        $this->put('/settings/mail/broadcast', ['provider' => 'smtp'] + $data)->assertSessionHasErrors('host');
        $this->put('/settings/mail/broadcast', ['provider' => 'zoho_campaigns', 'host' => 'smtp-campaigns.zoho.com'] + $data)->assertSessionHasNoErrors();

        $this->assertSame(90, MailSetting::transactionalPerHour('qr_emails_per_hour'));
        $this->put('/settings/mail/transactional', $data)->assertSessionHasNoErrors();
        $this->assertSame(2000, MailSetting::transactionalPerHour('qr_emails_per_hour'));
    }
}
