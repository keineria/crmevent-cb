import { crmJson } from '@/components/checkin/types';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { day, money, number } from '@/lib/format';
import { ChevronDown, LoaderCircle, Users, X } from 'lucide-react';
import { type ReactNode, useEffect, useId, useMemo, useState } from 'react';
import { type Segment, type SegmentCount } from './types';

type PlaceKey = 'paises' | 'departamentos' | 'ciudades' | 'generos' | 'perfiles' | 'idiomas';

export interface SegmentOptions {
    years: number[];
    /** Fairs already held with attendees in the CRM, newest first. */
    heldYears: number[];
    /** The edition on sale. */
    sellingYear: number;
    activities: { id: number; name: string; type: string; date: string | null }[];
    products: Record<string, string>;
    payments: Record<string, string>;
    places: Record<PlaceKey, { value: string; count: number }[]>;
    spend: { years: { year: number; people: number; known: number; paid: number }[]; top20: number | null; top50: number | null };
    campaigns: { id: number; name: string; date: string }[];
    campaignActions: Record<string, string>;
}

export interface AudienceOption {
    group: string;
    name: string;
    segment: Segment;
}

const TYPES: [string, string][] = [
    ['asistentes', 'Asistentes'],
    ['interesados', 'Interesados'],
    ['suscriptores', 'Boletín web'],
];

const ACTIVITY_TYPES: Record<string, string> = { conference: 'Conferencia', birding: 'Salida', workshop: 'Taller', other: 'Otra' };

/** Services sold through the plugin; stands are sold apart. */
const EDITION_SERVICES = ['conferencias', 'salidas', 'talleres', 'otras'];

const GROUPS = {
    fairs: ['min_visitas', 'max_visitas', 'anios', 'no_anios'],
    spend: ['gasto_min', 'gasto_max', 'pago', 'grupo'],
    services: ['productos', 'favorito', 'no_productos'],
    sales: ['compro', 'no_compro', 'sin_pagar', 'edicion_con', 'edicion_sin', 'actividades'],
    person: ['tipos', 'usuario', 'pais', 'paises', 'departamentos', 'ciudades', 'generos', 'perfiles', 'idiomas'],
    email: ['min_estrellas', 'max_estrellas', 'campana_id', 'descanso_dias'],
} satisfies Record<string, (keyof Segment)[]>;

const selectClass =
    'border-input bg-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden';

const isSet = (v: unknown) => (Array.isArray(v) ? v.length > 0 : v !== undefined && v !== null && v !== '' && v !== false);

/**
 * Filters that pick who receives a campaign, with a live count of people who would get it.
 * Only contacts who accept broadcasts are ever counted.
 */
export default function SegmentBuilder({
    value,
    onChange,
    options,
    audiences = [],
}: {
    value: Segment;
    onChange: (s: Segment) => void;
    options: SegmentOptions;
    audiences?: AudienceOption[];
}) {
    const [result, setResult] = useState<SegmentCount | null>(null);
    const [failed, setFailed] = useState(false);
    const [activityQuery, setActivityQuery] = useState('');

    const set = (patch: Partial<Segment>) => onChange({ ...value, ...patch });
    const active = (group: keyof typeof GROUPS) => GROUPS[group].filter((k) => isSet(value[k])).length;
    const total = (Object.keys(GROUPS) as (keyof typeof GROUPS)[]).reduce((n, g) => n + active(g), 0);

    const purchaseYears = useMemo(() => {
        const now = new Date().getFullYear();
        return [...new Set([options.sellingYear, now, ...options.years])].sort((a, b) => b - a).map((y): [string, string] => [String(y), String(y)]);
    }, [options.sellingYear, options.years]);

    const activities = useMemo(() => {
        const q = activityQuery.trim().toLowerCase();
        return options.activities.filter((a) => !q || a.name.toLowerCase().includes(q) || (value.actividades ?? []).includes(a.id));
    }, [options.activities, activityQuery, value.actividades]);

    const key = JSON.stringify(value);
    useEffect(() => {
        let current = true;
        const timer = setTimeout(() => {
            crmJson<SegmentCount>('/campaigns/segment/count', { segment: JSON.parse(key), people: true })
                .then((r) => current && (setResult(r), setFailed(false)))
                .catch(() => current && setFailed(true));
        }, 300);
        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [key]);

    // One option per possible number of fairs, plus one so the filter keeps up after the next fair.
    const maxFairs = Math.max(4, options.heldYears.length + 1);
    const fairs = (n: number) => (n === 1 ? '1 feria' : `${n} ferias`);
    const visits =
        value.max_visitas === 0
            ? 'nunca'
            : value.min_visitas && value.min_visitas === value.max_visitas
              ? `=${value.min_visitas}`
              : value.min_visitas && value.max_visitas === undefined
                ? `${value.min_visitas}+`
                : value.min_visitas || value.max_visitas
                  ? 'rango'
                  : '';
    const setVisits = (v: string) => {
        if (v === 'rango') return;
        if (v === 'nunca') return set({ min_visitas: undefined, max_visitas: 0 });
        if (v.startsWith('=')) return set({ min_visitas: Number(v.slice(1)), max_visitas: Number(v.slice(1)) });
        set({ min_visitas: v ? parseInt(v) : undefined, max_visitas: undefined });
    };
    const levels = Array.from({ length: maxFairs }, (_, i) => i + 1);

    const unknown = options.spend.years.map((y) => y.people - y.known).reduce((a, b) => a + b, 0);

    return (
        <div className="grid grid-cols-1 gap-4">
            <div className="bg-primary/5 grid grid-cols-1 gap-2 rounded-lg border p-3">
                <div className="flex items-center gap-3" aria-live="polite">
                    <Users className="text-primary h-5 w-5 shrink-0" aria-hidden />
                    <div className="text-sm">
                        {!result && !failed ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" aria-label="Contando" />
                        ) : (
                            <>
                                <span className="text-lg font-semibold tabular-nums">{failed || !result ? '—' : number.format(result.count)}</span>{' '}
                                personas recibirán esta campaña
                            </>
                        )}
                        <div className="text-muted-foreground text-xs">
                            {result && result.unreachable > 0
                                ? result.unreachable === 1
                                    ? 'Otra persona cumple los filtros, pero no tiene correo o no recibe difusiones.'
                                    : `Otras ${number.format(result.unreachable)} cumplen los filtros, pero no tienen correo o no reciben difusiones.`
                                : 'Solo cuenta contactos activos (no desinscritos) con correo.'}
                        </div>
                    </div>
                </div>
                {result && result.people.length > 0 && <PeopleList result={result} />}
            </div>

            <div className="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                {audiences.length > 0 && (
                    <div className="grid gap-2">
                        <Label htmlFor="publico">Empezar desde un público listo</Label>
                        <select
                            id="publico"
                            className={selectClass}
                            value=""
                            onChange={(e) => {
                                const chosen = audiences[Number(e.target.value)];
                                if (chosen) onChange({ ...chosen.segment });
                            }}
                        >
                            <option value="">Elegir…</option>
                            {[...new Set(audiences.map((a) => a.group))].map((group) => (
                                <optgroup key={group} label={group}>
                                    {audiences.map((a, i) =>
                                        a.group === group ? (
                                            <option key={i} value={i}>
                                                {a.name}
                                            </option>
                                        ) : null,
                                    )}
                                </optgroup>
                            ))}
                        </select>
                    </div>
                )}
                {total > 0 && (
                    <button
                        type="button"
                        className="text-muted-foreground hover:text-foreground flex h-10 items-center gap-1 text-sm"
                        onClick={() => onChange({})}
                    >
                        <X className="h-4 w-4" aria-hidden />
                        Quitar filtros
                    </button>
                )}
            </div>

            <p className="text-muted-foreground text-xs">Cada filtro reduce la lista: la persona debe cumplir todos los que elijas.</p>

            <div className="divide-y rounded-xl border">
                <Group title="Ferias a las que fueron" hint="Fidelidad y años" active={active('fairs')} open>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            id="visitas"
                            label="Número de ferias"
                            value={visits}
                            onChange={setVisits}
                            options={[
                                ['', 'Cualquiera'],
                                ...levels.map((n): [string, string] => [`${n}+`, n === 1 ? 'Al menos 1 feria' : `${n} o más ferias`]),
                                ...levels.map((n): [string, string] => [`=${n}`, `Exactamente ${fairs(n)}`]),
                                ['nunca', 'Nunca han ido'],
                                ...(visits === 'rango'
                                    ? [
                                          [
                                              'rango',
                                              value.min_visitas
                                                  ? `De ${value.min_visitas} a ${value.max_visitas} ferias`
                                                  : `Hasta ${fairs(value.max_visitas!)}`,
                                          ] as [string, string],
                                      ]
                                    : []),
                            ]}
                        />
                        <p className="text-muted-foreground self-end pb-2 text-xs">
                            Cuenta solo ferias ya realizadas y cargadas en el CRM
                            {options.heldYears.length > 0 && `: ${[...options.heldYears].reverse().join(', ')}`}. Comprar {options.sellingYear} aún no
                            suma.
                        </p>
                    </div>
                    {options.heldYears.length > 0 && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <CheckList
                                legend="Estuvieron en"
                                items={options.heldYears.map((y) => [y, String(y)])}
                                value={value.anios}
                                onChange={(anios) => set({ anios })}
                            >
                                {(value.anios?.length ?? 0) > 1 && (
                                    <CheckLabel
                                        label="En todos esos años"
                                        checked={!!value.anios_todos}
                                        onChange={(on) => set({ anios_todos: on || undefined })}
                                    />
                                )}
                            </CheckList>
                            <CheckList
                                legend="No estuvieron en"
                                items={options.heldYears.map((y) => [y, String(y)])}
                                value={value.no_anios}
                                onChange={(no_anios) => set({ no_anios })}
                            />
                        </div>
                    )}
                </Group>

                <Group title="Gasto" hint="Cuánto han pagado por sus inscripciones" active={active('spend')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <MoneyField id="gasto_min" label="Desde" value={value.gasto_min} onChange={(gasto_min) => set({ gasto_min })} />
                        <MoneyField id="gasto_max" label="Hasta" value={value.gasto_max} onChange={(gasto_max) => set({ gasto_max })} />
                    </div>
                    {options.spend.top20 !== null && (
                        <div className="flex flex-wrap gap-2">
                            {(
                                [
                                    ['20 % que más gasta', options.spend.top20],
                                    ['Mitad que más gasta', options.spend.top50],
                                ] as [string, number][]
                            ).map(([label, amount]) => (
                                <button
                                    key={label}
                                    type="button"
                                    aria-pressed={value.gasto_min === amount && value.gasto_max === undefined}
                                    className="hover:bg-muted aria-pressed:bg-primary/10 aria-pressed:border-primary rounded-full border px-3 py-1 text-xs"
                                    onClick={() => set({ gasto_min: amount, gasto_max: undefined, gasto_anios: undefined })}
                                >
                                    {label} · desde {money.format(amount)}
                                </button>
                            ))}
                        </div>
                    )}
                    {(value.gasto_min !== undefined || value.gasto_max !== undefined) && (
                        <CheckList
                            legend="Sumar solo lo gastado en"
                            items={options.years.map((y) => [y, String(y)])}
                            value={value.gasto_anios}
                            onChange={(gasto_anios) => set({ gasto_anios })}
                            hint="Sin marcar ninguno, suma todas las ferias."
                        />
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            id="pago"
                            label="Pago o cortesía"
                            value={value.pago ?? ''}
                            onChange={(v) => set({ pago: v || undefined })}
                            options={[['', 'Todos'], ...Object.entries(options.payments)]}
                        />
                        <div className="self-end pb-2.5">
                            <CheckLabel
                                label="Compraron para dos o más personas"
                                checked={!!value.grupo}
                                onChange={(on) => set({ grupo: on || undefined })}
                            />
                        </div>
                    </div>
                    <div className="text-muted-foreground grid gap-1 text-xs">
                        <p>
                            Es lo que costó la inscripción de cada persona. Las ferias pasadas salen de la columna «Valor total» del Excel; desde
                            agosto de 2026, de los pedidos pagados del plugin.
                        </p>
                        <ul>
                            {options.spend.years.map((y) => (
                                <li key={y.year}>
                                    {y.year}: {number.format(y.known)} de {number.format(y.people)} personas con valor, {number.format(y.paid)}{' '}
                                    pagaron.
                                </li>
                            ))}
                        </ul>
                        {unknown > 0 && <p>Quien no tiene ningún valor registrado queda fuera cuando filtras por gasto.</p>}
                    </div>
                </Group>

                <Group title="Servicios" hint="Favorito, comprados y por ofrecer" active={active('services')}>
                    <CheckList
                        legend="Su favorito es"
                        items={Object.entries(options.products)}
                        value={value.favorito}
                        onChange={(favorito) => set({ favorito })}
                        hint="El que han comprado en más ferias; si empata, el que tiene más cupos."
                    />
                    <CheckList
                        legend="Han comprado alguna vez"
                        items={Object.entries(options.products)}
                        value={value.productos}
                        onChange={(productos) => set({ productos })}
                    />
                    <CheckList
                        legend="Nunca han comprado"
                        items={Object.entries(options.products)}
                        value={value.no_productos}
                        onChange={(no_productos) => set({ no_productos })}
                    />
                </Group>

                <Group title="Compras de una edición" hint={`Quién ya compró ${options.sellingYear} y qué le falta`} active={active('sales')}>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <SelectField
                            id="compro"
                            label="Ya compraron"
                            value={value.compro ? String(value.compro) : ''}
                            onChange={(v) =>
                                set({ compro: v ? Number(v) : undefined, ...(v ? {} : { edicion_con: undefined, edicion_sin: undefined }) })
                            }
                            options={[['', 'Sin filtro'], ...purchaseYears]}
                        />
                        <SelectField
                            id="no_compro"
                            label="Aún no compran"
                            value={value.no_compro ? String(value.no_compro) : ''}
                            onChange={(v) => set({ no_compro: v ? Number(v) : undefined })}
                            options={[['', 'Sin filtro'], ...purchaseYears]}
                        />
                        <SelectField
                            id="sin_pagar"
                            label="Empezaron y no pagaron"
                            value={value.sin_pagar ? String(value.sin_pagar) : ''}
                            onChange={(v) => set({ sin_pagar: v ? Number(v) : undefined })}
                            options={[['', 'Sin filtro'], ...purchaseYears]}
                        />
                    </div>
                    {value.compro && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <CheckList
                                legend={`En ${value.compro} ya tienen`}
                                items={EDITION_SERVICES.map((k) => [k, options.products[k]])}
                                value={value.edicion_con}
                                onChange={(edicion_con) => set({ edicion_con })}
                            />
                            <CheckList
                                legend={`En ${value.compro} les falta`}
                                items={EDITION_SERVICES.map((k) => [k, options.products[k]])}
                                value={value.edicion_sin}
                                onChange={(edicion_sin) => set({ edicion_sin })}
                            />
                        </div>
                    )}
                    {options.activities.length > 0 && (
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">
                                Inscritos en alguna de estas actividades
                                {(value.actividades ?? []).length > 0 && (
                                    <span className="text-muted-foreground font-normal"> · {value.actividades!.length} elegidas</span>
                                )}
                            </legend>
                            <Input
                                type="search"
                                placeholder="Buscar actividad"
                                aria-label="Buscar actividad"
                                value={activityQuery}
                                onChange={(e) => setActivityQuery(e.target.value)}
                            />
                            <div className="max-h-56 overflow-y-auto rounded-md border p-2">
                                {activities.map((a) => (
                                    <div key={a.id} className="hover:bg-muted/50 flex items-start gap-2 rounded px-2 py-1.5">
                                        <Checkbox
                                            id={`act-${a.id}`}
                                            checked={(value.actividades ?? []).includes(a.id)}
                                            onCheckedChange={(on) => set({ actividades: toggle(value.actividades, a.id, on === true) })}
                                        />
                                        <Label htmlFor={`act-${a.id}`} className="grid cursor-pointer gap-0.5 font-normal">
                                            <span>{a.name}</span>
                                            <span className="text-muted-foreground text-xs">
                                                {ACTIVITY_TYPES[a.type] ?? a.type} · {day(a.date)}
                                            </span>
                                        </Label>
                                    </div>
                                ))}
                                {activities.length === 0 && <p className="text-muted-foreground p-2 text-sm">Ninguna actividad coincide.</p>}
                            </div>
                        </fieldset>
                    )}
                </Group>

                <Group title="Persona y lugar" hint="Ciudad, país, tipo de contacto" active={active('person')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            id="pais"
                            label="Procedencia"
                            value={value.pais ?? ''}
                            onChange={(v) => set({ pais: v || undefined })}
                            options={[
                                ['', 'Todas'],
                                ['colombia', 'Colombia'],
                                ['internacional', 'Fuera de Colombia'],
                            ]}
                        />
                        <SelectField
                            id="usuario"
                            label="Usuario"
                            value={value.usuario ?? ''}
                            onChange={(v) => set({ usuario: v || undefined })}
                            options={[
                                ['', 'Clientes y suscriptores'],
                                ['cliente', 'Clientes (ya compraron)'],
                                ['suscriptor', 'Suscriptores (aún no compran)'],
                            ]}
                        />
                        <PlacePicker
                            label="Ciudad"
                            options={options.places.ciudades}
                            value={value.ciudades}
                            onChange={(ciudades) => set({ ciudades })}
                        />
                        <PlacePicker
                            label="Departamento"
                            options={options.places.departamentos}
                            value={value.departamentos}
                            onChange={(departamentos) => set({ departamentos })}
                        />
                        <PlacePicker label="País" options={options.places.paises} value={value.paises} onChange={(paises) => set({ paises })} />
                        <PlacePicker label="Género" options={options.places.generos} value={value.generos} onChange={(generos) => set({ generos })} />
                        <PlacePicker
                            label="Perfil"
                            options={options.places.perfiles}
                            value={value.perfiles}
                            onChange={(perfiles) => set({ perfiles })}
                        />
                        <PlacePicker label="Idioma" options={options.places.idiomas} value={value.idiomas} onChange={(idiomas) => set({ idiomas })} />
                    </div>
                    <CheckList legend="Tipo de contacto" items={TYPES} value={value.tipos} onChange={(tipos) => set({ tipos })} />
                </Group>

                <Group title="Reacción a los correos" hint="Quién abre, quién no y cuándo descansar" active={active('email')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            id="estrellas"
                            label="Interacción con los correos"
                            value={value.max_estrellas ? `<${value.max_estrellas}` : value.min_estrellas ? String(value.min_estrellas) : ''}
                            onChange={(v) =>
                                set(
                                    v.startsWith('<')
                                        ? { min_estrellas: undefined, max_estrellas: Number(v.slice(1)) }
                                        : { min_estrellas: v ? Number(v) : undefined, max_estrellas: undefined },
                                )
                            }
                            options={[
                                ['', 'Cualquiera'],
                                ['5', '★★★★★ (abren y hacen clic siempre)'],
                                ['4', '★★★★ o más'],
                                ['3', '★★★ o más'],
                                ['2', '★★ o más'],
                                ['<2', '★★ o menos'],
                                ['<1', '★ (casi nunca abren)'],
                            ]}
                        />
                        <SelectField
                            id="descanso"
                            label="Descanso entre correos"
                            value={value.descanso_dias ? String(value.descanso_dias) : ''}
                            onChange={(v) => set({ descanso_dias: v ? Number(v) : undefined })}
                            options={[
                                ['', 'Sin descanso'],
                                ...[...new Set([3, 7, 15, 30, ...(value.descanso_dias ? [value.descanso_dias] : [])])]
                                    .sort((a, b) => a - b)
                                    .map((n): [string, string] => [String(n), `Omitir si recibió otra campaña en ${n} días`]),
                            ]}
                        />
                        {options.campaigns.length > 0 && (
                            <>
                                <SelectField
                                    id="campana_accion"
                                    label="Según otra campaña"
                                    value={value.campana_accion ?? ''}
                                    onChange={(v) =>
                                        set(
                                            v
                                                ? { campana_accion: v, campana_id: value.campana_id ?? options.campaigns[0].id }
                                                : { campana_accion: undefined, campana_id: undefined },
                                        )
                                    }
                                    options={[['', 'Sin filtro'], ...Object.entries(options.campaignActions)]}
                                />
                                {value.campana_accion && (
                                    <SelectField
                                        id="campana_id"
                                        label="Campaña"
                                        value={String(value.campana_id ?? '')}
                                        onChange={(v) => set({ campana_id: Number(v) })}
                                        options={options.campaigns.map((c): [string, string] => [String(c.id), c.name])}
                                    />
                                )}
                            </>
                        )}
                    </div>
                </Group>
            </div>
        </div>
    );
}

function toggle<T>(list: T[] | undefined, item: T, on: boolean): T[] {
    return on ? [...(list ?? []), item] : (list ?? []).filter((x) => x !== item);
}

/** A collapsible set of filters that says how many are on while it is closed. */
function Group({
    title,
    hint,
    active,
    open = false,
    children,
}: {
    title: string;
    hint: string;
    active: number;
    open?: boolean;
    children: ReactNode;
}) {
    // Opens with filters inside; later the person decides.
    const [initial] = useState(open || active > 0);
    return (
        <details className="group" open={initial}>
            <summary className="hover:bg-muted/50 flex cursor-pointer list-none items-center gap-3 px-4 py-3 [&::-webkit-details-marker]:hidden">
                <span className="min-w-0 flex-1">
                    <span className="text-sm font-medium">{title}</span>
                    <span className="text-muted-foreground block text-xs">{hint}</span>
                </span>
                {active > 0 && (
                    <span className="bg-primary/15 text-primary rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap">
                        {active === 1 ? '1 filtro' : `${active} filtros`}
                    </span>
                )}
                <ChevronDown className="text-muted-foreground h-4 w-4 shrink-0 transition-transform group-open:rotate-180" aria-hidden />
            </summary>
            <div className="grid grid-cols-1 gap-5 px-4 pt-1 pb-5">{children}</div>
        </details>
    );
}

function PeopleList({ result }: { result: SegmentCount }) {
    return (
        <details className="text-sm">
            <summary className="text-primary cursor-pointer text-xs font-medium">Ver quiénes son</summary>
            <div className="bg-background mt-2 max-h-72 overflow-auto rounded-md border">
                <table className="w-full min-w-[30rem] text-xs">
                    <thead className="bg-muted text-muted-foreground sticky top-0 text-left">
                        <tr>
                            {['Persona', 'Ciudad', 'Ferias', 'Gasto', 'Favorito'].map((h) => (
                                <th key={h} scope="col" className="px-3 py-2 font-medium">
                                    {h}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {result.people.map((p) => (
                            <tr key={p.id}>
                                <td className="px-3 py-1.5">
                                    <a href={`/contacts/${p.id}`} target="_blank" rel="noreferrer" className="underline-offset-4 hover:underline">
                                        {p.name}
                                    </a>
                                </td>
                                <td className="px-3 py-1.5">{p.city ?? '—'}</td>
                                <td className="px-3 py-1.5 tabular-nums">{p.fairs}</td>
                                <td className="px-3 py-1.5 whitespace-nowrap tabular-nums">
                                    {p.spent === null ? 'Sin dato' : money.format(p.spent)}
                                </td>
                                <td className="px-3 py-1.5">{p.favorite ?? '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {result.count > result.people.length && (
                <p className="text-muted-foreground mt-1 text-xs">Se muestran las {result.people.length} que más han gastado.</p>
            )}
        </details>
    );
}

function CheckLabel({ label, checked, onChange }: { label: string; checked: boolean; onChange: (on: boolean) => void }) {
    const id = useId();
    return (
        <div className="flex items-center gap-2">
            <Checkbox id={id} checked={checked} onCheckedChange={(on) => onChange(on === true)} />
            <Label htmlFor={id} className="cursor-pointer font-normal">
                {label}
            </Label>
        </div>
    );
}

function CheckList<T extends string | number>({
    legend,
    items,
    value,
    onChange,
    hint,
    children,
}: {
    legend: string;
    items: [T, string][];
    value: T[] | undefined;
    onChange: (v: T[] | undefined) => void;
    hint?: string;
    children?: ReactNode;
}) {
    return (
        <fieldset className="grid content-start gap-2">
            <legend className="mb-2 text-sm font-medium">{legend}</legend>
            <div className="flex flex-wrap gap-x-4 gap-y-2">
                {items.map(([key, label]) => (
                    <CheckLabel
                        key={key}
                        label={label}
                        checked={(value ?? []).includes(key)}
                        onChange={(on) => {
                            const next = toggle(value, key, on);
                            onChange(next.length ? next : undefined);
                        }}
                    />
                ))}
            </div>
            {children}
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
        </fieldset>
    );
}

/** Adds values one by one from a list with counts, shown as removable chips. Hidden when no contact has the data. */
function PlacePicker({
    label,
    options,
    value,
    onChange,
}: {
    label: string;
    options: { value: string; count: number }[];
    value: string[] | undefined;
    onChange: (v: string[] | undefined) => void;
}) {
    const id = useId();
    const chosen = value ?? [];
    if (options.length === 0 && chosen.length === 0) return null;

    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            <select id={id} className={selectClass} value="" onChange={(e) => e.target.value && onChange([...chosen, e.target.value])}>
                <option value="">{chosen.length ? 'Agregar otra opción…' : 'Todas las opciones'}</option>
                {options
                    .filter((o) => !chosen.includes(o.value))
                    .map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.value} ({number.format(o.count)})
                        </option>
                    ))}
            </select>
            {chosen.length > 0 && (
                <ul className="flex flex-wrap gap-1.5">
                    {chosen.map((v) => (
                        <li key={v}>
                            <button
                                type="button"
                                className="bg-secondary text-secondary-foreground flex items-center gap-1 rounded-full py-1 pr-2 pl-3 text-xs"
                                aria-label={`Quitar ${v}`}
                                onClick={() => {
                                    const next = chosen.filter((x) => x !== v);
                                    onChange(next.length ? next : undefined);
                                }}
                            >
                                {v}
                                <X className="h-3 w-3" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function MoneyField({
    id,
    label,
    value,
    onChange,
}: {
    id: string;
    label: string;
    value: number | undefined;
    onChange: (v: number | undefined) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <div className="relative">
                <span className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm">$</span>
                <Input
                    id={id}
                    inputMode="numeric"
                    className="pl-7 tabular-nums"
                    placeholder="Sin límite"
                    value={value === undefined ? '' : number.format(value)}
                    onChange={(e) => {
                        const digits = e.target.value.replace(/\D/g, '').slice(0, 9);
                        onChange(digits === '' ? undefined : Number(digits));
                    }}
                />
            </div>
        </div>
    );
}

function SelectField({
    id,
    label,
    value,
    onChange,
    options,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (v: string) => void;
    options: [string, string][];
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <select id={id} className={selectClass} value={value} onChange={(e) => onChange(e.target.value)}>
                {options.map(([v, text]) => (
                    <option key={v} value={v}>
                        {text}
                    </option>
                ))}
            </select>
        </div>
    );
}
