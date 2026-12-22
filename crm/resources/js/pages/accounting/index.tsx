import InvoiceDialog from '@/components/accounting/invoice-dialog';
import PartyDialog from '@/components/accounting/party-dialog';
import { type Entry } from '@/components/accounting/types';
import Flash from '@/components/campaigns/flash';
import { selectClass } from '@/components/finance/period-filter';
import Heading from '@/components/heading';
import Stat from '@/components/stat';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { dateTime, day, money, number } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronLeft, ChevronRight, CircleCheck, Download, Info, Pencil, RefreshCw, Search, Undo2 } from 'lucide-react';
import { type FormEventHandler, Fragment, useState } from 'react';

interface Filters {
    q?: string;
    estado: string;
    factura: string;
    pasarela?: string;
    edicion?: number;
    desde?: string;
    hasta?: string;
    orden: 'asc' | 'desc';
}

interface Gateway {
    key: string;
    filter: string;
    label: string;
    detail: string | null;
    orders: number;
    total: number;
}

interface PageProps {
    entries: {
        data: Entry[];
        total: number;
        from: number | null;
        to: number | null;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    summary: {
        orders: number;
        total: number;
        refunded: number;
        net: number;
        invoiced: number;
        invoiced_total: number;
        pending: number;
        pending_total: number;
        missing_payment: number;
        gateways: Gateway[];
    };
    filters: Filters;
    editions: number[];
    gateways: Record<string, string>;
    statusGroups: Record<string, string>;
    invoiceFilters: Record<string, string>;
    partyFields: Record<string, string>;
    documentTypes: Record<string, string>;
    missingPayment: number;
    canEdit: boolean;
    pluginConfigured: boolean;
    today: string;
    [key: string]: unknown;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Contabilidad', href: '/contabilidad' }];
const shortDate = new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeZone: 'America/Bogota' });
const timeOnly = new Intl.DateTimeFormat('es-CO', { timeStyle: 'short', timeZone: 'America/Bogota' });
const PAID = ['processing', 'completed'];

function amount(value: number, currency: string) {
    if (currency === 'COP') return money.format(value);
    return new Intl.NumberFormat('es-CO', { style: 'currency', currency, maximumFractionDigits: 2 }).format(value);
}

const DOC_FROM: Record<string, string> = {
    checkout: 'del checkout',
    participant: 'del participante',
    edited: 'corregido',
};

function query(filters: Filters, next: Partial<Filters> = {}) {
    const merged = { ...filters, ...next };
    return Object.fromEntries(Object.entries(merged).filter(([, v]) => v !== undefined && v !== null && v !== '')) as Record<string, string>;
}

export default function AccountingIndex() {
    const {
        entries,
        summary,
        filters,
        editions,
        gateways,
        statusGroups,
        invoiceFilters,
        partyFields,
        documentTypes,
        missingPayment,
        canEdit,
        pluginConfigured,
        today,
    } = usePage<PageProps>().props;
    const [q, setQ] = useState(filters.q ?? '');
    const [range, setRange] = useState({ desde: filters.desde ?? '', hasta: filters.hasta ?? '' });
    const [open, setOpen] = useState<Record<number, boolean>>({});
    const [invoiceFor, setInvoiceFor] = useState<Entry | null>(null);
    const [partyFor, setPartyFor] = useState<Entry | null>(null);
    const [bringing, setBringing] = useState(false);

    const apply = (next: Partial<Filters>) => {
        router.get('/contabilidad', query(filters, next), { preserveState: true, preserveScroll: true, replace: true });
    };

    const submitSearch: FormEventHandler = (e) => {
        e.preventDefault();
        apply({ q });
    };

    const bring = () => {
        router.post('/contabilidad/traer-datos', {}, { preserveScroll: true, onStart: () => setBringing(true), onFinish: () => setBringing(false) });
    };

    const exportUrl = `/contabilidad/exportar?${new URLSearchParams(query(filters)).toString()}`;
    const position = (i: number) => (filters.orden === 'desc' ? entries.total - (entries.from ?? 1) + 1 - i : (entries.from ?? 1) + i);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Contabilidad" />

            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Contabilidad"
                        description="Cada compra en el orden en que se pagó, con los datos para facturar y por dónde entró el dinero."
                    />
                    <div className="flex flex-wrap gap-2">
                        {canEdit && pluginConfigured && (
                            <Button variant="outline" onClick={bring} disabled={bringing}>
                                <RefreshCw className={cn(bringing && 'animate-spin')} aria-hidden />
                                Traer datos de pago
                            </Button>
                        )}
                        <Button asChild>
                            <a href={exportUrl}>
                                <Download aria-hidden />
                                Descargar Excel
                            </a>
                        </Button>
                    </div>
                </div>

                <Flash />

                {missingPayment > 0 && (
                    <Alert>
                        <Info className="h-4 w-4" aria-hidden />
                        <AlertDescription>
                            {number.format(missingPayment)} {missingPayment === 1 ? 'compra aún no tiene' : 'compras aún no tienen'} la pasarela, la
                            referencia del pago ni la dirección. Instala en WordPress el EVR CRM Bridge 1.3 (Plugins › Añadir nuevo › Subir plugin) y
                            {canEdit ? ' pulsa «Traer datos de pago»' : ' pide a Contabilidad o a un administrador que pulse «Traer datos de pago»'};
                            también se completan solas en la revisión de cada hora. Nada de lo que ya está cambia.
                        </AlertDescription>
                    </Alert>
                )}

                <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Stat label="Compras" value={summary.orders} />
                    <Stat
                        label={summary.refunded > 0 ? `Recibido (menos ${money.format(summary.refunded)} reembolsado)` : 'Recibido'}
                        value={summary.net}
                        display={money.format(summary.net)}
                    />
                    <Stat label={`Facturas enviadas · ${money.format(summary.invoiced_total)}`} value={summary.invoiced} />
                    <Stat label={`Facturas pendientes · ${money.format(summary.pending_total)}`} value={summary.pending} />
                </dl>

                {summary.gateways.length > 0 && (
                    <section className="rounded-xl border p-4" aria-labelledby="gateways-title">
                        <h2 id="gateways-title" className="mb-3 text-sm font-semibold">
                            Dónde entró el dinero
                        </h2>
                        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                            {summary.gateways.map((g) => {
                                const active = filters.pasarela === g.filter;
                                return (
                                    <li key={g.key}>
                                        <button
                                            type="button"
                                            aria-pressed={active}
                                            onClick={() => apply({ pasarela: active ? undefined : g.filter })}
                                            className={cn(
                                                'hover:bg-muted/50 w-full rounded-lg border p-3 text-left text-sm',
                                                active && 'border-primary bg-muted/50',
                                            )}
                                        >
                                            <div className="font-medium">{g.label}</div>
                                            {g.detail && g.detail !== g.label && (
                                                <div className="text-muted-foreground truncate text-xs">{g.detail}</div>
                                            )}
                                            <div className="mt-1 flex justify-between gap-2 tabular-nums">
                                                <span className="text-muted-foreground">
                                                    {number.format(g.orders)} {g.orders === 1 ? 'compra' : 'compras'}
                                                </span>
                                                <span className="font-semibold">{money.format(g.total)}</span>
                                            </div>
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                )}

                <div className="grid gap-3 rounded-xl border p-3 md:grid-cols-2 xl:grid-cols-4">
                    <form onSubmit={submitSearch} role="search" className="relative md:col-span-2">
                        <Label htmlFor="q" className="sr-only">
                            Buscar
                        </Label>
                        <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" aria-hidden />
                        <Input
                            id="q"
                            type="search"
                            className="pl-9"
                            placeholder="Pedido, nombre, documento, correo, transacción o n.º de factura"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                    </form>
                    <label>
                        <span className="sr-only">Factura</span>
                        <select className={selectClass} value={filters.factura} onChange={(e) => apply({ factura: e.target.value })}>
                            {Object.entries(invoiceFilters).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span className="sr-only">Estado del pedido</span>
                        <select className={selectClass} value={filters.estado} onChange={(e) => apply({ estado: e.target.value })}>
                            {Object.entries(statusGroups).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span className="sr-only">Pasarela</span>
                        <select
                            className={selectClass}
                            value={filters.pasarela ?? ''}
                            onChange={(e) => apply({ pasarela: e.target.value || undefined })}
                        >
                            <option value="">Todas las pasarelas</option>
                            {Object.entries(gateways).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span className="sr-only">Edición</span>
                        <select
                            className={selectClass}
                            value={filters.edicion ? String(filters.edicion) : ''}
                            onChange={(e) => apply({ edicion: e.target.value ? Number(e.target.value) : undefined })}
                        >
                            <option value="">Todas las ediciones</option>
                            {editions.map((y) => (
                                <option key={y} value={y}>
                                    Feria {y}
                                </option>
                            ))}
                        </select>
                    </label>
                    <form
                        className="flex items-center gap-2 md:col-span-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            apply({ desde: range.desde || undefined, hasta: range.hasta || undefined });
                        }}
                    >
                        <Label htmlFor="desde" className="text-muted-foreground shrink-0 text-xs">
                            Pagadas del
                        </Label>
                        <Input
                            id="desde"
                            type="date"
                            max={today}
                            value={range.desde}
                            onChange={(e) => setRange({ ...range, desde: e.target.value })}
                        />
                        <Label htmlFor="hasta" className="text-muted-foreground shrink-0 text-xs">
                            al
                        </Label>
                        <Input id="hasta" type="date" value={range.hasta} onChange={(e) => setRange({ ...range, hasta: e.target.value })} />
                        <Button type="submit" variant="outline" size="sm">
                            Aplicar
                        </Button>
                    </form>
                    <label className="md:col-span-2 xl:col-span-2">
                        <span className="sr-only">Orden</span>
                        <select className={selectClass} value={filters.orden} onChange={(e) => apply({ orden: e.target.value as Filters['orden'] })}>
                            <option value="asc">Más antiguas primero (orden para facturar)</option>
                            <option value="desc">Más recientes primero</option>
                        </select>
                    </label>
                </div>

                {entries.data.length === 0 ? (
                    <div className="text-muted-foreground rounded-xl border border-dashed p-10 text-center text-sm">
                        No hay compras con estos filtros.
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full min-w-[1080px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-left text-xs">
                                <tr>
                                    {['#', 'Pagada', 'Pedido', 'Facturar a', 'Contacto y dirección', 'Valor', 'Pasarela y referencia', 'Factura'].map(
                                        (h) => (
                                            <th
                                                key={h}
                                                scope="col"
                                                className={cn('px-3 py-3 font-medium whitespace-nowrap', h === 'Valor' && 'text-right')}
                                            >
                                                {h}
                                            </th>
                                        ),
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {entries.data.map((e, i) => {
                                    const expanded = open[e.id] ?? false;
                                    const p = e.party;
                                    return (
                                        <Fragment key={e.id}>
                                            <tr className="align-top">
                                                <td className="text-muted-foreground px-3 py-3 tabular-nums">{number.format(position(i))}</td>
                                                <td className="px-3 py-3 whitespace-nowrap tabular-nums">
                                                    {e.paid_at ? (
                                                        <>
                                                            <div>{shortDate.format(new Date(e.paid_at))}</div>
                                                            <div className="text-muted-foreground text-xs">
                                                                {timeOnly.format(new Date(e.paid_at))}
                                                            </div>
                                                        </>
                                                    ) : (
                                                        '—'
                                                    )}
                                                </td>
                                                <td className="px-3 py-3 whitespace-nowrap">
                                                    <button
                                                        type="button"
                                                        className="inline-flex items-center gap-1 font-medium tabular-nums underline-offset-4 hover:underline"
                                                        aria-expanded={expanded}
                                                        aria-controls={`detail-${e.id}`}
                                                        onClick={() => setOpen({ ...open, [e.id]: !expanded })}
                                                    >
                                                        #{e.number}
                                                        <ChevronDown
                                                            className={cn('size-4 transition-transform', expanded && 'rotate-180')}
                                                            aria-hidden
                                                        />
                                                    </button>
                                                    <div className={cn('text-xs', PAID.includes(e.status) ? 'text-success' : 'text-warning')}>
                                                        {e.status_label}
                                                    </div>
                                                    {e.edition_year && <div className="text-muted-foreground text-xs">Feria {e.edition_year}</div>}
                                                </td>
                                                <td className="max-w-56 px-3 py-3">
                                                    <div className="font-medium">
                                                        {e.buyer_contact_id ? (
                                                            <Link
                                                                href={`/contacts/${e.buyer_contact_id}`}
                                                                className="underline-offset-4 hover:underline"
                                                            >
                                                                {p.name || '—'}
                                                            </Link>
                                                        ) : (
                                                            p.name || '—'
                                                        )}
                                                    </div>
                                                    {p.company && <div>{p.company}</div>}
                                                    {p.document_number ? (
                                                        <div className="text-muted-foreground text-xs">
                                                            {p.document_label || 'Doc.'} {p.document_number}
                                                            {p.document_from && p.document_from !== 'checkout' && <> · {DOC_FROM[p.document_from]}</>}
                                                        </div>
                                                    ) : (
                                                        <div className="text-warning text-xs">Sin documento</div>
                                                    )}
                                                    {p.edited.length > 0 && (
                                                        <Badge variant="secondary" className="mt-1">
                                                            Datos corregidos
                                                        </Badge>
                                                    )}
                                                </td>
                                                <td className="max-w-64 px-3 py-3">
                                                    <div className="break-words">{p.email || '—'}</div>
                                                    {p.phone && <div className="text-muted-foreground tabular-nums">{p.phone}</div>}
                                                    {p.address && <div className="mt-1">{p.address}</div>}
                                                    <div className="text-muted-foreground">
                                                        {[p.city, p.state, p.country].filter(Boolean).join(', ') || '—'}
                                                    </div>
                                                </td>
                                                <td className="px-3 py-3 text-right whitespace-nowrap tabular-nums">
                                                    <div className="font-semibold">{amount(e.total, e.currency)}</div>
                                                    {e.discount > 0 && (
                                                        <div className="text-muted-foreground text-xs">Desc. {amount(e.discount, e.currency)}</div>
                                                    )}
                                                    {e.refunded > 0 && (
                                                        <div className="text-destructive text-xs">Reemb. {amount(e.refunded, e.currency)}</div>
                                                    )}
                                                    {e.currency !== 'COP' && <div className="text-muted-foreground text-xs">{e.currency}</div>}
                                                </td>
                                                <td className="max-w-56 px-3 py-3">
                                                    <div className={cn('font-medium', !e.payment.synced && 'text-muted-foreground font-normal')}>
                                                        {e.payment.gateway}
                                                    </div>
                                                    {e.payment.title && e.payment.title !== e.payment.gateway && (
                                                        <div className="text-muted-foreground text-xs">{e.payment.title}</div>
                                                    )}
                                                    {e.payment.transaction_id && (
                                                        <div className="text-xs break-all tabular-nums">
                                                            <span className="text-muted-foreground">Ref.</span> {e.payment.transaction_id}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-3 py-3">
                                                    {e.invoice.sent ? (
                                                        <div className="grid gap-1">
                                                            <span className="text-success inline-flex items-center gap-1 font-medium">
                                                                <CircleCheck className="size-4" aria-hidden />
                                                                Enviada
                                                            </span>
                                                            {e.invoice.number && <span className="text-xs tabular-nums">{e.invoice.number}</span>}
                                                            <span className="text-muted-foreground text-xs">
                                                                {e.invoice.sent_at ? shortDate.format(new Date(e.invoice.sent_at)) : ''}
                                                                {e.invoice.by ? ` · ${e.invoice.by}` : ''}
                                                            </span>
                                                            {canEdit && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setInvoiceFor(e)}
                                                                    className="text-muted-foreground inline-flex items-center gap-1 text-xs underline-offset-4 hover:underline"
                                                                >
                                                                    <Undo2 className="size-3" aria-hidden />
                                                                    Quitar marca
                                                                </button>
                                                            )}
                                                        </div>
                                                    ) : canEdit ? (
                                                        <Button size="sm" onClick={() => setInvoiceFor(e)}>
                                                            Marcar enviada
                                                        </Button>
                                                    ) : (
                                                        <span className="text-warning">Pendiente</span>
                                                    )}
                                                </td>
                                            </tr>
                                            {expanded && (
                                                <tr id={`detail-${e.id}`} className="bg-muted/20">
                                                    <td />
                                                    <td colSpan={7} className="px-3 pt-1 pb-4">
                                                        <div className="grid gap-4 lg:grid-cols-[2fr_1fr]">
                                                            <div>
                                                                <h3 className="mb-2 text-xs font-semibold">Conceptos</h3>
                                                                <table className="w-full text-xs">
                                                                    <thead className="text-muted-foreground text-left">
                                                                        <tr>
                                                                            <th className="py-1 pr-2 font-medium">Participante</th>
                                                                            <th className="py-1 pr-2 font-medium">Concepto</th>
                                                                            <th className="py-1 pr-2 text-right font-medium">Precio</th>
                                                                            <th className="py-1 pr-2 text-right font-medium">Descuento</th>
                                                                            <th className="py-1 text-right font-medium">Total</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody>
                                                                        {e.lines.map((l, li) => (
                                                                            <tr key={li} className="border-t">
                                                                                <td className="py-1 pr-2">
                                                                                    {l.participant || '—'}
                                                                                    {l.document && (
                                                                                        <div className="text-muted-foreground">{l.document}</div>
                                                                                    )}
                                                                                </td>
                                                                                <td className="py-1 pr-2">
                                                                                    {l.concept}
                                                                                    <div className="text-muted-foreground">
                                                                                        {[l.type, l.date ? day(l.date) : null, l.discount_label]
                                                                                            .filter(Boolean)
                                                                                            .join(' · ')}
                                                                                    </div>
                                                                                </td>
                                                                                <td className="py-1 pr-2 text-right tabular-nums">
                                                                                    {amount(l.price, e.currency)}
                                                                                </td>
                                                                                <td className="py-1 pr-2 text-right tabular-nums">
                                                                                    {l.discount ? amount(l.discount, e.currency) : '—'}
                                                                                </td>
                                                                                <td className="py-1 text-right font-medium tabular-nums">
                                                                                    {amount(l.total, e.currency)}
                                                                                </td>
                                                                            </tr>
                                                                        ))}
                                                                        <tr className="border-t font-semibold">
                                                                            <td colSpan={4} className="py-1 pr-2 text-right">
                                                                                Total del pedido
                                                                            </td>
                                                                            <td className="py-1 text-right tabular-nums">
                                                                                {amount(e.total, e.currency)}
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                            <div className="grid content-start gap-3 text-xs">
                                                                <div>
                                                                    <h3 className="mb-1 font-semibold">Pago</h3>
                                                                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                                                                        <dt className="text-muted-foreground">Pasarela</dt>
                                                                        <dd>
                                                                            {e.payment.gateway}
                                                                            {e.payment.method ? ` (${e.payment.method})` : ''}
                                                                        </dd>
                                                                        {e.payment.original && (
                                                                            <>
                                                                                <dt className="text-muted-foreground">Método original</dt>
                                                                                <dd>{e.payment.original}</dd>
                                                                            </>
                                                                        )}
                                                                        <dt className="text-muted-foreground">Transacción</dt>
                                                                        <dd className="break-all">{e.payment.transaction_id ?? '—'}</dd>
                                                                        {Object.entries(e.payment.references).map(([k, v]) => (
                                                                            <Fragment key={k}>
                                                                                <dt className="text-muted-foreground">{k}</dt>
                                                                                <dd className="break-all">{v}</dd>
                                                                            </Fragment>
                                                                        ))}
                                                                        <dt className="text-muted-foreground">Pedido WooCommerce</dt>
                                                                        <dd className="tabular-nums">{e.wc_order_id}</dd>
                                                                        {e.ordered_at && (
                                                                            <>
                                                                                <dt className="text-muted-foreground">Creado</dt>
                                                                                <dd>{dateTime.format(new Date(e.ordered_at))}</dd>
                                                                            </>
                                                                        )}
                                                                        {e.payment.tax_total ? (
                                                                            <>
                                                                                <dt className="text-muted-foreground">Impuestos</dt>
                                                                                <dd>{amount(e.payment.tax_total, e.currency)}</dd>
                                                                            </>
                                                                        ) : null}
                                                                    </dl>
                                                                    {e.payment.note && <p className="mt-1">Nota del cliente: {e.payment.note}</p>}
                                                                </div>
                                                                {Object.keys(p.extra).length > 0 && (
                                                                    <div>
                                                                        <h3 className="mb-1 font-semibold">Campos extra del checkout</h3>
                                                                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                                                                            {Object.entries(p.extra).map(([k, v]) => (
                                                                                <Fragment key={k}>
                                                                                    <dt className="text-muted-foreground">{k}</dt>
                                                                                    <dd className="break-all">{v}</dd>
                                                                                </Fragment>
                                                                            ))}
                                                                        </dl>
                                                                    </div>
                                                                )}
                                                                {p.postcode && <div>Código postal: {p.postcode}</div>}
                                                                {e.invoice.note && <div>Nota de la factura: {e.invoice.note}</div>}
                                                                {canEdit && (
                                                                    <Button
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className="justify-self-start"
                                                                        onClick={() => setPartyFor(e)}
                                                                    >
                                                                        <Pencil aria-hidden />
                                                                        Corregir datos de la factura
                                                                    </Button>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            )}
                                        </Fragment>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}

                {entries.last_page > 1 && (
                    <nav className="flex items-center justify-between gap-4 text-sm" aria-label="Paginación">
                        <span className="text-muted-foreground">
                            {number.format(entries.from ?? 0)}–{number.format(entries.to ?? 0)} de {number.format(entries.total)}
                        </span>
                        <div className="flex gap-2">
                            {[
                                [entries.prev_page_url, 'Anterior', ChevronLeft] as const,
                                [entries.next_page_url, 'Siguiente', ChevronRight] as const,
                            ].map(([href, label, Icon]) =>
                                href ? (
                                    <Button key={label} variant="outline" size="icon" asChild>
                                        <Link href={href} preserveScroll aria-label={label}>
                                            <Icon aria-hidden />
                                        </Link>
                                    </Button>
                                ) : (
                                    <Button key={label} variant="outline" size="icon" disabled aria-label={label}>
                                        <Icon aria-hidden />
                                    </Button>
                                ),
                            )}
                        </div>
                    </nav>
                )}
            </div>

            <InvoiceDialog entry={invoiceFor} today={today} onClose={() => setInvoiceFor(null)} />
            <PartyDialog entry={partyFor} fields={partyFields} documentTypes={documentTypes} onClose={() => setPartyFor(null)} />
        </AppLayout>
    );
}
