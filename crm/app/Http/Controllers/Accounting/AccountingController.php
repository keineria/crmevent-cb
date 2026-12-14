<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\PluginConnection;
use App\Models\Registration;
use App\Services\Accounting\AccountingBook;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\PaymentBackfill;
use App\Services\CheckIn\ParticipantRecord;
use App\Services\Plugin\EvrClient;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class AccountingController extends Controller
{
    public function __construct(private AccountingBook $book) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $query = $this->book->query($filters);

        $entries = (clone $query)
            ->with(AccountingBook::with())
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Registration $r) => $this->book->entry($r));

        // Gateways seen in any order, for the filter.
        $gateways = Registration::query()
            ->whereNotNull('payment_method')->where('payment_method', '!=', '')
            ->select('payment_method', 'payment_method_title')->distinct()->get()
            ->unique('payment_method')
            ->mapWithKeys(function (Registration $r) {
                $label = AccountingBook::gatewayLabel($r->payment_method, $r->payment_method_title, true);

                return [$r->payment_method => $r->payment_method_title && $r->payment_method_title !== $label ? "{$label} · {$r->payment_method_title}" : $label];
            });

        return Inertia::render('accounting/index', [
            'entries' => $entries,
            'summary' => $this->book->summary($query),
            'filters' => (object) $filters,
            'editions' => Registration::query()->whereNotNull('edition_year')->distinct()->orderByDesc('edition_year')->pluck('edition_year'),
            'gateways' => $gateways->all() + [AccountingBook::NO_GATEWAY => 'Sin pasarela o sin dato'],
            'statusGroups' => AccountingBook::STATUS_GROUPS,
            'invoiceFilters' => AccountingBook::INVOICE_FILTERS,
            'partyFields' => AccountingBook::PARTY_FIELDS,
            'documentTypes' => ParticipantRecord::DOCUMENT_TYPES + ['nit' => 'NIT'],
            'missingPayment' => Registration::query()->whereNull('payment_synced_at')->count(),
            'canEdit' => $request->user()->hasAnyRole(Roles::ACCOUNTING_EDITORS),
            'pluginConfigured' => PluginConnection::current()->isConfigured(),
            'today' => now(CheckIn::TIMEZONE)->toDateString(),
        ]);
    }

    public function export(Request $request, AccountingExport $export): BinaryFileResponse
    {
        $filters = $this->filters($request);
        $query = $this->book->query($filters)->with(AccountingBook::with());
        $name = 'contabilidad-'.now(CheckIn::TIMEZONE)->format('Y-m-d-His').'.xlsx';
        $path = $export->write($query, $this->book);

        AuditLog::record('accounting.exported', null, ['archivo' => $name, 'filtros' => array_filter($filters)]);

        return response()->download($path, $name)->deleteFileAfterSend();
    }

    /**
     * Marks the invoice of a purchase as sent, with who did it and when.
     */
    public function markSent(Request $request, Registration $registration): RedirectResponse
    {
        $data = $request->validate([
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'sent_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(CheckIn::TIMEZONE)->addDay()->toDateString()],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['invoice_number' => 'número de factura', 'sent_on' => 'fecha de envío', 'note' => 'nota']);

        $today = now(CheckIn::TIMEZONE)->toDateString();
        $sentAt = empty($data['sent_on']) || $data['sent_on'] === $today
            ? now()
            : Carbon::parse($data['sent_on'].' 12:00', CheckIn::TIMEZONE)->utc();

        $before = $this->invoiceState($registration);
        $registration->forceFill([
            'invoice_sent_at' => $sentAt,
            'invoice_sent_by' => $request->user()->id,
            'invoice_number' => filled($data['invoice_number'] ?? null) ? trim($data['invoice_number']) : null,
            'invoice_note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
        ])->save();

        AuditLog::record('invoice.sent', $registration, array_filter([
            'factura' => $registration->invoice_number,
            'fecha' => $sentAt->setTimezone(CheckIn::TIMEZONE)->toDateString(),
            'nota' => $registration->invoice_note,
            'total' => (float) $registration->total,
            'antes' => $before['sent'] ? $before : null,
        ], fn ($v) => $v !== null && $v !== ''));

        return back()->with('success', "Pedido #{$registration->number}: factura marcada como enviada.");
    }

    /**
     * Takes the "sent" mark away (it was marked by mistake). The audit log keeps what it said.
     */
    public function unmarkSent(Request $request, Registration $registration): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        if (! $registration->invoice_sent_at) {
            return back();
        }

        $before = $this->invoiceState($registration);
        $registration->forceFill(['invoice_sent_at' => null, 'invoice_sent_by' => null, 'invoice_number' => null, 'invoice_note' => null])->save();

        AuditLog::record('invoice.unsent', $registration, array_filter(['antes' => $before, 'motivo' => $data['reason'] ?? null]));

        return back()->with('success', "Pedido #{$registration->number}: la factura vuelve a quedar pendiente.");
    }

    /**
     * Corrects who the invoice goes to (for example a company and its NIT). Kept apart from the order: the plugin's
     * data never changes and an empty field goes back to what the order says.
     */
    public function updateParty(Request $request, Registration $registration): RedirectResponse
    {
        $rules = collect(AccountingBook::PARTY_FIELDS)->mapWithKeys(fn ($label, $field) => [$field => ['nullable', 'string', 'max:'.($field === 'address' ? 250 : 150)]])->all();
        $rules['email'][] = 'email';
        $data = $request->validate($rules, [], AccountingBook::PARTY_FIELDS);

        $original = $this->book->party($registration->load(AccountingBook::with()))['original'];
        // Only what differs from the order is kept.
        $edited = collect($data)
            ->map(fn ($v) => is_string($v) ? trim($v) : $v)
            ->filter(fn ($v, $field) => filled($v) && $v !== ($original[$field] ?? ''))
            ->all();

        $before = $registration->invoice_data ?? [];
        $registration->forceFill(['invoice_data' => $edited ?: null])->save();

        AuditLog::record('invoice.data_updated', $registration, ['antes' => $before ?: null, 'ahora' => $edited ?: 'datos del pedido']);

        return back()->with('success', "Pedido #{$registration->number}: datos de la factura guardados.");
    }

    /**
     * Brings from the plugin the payment and billing data of the orders that don't have it yet.
     */
    public function backfill(Request $request, PaymentBackfill $backfill): RedirectResponse
    {
        $connection = PluginConnection::current();
        if (! $connection->isConfigured()) {
            return back()->with('error', 'Primero conecta el plugin en Configuración › Plugin de inscripciones.');
        }

        @set_time_limit(300);
        try {
            $result = $backfill->run($connection, $request->boolean('all'));
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo consultar el plugin: '.Str::limit($e->getMessage(), 200));
        }

        AuditLog::record('accounting.backfilled', $connection, $result);

        if ($result['updated'] === 0 && $result['outdated'] > 0) {
            return back()->with('error', $this->outdatedMessage($connection));
        }

        return back()->with('success', $result['updated'] > 0
            ? "Listo: {$result['updated']} compras quedaron con sus datos de pago y facturación."
            : 'No había compras pendientes por completar.');
    }

    /**
     * Says which bridge version WordPress is really running. When the Plugins page already shows 1.3 but the site
     * still answers like 1.2, the hosting is serving the old code from its PHP cache (OPcache).
     */
    private function outdatedMessage(PluginConnection $connection): string
    {
        try {
            $version = (string) (EvrClient::for($connection)->ping()['bridge_version'] ?? '');
        } catch (Throwable) {
            $version = '';
        }

        $running = $version !== '' ? "WordPress está ejecutando el puente {$version}" : 'WordPress está ejecutando una versión anterior del puente';

        return version_compare($version ?: '0', '1.3.0', '>=')
            ? "WordPress dice que tiene el puente {$version}, pero sigue respondiendo sin los datos de pago. El hosting está usando el código anterior guardado en su caché de PHP (OPcache): púrgala o reinicia PHP desde el panel del hosting y vuelve a intentarlo."
            : "{$running}. Si en Plugins ya aparece la 1.3.0, el hosting sigue usando el código anterior guardado en su caché de PHP (OPcache): púrgala (por ejemplo LiteSpeed Cache › Caja de herramientas › Purgar › Purgar caché de opcode) o reinicia PHP desde el panel del hosting, y vuelve a intentarlo. Si no, sube el EVR CRM Bridge 1.3.";
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'estado' => ['nullable', 'in:'.implode(',', array_keys(AccountingBook::STATUS_GROUPS))],
            'factura' => ['nullable', 'in:'.implode(',', array_keys(AccountingBook::INVOICE_FILTERS))],
            'pasarela' => ['nullable', 'string', 'max:80'],
            'edicion' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'orden' => ['nullable', 'in:asc,desc'],
        ]);
        $filters['estado'] ??= 'pagadas';
        $filters['factura'] ??= 'todas';
        $filters['orden'] ??= 'asc';

        return $filters;
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceState(Registration $registration): array
    {
        return [
            'sent' => $registration->invoice_sent_at !== null,
            'fecha' => $registration->invoice_sent_at?->setTimezone(CheckIn::TIMEZONE)->toDateTimeString(),
            'por' => $registration->invoiceSender?->name,
            'factura' => $registration->invoice_number,
            'nota' => $registration->invoice_note,
        ];
    }
}
