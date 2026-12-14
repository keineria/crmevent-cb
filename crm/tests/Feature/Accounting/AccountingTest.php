<?php

namespace Tests\Feature\Accounting;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\PluginConnection;
use App\Models\Registration;
use App\Models\User;
use App\Services\Accounting\AccountingBook;
use App\Services\Accounting\PaymentBackfill;
use App\Services\Plugin\RegistrationSync;
use App\Support\Roles;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://colombiabirdfair.com/wp-json/evr-crm/v1';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function user(string $role = Roles::ACCOUNTING): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    /**
     * A purchase as the CRM mirrored it before Contabilidad: billing without address and no payment data.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function registration(array $attributes = [], float $total = 350000): Registration
    {
        $n = ++$this->seq;
        $registration = Registration::create([
            'wc_order_id' => 500 + $n, 'number' => (string) (500 + $n), 'status' => 'processing', 'currency' => 'COP', 'total' => $total,
            'ordered_at' => "2026-09-0{$n} 14:00:00", 'paid_at' => "2026-09-0{$n} 14:05:00", 'edition_year' => 2027,
            'billing' => ['first_name' => 'Ana', 'last_name' => 'Pérez', 'company' => '', 'email' => "ana{$n}@example.com", 'phone' => '3001234567',
                'city' => 'CALI', 'state' => 'VAC', 'state_name' => 'Valle del Cauca', 'country' => 'CO', 'country_name' => 'Colombia'],
            ...$attributes,
        ]);
        $participant = $registration->participants()->create([
            'evr_order_participant_id' => $n * 10, 'evr_participant_id' => $n, 'full_name' => 'Ana Pérez', 'email' => "ana{$n}@example.com",
            'document_type' => 'cc', 'document_number' => '1020304'.$n, 'whatsapp' => '+573001234567',
        ]);
        $participant->activities()->create([
            'evr_assignment_id' => $n * 100 + 1, 'evr_activity_id' => 1, 'name' => 'Conferencias', 'type' => 'conference', 'event_date' => '2027-09-30',
            'status' => 'confirmed', 'price' => 120000, 'discount' => 15000, 'total' => 105000, 'discount_label' => 'Grupo de 3',
        ]);
        $participant->activities()->create([
            'evr_assignment_id' => $n * 100 + 2, 'evr_activity_id' => 2, 'name' => 'Salida Km 18', 'type' => 'birding', 'event_date' => '2027-10-01',
            'status' => 'confirmed', 'price' => 245000, 'discount' => 0, 'total' => 245000,
        ]);

        return $registration;
    }

    /** The same order as bridge 1.3 returns it. */
    private function payload(Registration $r, array $payment = []): array
    {
        return [
            'id' => $r->wc_order_id, 'number' => $r->number, 'status' => $r->status, 'currency' => 'COP', 'total' => (string) $r->total,
            'created_at' => '2026-09-01T09:00:00-05:00', 'paid_at' => '2026-09-01T09:05:00-05:00',
            'billing' => [...$r->billing, 'address_1' => 'Calle 5 # 38-14', 'address_2' => 'Apto 301', 'postcode' => '760042', 'extra' => ['nit' => '900123456-7']],
            'payment' => [
                'method' => 'wompi', 'method_title' => 'Wompi', 'transaction_id' => '12345-1690000000-67890', 'created_via' => 'checkout',
                'customer_note' => '', 'refunded_total' => '0', 'tax_total' => '0', 'completed_at' => null, 'original_method' => '', 'original_title' => '',
                'references' => ['wompi_reference' => 'CBF-501'], ...$payment,
            ],
            'participants' => [],
        ];
    }

    private function connection(): PluginConnection
    {
        $c = PluginConnection::current();
        $c->fill(['base_url' => self::BASE, 'api_key' => str_repeat('k', 48), 'created_after' => '2026-08-01', 'enabled' => true])->save();

        return $c;
    }

    public function test_roles_who_can_open_and_edit(): void
    {
        $this->registration();

        $this->actingAs($this->user(Roles::REGISTRATION))->get('/contabilidad')->assertForbidden();
        $this->actingAs($this->user(Roles::MARKETING))->get('/contabilidad')->assertForbidden();

        $analyst = $this->user(Roles::ANALYST);
        $this->actingAs($analyst)->get('/contabilidad')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
        $this->actingAs($analyst)->post('/contabilidad/'.Registration::first()->id.'/factura')->assertForbidden();

        $this->actingAs($this->user(Roles::ADMIN))->get('/contabilidad')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canEdit', true));

        // Accounting-only staff land on Contabilidad.
        $this->actingAs($this->user())->get('/dashboard')->assertRedirect('/contabilidad');
    }

    public function test_lists_paid_purchases_in_payment_order_with_billing_data_and_lines(): void
    {
        $second = $this->registration(['paid_at' => '2026-09-05 10:00:00']);
        $first = $this->registration(['paid_at' => '2026-09-02 10:00:00']);
        $this->registration(['status' => 'pending', 'paid_at' => null]);
        $this->registration(['status' => 'failed', 'paid_at' => null]);
        // Switched to a cheaper outing: no refund, the difference shows as an adjustment.
        $adjusted = $this->registration(['paid_at' => '2026-09-08 10:00:00'], 400000);

        $this->actingAs($this->user())->get('/contabilidad')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('accounting/index')
            ->has('entries.data', 3)
            ->where('entries.data.0.number', $first->number)
            ->where('entries.data.1.number', $second->number)
            ->where('entries.data.0.party.name', 'Ana Pérez')
            ->where('entries.data.0.party.document_number', '10203042')
            ->where('entries.data.0.party.document_from', 'participant')
            ->where('entries.data.0.party.city', 'Cali')
            ->where('entries.data.0.party.country', 'Colombia')
            ->where('entries.data.0.subtotal', 365000)
            ->where('entries.data.0.discount', 15000)
            ->has('entries.data.0.lines', 2)
            ->where('entries.data.0.payment.gateway', 'Sin traer del plugin')
            ->where('entries.data.2.number', $adjusted->number)
            ->has('entries.data.2.lines', 3)
            ->where('entries.data.2.lines.2.total', 50000)
            ->where('summary.orders', 3)
            ->where('summary.total', 1100000)
            ->where('summary.pending', 3)
            ->where('summary.missing_payment', 3)
            ->where('missingPayment', 5)
        );

        $this->actingAs($this->user())->get('/contabilidad?orden=desc')->assertInertia(fn (Assert $page) => $page->where('entries.data.0.number', $adjusted->number));
    }

    public function test_marking_an_invoice_sent_is_audited_and_can_be_undone(): void
    {
        $r = $this->registration();
        $user = $this->user();

        $this->actingAs($user)->post("/contabilidad/{$r->id}/factura", ['invoice_number' => 'FE-101', 'note' => 'Enviada por correo'])->assertRedirect();

        $r->refresh();
        $this->assertNotNull($r->invoice_sent_at);
        $this->assertSame([$user->id, 'FE-101', 'Enviada por correo'], [$r->invoice_sent_by, $r->invoice_number, $r->invoice_note]);
        $log = AuditLog::where('action', 'invoice.sent')->sole();
        $this->assertSame('FE-101', $log->changes['factura']);
        $this->assertStringContainsString("Pedido #{$r->number}", $log->subject_label);

        $this->actingAs($user)->get('/contabilidad?factura=enviadas')->assertInertia(fn (Assert $page) => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.invoice.number', 'FE-101')
            ->where('entries.data.0.invoice.by', $user->name)
            ->where('summary.invoiced', 1));
        $this->actingAs($user)->get('/contabilidad?factura=pendientes')->assertInertia(fn (Assert $page) => $page->has('entries.data', 0));

        // A date in the past is kept as the day it was sent.
        $this->actingAs($user)->post("/contabilidad/{$r->id}/factura", ['sent_on' => '2026-11-20'])->assertRedirect();
        $this->assertSame('2026-11-20', $r->fresh()->invoice_sent_at->setTimezone('America/Bogota')->toDateString());

        $this->actingAs($user)->delete("/contabilidad/{$r->id}/factura", ['reason' => 'Era de otro pedido'])->assertRedirect();
        $r->refresh();
        $this->assertNull($r->invoice_sent_at);
        $this->assertNull($r->invoice_number);
        $undo = AuditLog::where('action', 'invoice.unsent')->sole();
        $this->assertSame('Era de otro pedido', $undo->changes['motivo']);
        $this->assertSame('2026-11-20', substr($undo->changes['antes']['fecha'], 0, 10));
    }

    public function test_invoice_data_corrections_are_kept_apart_from_the_order(): void
    {
        $r = $this->registration();
        $billing = $r->billing;

        $this->actingAs($this->user())->put("/contabilidad/{$r->id}/datos-factura", [
            'name' => 'Aves de Colombia SAS', 'document_type' => 'nit', 'document_number' => '900123456-7',
            'email' => 'ana1@example.com', // same as the order: not stored
            'city' => 'Cali', // same as shown: not stored
        ])->assertRedirect();

        $r->refresh();
        $this->assertSame(['name' => 'Aves de Colombia SAS', 'document_type' => 'nit', 'document_number' => '900123456-7'], $r->invoice_data);
        $this->assertSame($billing, $r->billing);
        $this->assertSame('invoice.data_updated', AuditLog::latest('id')->value('action'));

        $this->actingAs($this->user())->get('/contabilidad')->assertInertia(fn (Assert $page) => $page
            ->where('entries.data.0.party.name', 'Aves de Colombia SAS')
            ->where('entries.data.0.party.document_label', 'NIT')
            ->where('entries.data.0.party.document_from', 'edited')
            ->where('entries.data.0.party.original.name', 'Ana Pérez'));

        // Back to the order's data.
        $this->actingAs($this->user())->put("/contabilidad/{$r->id}/datos-factura", ['name' => 'Ana Pérez'])->assertRedirect();
        $this->assertNull($r->fresh()->invoice_data);

        $this->actingAs($this->user())->put("/contabilidad/{$r->id}/datos-factura", ['email' => 'no es correo'])->assertSessionHasErrors('email');
    }

    public function test_backfill_fills_only_accounting_fields_of_existing_orders(): void
    {
        $r = $this->registration();
        $participantsBefore = $r->participants()->with('activities')->get()->toArray();
        $contacts = Contact::count();
        $this->connection();
        Http::fake([self::BASE.'/orders/lookup' => fn (Request $req) => Http::response(['data' => [$this->payload($r)], 'missing' => []])]);

        $this->actingAs($this->user())->post('/contabilidad/traer-datos')->assertRedirect()->assertSessionHas('success');

        $r->refresh();
        $this->assertSame(['wompi', 'Wompi', '12345-1690000000-67890'], [$r->payment_method, $r->payment_method_title, $r->transaction_id]);
        $this->assertNotNull($r->payment_synced_at);
        $this->assertSame('CBF-501', $r->payment_details['references']['wompi_reference']);
        $this->assertSame('Calle 5 # 38-14', $r->billing['address_1']);
        $this->assertSame('900123456-7', $r->billing['extra']['nit']);
        // What was there stays as it was.
        $this->assertSame('CALI', $r->billing['city']);
        $this->assertSame('processing', $r->status);
        $this->assertSame($participantsBefore, $r->participants()->with('activities')->get()->toArray());
        $this->assertSame($contacts, Contact::count());
        $this->assertSame(1, AuditLog::where('action', 'accounting.backfilled')->count());

        $this->actingAs($this->user())->get('/contabilidad')->assertInertia(fn (Assert $page) => $page
            ->where('entries.data.0.payment.gateway', 'Wompi')
            ->where('entries.data.0.party.document_number', '900123456-7')
            ->where('entries.data.0.party.document_label', 'NIT')
            ->where('entries.data.0.party.document_from', 'checkout')
            ->where('entries.data.0.party.address', 'Calle 5 # 38-14 Apto 301')
            ->where('summary.gateways.0.label', 'Wompi')
            ->where('summary.gateways.0.total', 350000)
            ->where('missingPayment', 0));

        // Nothing left to complete: the plugin isn't asked again.
        Http::fake(fn () => throw new \RuntimeException('should not be called'));
        $this->assertSame(['checked' => 0, 'updated' => 0, 'outdated' => 0], app(PaymentBackfill::class)->run(PluginConnection::current()));
    }

    public function test_backfill_with_an_old_bridge_changes_nothing_and_says_so(): void
    {
        $r = $this->registration();
        $old = $this->payload($r);
        unset($old['payment']);
        $this->connection();
        Http::fake([
            self::BASE.'/orders/lookup' => Http::response(['data' => [$old], 'missing' => []]),
            self::BASE.'/ping' => Http::response(['ok' => true, 'bridge_version' => '1.2.0']),
        ]);

        $this->actingAs($this->user())->post('/contabilidad/traer-datos')
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'ejecutando el puente 1.2.0') && str_contains($m, 'OPcache'));

        $this->assertNull($r->fresh()->payment_synced_at);
        $this->assertArrayNotHasKey('address_1', $r->fresh()->billing);
    }

    public function test_regular_sync_stores_payment_data_and_keeps_working_with_old_bridges(): void
    {
        $connection = $this->connection();
        $order = function (int $id, bool $withPayment) {
            $r = new Registration(['wc_order_id' => $id, 'number' => (string) $id, 'status' => 'processing', 'total' => 105000,
                'billing' => ['first_name' => 'Luis', 'last_name' => 'Gómez', 'email' => "luis{$id}@example.com", 'city' => 'Bogotá', 'country' => 'CO', 'country_name' => 'Colombia']]);
            $payload = $this->payload($r, ['method' => 'payulatam', 'method_title' => 'PayU Latam', 'transaction_id' => 'PAYU-1']);
            $payload['participants'] = [[
                'order_participant_id' => $id * 10, 'participant_id' => $id, 'full_name' => 'Luis Gómez', 'email' => "luis{$id}@example.com",
                'document_type' => 'cc', 'document_number' => (string) (79000000 + $id), 'whatsapp' => '', 'shirt_size' => '', 'meal_type' => '', 'allergies' => '',
                'entity' => '', 'registered_by' => '', 'created_at' => '2026-09-01 10:00:00',
                'activities' => [['assignment_id' => $id * 100, 'activity_id' => 1, 'name' => 'Conferencias', 'type' => 'conference', 'event_date' => '2027-09-30',
                    'start_time' => null, 'end_time' => null, 'destination' => null, 'status' => 'confirmed', 'price' => '105000', 'discount' => '0', 'total' => '105000',
                    'discount_label' => '', 'created_at' => '', 'updated_at' => '2026-09-01 10:00:00', 'cancelled_at' => null, 'removed_at' => null]],
            ]];
            $payload['cursor'] = ['updated_at' => '2026-09-01 10:00:00', 'order_id' => $id];
            if (! $withPayment) {
                unset($payload['payment'], $payload['billing']['address_1'], $payload['billing']['address_2'], $payload['billing']['postcode'], $payload['billing']['extra']);
            }

            return $payload;
        };

        Http::fake([
            self::BASE.'/activities' => Http::response(['data' => []]),
            self::BASE.'/orders*' => Http::sequence()
                ->push(['data' => [$order(801, true), $order(802, false)], 'deleted' => [], 'next_cursor' => ['updated_at' => '2026-09-01 10:00:00', 'order_id' => 802], 'has_more' => false]),
        ]);

        app(RegistrationSync::class)->run($connection);

        $withPayment = Registration::firstWhere('wc_order_id', 801);
        $this->assertSame(['payulatam', 'PayU Latam', 'PAYU-1'], [$withPayment->payment_method, $withPayment->payment_method_title, $withPayment->transaction_id]);
        $this->assertSame('PayU', AccountingBook::gatewayLabel($withPayment->payment_method, $withPayment->payment_method_title, true));
        $this->assertSame('Calle 5 # 38-14', $withPayment->billing['address_1']);

        $old = Registration::firstWhere('wc_order_id', 802);
        $this->assertNull($old->payment_method);
        $this->assertNull($old->payment_synced_at);
        $this->assertSame(['first_name', 'last_name', 'email', 'city', 'country', 'country_name'], array_keys($old->billing));
    }

    public function test_excel_export_has_one_row_per_purchase_and_per_concept(): void
    {
        $this->registration();
        $this->registration();

        $response = $this->actingAs($this->user())->get('/contabilidad/exportar');
        $response->assertOk();
        $this->assertStringContainsString('contabilidad-', $response->headers->get('content-disposition'));

        $reader = new Reader;
        $reader->open($response->getFile()->getPathname());
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            $sheets[$sheet->getName()] = $rows;
        }
        $reader->close();

        $this->assertCount(3, $sheets['Compras']);
        $this->assertSame('Fecha de pago', $sheets['Compras'][0][0]);
        $this->assertSame('Ana Pérez', $sheets['Compras'][1][4]);
        $this->assertCount(5, $sheets['Conceptos']);
        $this->assertSame(1, AuditLog::where('action', 'accounting.exported')->count());
    }
}
