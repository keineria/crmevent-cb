import Heading from '@/components/heading';
import ComparisonChart, { show, valueAt, type FairLine, type Measure } from '@/components/reports/comparison-chart';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { number } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { TrendingDown, TrendingUp } from 'lucide-react';
import { useState } from 'react';

interface Edition {
    year: number;
    opened: string;
    fair: string | null;
    open: boolean;
    undated: number;
    people: number[];
    money: number[] | null;
}

type Basis = 'opened' | 'fair';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Reportes', href: '/reports' },
    { title: 'Comparar ferias', href: '/reports/comparacion' },
];

const daysBetween = (from: string, to: string) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000);
const fullDate = new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
const longDate = (date?: string) => (date ? fullDate.format(new Date(`${date}T00:00:00Z`)) : '—');
const plural = (n: number, one: string, many: string) => `${number.format(n)} ${n === 1 ? one : many}`;

function Switch<T extends string>({
    label,
    value,
    options,
    onChange,
}: {
    label: string;
    value: T;
    options: [T, string][];
    onChange: (v: T) => void;
}) {
    return (
        <div role="group" aria-label={label} className="flex flex-wrap gap-1">
            {options.map(([key, text]) => (
                <Button
                    key={key}
                    size="sm"
                    variant={value === key ? 'default' : 'outline'}
                    aria-pressed={value === key}
                    onClick={() => onChange(key)}
                >
                    {text}
                </Button>
            ))}
        </div>
    );
}

export default function Comparison() {
    const { editions } = usePage<{ editions: Edition[]; [key: string]: unknown }>().props;
    const [basis, setBasis] = useState<Basis>('opened');
    const [measure, setMeasure] = useState<Measure>('people');
    const canMoney = editions.some((e) => e.money !== null);

    const lines: FairLine[] = editions
        .map((e, i) => ({
            year: e.year,
            color: `var(--fair-${i + 1})`,
            // The first day on sale is day 1; counting to the fair, the fair is 0 and the days before are negative.
            start: basis === 'opened' ? 1 : e.fair ? -daysBetween(e.opened, e.fair) : NaN,
            values: (measure === 'money' ? e.money : e.people) ?? [],
            current: e.open,
        }))
        .filter((l) => !Number.isNaN(l.start) && l.values.length > 0);

    const current = lines.find((l) => l.current);
    const now = current ? current.start + current.values.length - 1 : null;
    const today = current ? current.values[current.values.length - 1] : 0;
    const past = lines.filter((l) => l !== current);
    const describe = (x: number) =>
        basis === 'opened'
            ? `Día ${x} de ventas`
            : x === 0
              ? 'Día de inicio de la feria'
              : x < 0
                ? `Faltan ${plural(-x, 'día', 'días')}`
                : `Día ${x + 1} de feria`;
    const undated = editions.filter((e) => e.undated > 0);
    const noun = measure === 'money' ? 'vendidos' : 'inscritos';

    const last = past[0];
    const lastThen = last && now !== null ? valueAt(last, now) : null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Comparar ferias" />

            <div className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title="¿Vamos mejor que en ferias anteriores?"
                    description="Lo acumulado de cada feria, puesto a la misma altura de la venta. Cuenta inscripciones pagas del plugin y asistentes importados."
                />

                {editions.length === 0 ? (
                    <p className="text-muted-foreground text-sm">Aún no hay inscripciones con fecha de compra para comparar.</p>
                ) : (
                    <>
                        <div className="flex flex-wrap gap-4">
                            <Switch
                                label="Cómo alinear las ferias"
                                value={basis}
                                onChange={setBasis}
                                options={[
                                    ['opened', 'Desde que abrió la venta'],
                                    ['fair', 'Días que faltan para la feria'],
                                ]}
                            />
                            {canMoney && (
                                <Switch
                                    label="Qué comparar"
                                    value={measure}
                                    onChange={setMeasure}
                                    options={[
                                        ['people', 'Inscritos'],
                                        ['money', 'Ventas en pesos'],
                                    ]}
                                />
                            )}
                        </div>

                        {current && now !== null && (
                            <div className="rounded-xl border p-4">
                                <p className="text-muted-foreground text-sm">
                                    Feria {current.year} · {describe(now).toLowerCase()}
                                </p>
                                <p className="mt-1 text-2xl font-semibold tabular-nums">
                                    {show(today, measure)} <span className="text-muted-foreground text-base font-normal">{noun}</span>
                                </p>
                                {last && lastThen === null && (
                                    <p className="mt-1 text-sm">La feria {last.year} aún no había abierto la venta a esta altura.</p>
                                )}
                                {last && lastThen !== null && (
                                    <p className="mt-1 flex items-center gap-2 text-sm">
                                        {today >= lastThen ? (
                                            <TrendingUp className="size-4 shrink-0 text-green-700 dark:text-green-500" aria-hidden />
                                        ) : (
                                            <TrendingDown className="text-destructive size-4 shrink-0" aria-hidden />
                                        )}
                                        {today === lastThen
                                            ? `Igual que la feria ${last.year} a esta altura.`
                                            : `${show(Math.abs(today - lastThen), measure)} ${today > lastThen ? 'más' : 'menos'} que la feria ${last.year} a esta altura, que llevaba ${show(lastThen, measure)}.`}
                                    </p>
                                )}
                            </div>
                        )}

                        <section className="rounded-xl border p-4" aria-label="Gráfica de la comparación">
                            <ComparisonChart
                                lines={lines}
                                measure={measure}
                                describe={describe}
                                axis={(x) => number.format(Math.abs(x))}
                                marker={now}
                            />
                            <p className="text-muted-foreground mt-1 text-center text-xs">
                                {basis === 'opened'
                                    ? 'Días desde la primera venta de cada feria'
                                    : 'Días que faltan para la feria (0 es el jueves de apertura)'}
                            </p>
                        </section>

                        <section className="overflow-x-auto rounded-xl border" aria-label="Tabla de la comparación">
                            <table className="w-full min-w-[34rem] text-sm">
                                <thead className="text-muted-foreground text-left text-xs">
                                    <tr className="border-b">
                                        <th scope="col" className="px-4 py-2 font-medium">
                                            Feria
                                        </th>
                                        <th scope="col" className="px-4 py-2 font-medium">
                                            Primera venta
                                        </th>
                                        {now !== null && (
                                            <th scope="col" className="px-4 py-2 text-right font-medium">
                                                A esta altura
                                            </th>
                                        )}
                                        {now !== null && (
                                            <th scope="col" className="px-4 py-2 text-right font-medium">
                                                {current?.year} frente a esa feria
                                            </th>
                                        )}
                                        <th scope="col" className="px-4 py-2 text-right font-medium">
                                            Total final
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {lines.map((l) => {
                                        const then = now === null ? null : valueAt(l, now);
                                        const diff = today - (then ?? 0);
                                        return (
                                            <tr key={l.year}>
                                                <th scope="row" className="px-4 py-2 text-left font-medium">
                                                    {l.year}
                                                </th>
                                                <td className="px-4 py-2">{longDate(editions.find((e) => e.year === l.year)?.opened)}</td>
                                                {now !== null && (
                                                    <td className="px-4 py-2 text-right tabular-nums">
                                                        {then === null ? 'No había abierto' : show(then, measure)}
                                                    </td>
                                                )}
                                                {now !== null && (
                                                    <td className="px-4 py-2 text-right tabular-nums">
                                                        {l === current
                                                            ? '—'
                                                            : `${diff > 0 ? '+' : diff < 0 ? '−' : ''}${show(Math.abs(diff), measure)}`}
                                                    </td>
                                                )}
                                                <td className="px-4 py-2 text-right tabular-nums">
                                                    {l === current ? 'En venta' : show(l.values[l.values.length - 1], measure)}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </section>

                        {undated.length > 0 && (
                            <p className="text-muted-foreground text-xs">
                                No aparecen aquí las personas sin fecha de compra en el Excel:{' '}
                                {undated.map((e) => `${number.format(e.undated)} de ${e.year}`).join(', ')}.
                            </p>
                        )}
                    </>
                )}
            </div>
        </AppLayout>
    );
}
