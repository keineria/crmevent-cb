import Flash from '@/components/campaigns/flash';
import { type Segment } from '@/components/campaigns/types';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { number } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Mail, Trash2 } from 'lucide-react';

interface Preset {
    key: string;
    group: string;
    name: string;
    hint: string;
    segment: Segment;
    count: number;
}

interface Saved {
    id: number;
    name: string;
    summary: string[];
    segment: Segment;
    count: number;
    creator: string | null;
}

interface PageProps {
    presets: Preset[];
    saved: Saved[];
    spend: { year: number; people: number; known: number; paid: number }[];
    canEdit: boolean;
    [key: string]: unknown;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Campañas', href: '/campaigns' },
    { title: 'Públicos', href: '/campaigns/audiences' },
];

export default function CampaignAudiences() {
    const { presets, saved, spend, canEdit } = usePage<PageProps>().props;
    const groups = [...new Set(presets.map((p) => p.group))];
    const write = (name: string, segment: Segment) => router.post('/campaigns', { audience_name: name, segment: segment as never });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Públicos" />

            <div className="flex min-w-0 flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title="Públicos"
                    description="Grupos listos para escribirles. El número es cuántas personas recibirían el correo hoy; los filtros se pueden cambiar en la campaña."
                />

                <Flash />

                {saved.length > 0 && (
                    <section aria-labelledby="saved-title" className="grid gap-3">
                        <h2 id="saved-title" className="text-base font-semibold">
                            Guardados
                        </h2>
                        <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {saved.map((a) => (
                                <Card
                                    key={a.id}
                                    name={a.name}
                                    hint={a.summary.join(' · ')}
                                    count={a.count}
                                    onWrite={canEdit ? () => write(a.name, a.segment) : undefined}
                                    onDelete={
                                        canEdit
                                            ? () =>
                                                  confirm(`¿Borrar el público «${a.name}»?`) &&
                                                  router.delete(`/campaigns/audiences/${a.id}`, { preserveScroll: true })
                                            : undefined
                                    }
                                />
                            ))}
                        </ul>
                    </section>
                )}

                {groups.map((group) => (
                    <section key={group} aria-label={group} className="grid gap-3">
                        <h2 className="text-base font-semibold">{group}</h2>
                        <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {presets
                                .filter((p) => p.group === group)
                                .map((p) => (
                                    <Card
                                        key={p.key}
                                        name={p.name}
                                        hint={p.hint}
                                        count={p.count}
                                        onWrite={canEdit ? () => write(p.name, p.segment) : undefined}
                                    />
                                ))}
                        </ul>
                    </section>
                ))}

                {spend.length > 0 && (
                    <section aria-labelledby="coverage-title" className="text-muted-foreground max-w-3xl text-sm">
                        <h2 id="coverage-title" className="text-foreground mb-1 text-sm font-medium">
                            Qué ferias cubre el historial
                        </h2>
                        <ul>
                            {spend.map((y) => (
                                <li key={y.year}>
                                    {y.year}: {number.format(y.people)} personas, {number.format(y.known)} con valor registrado y{' '}
                                    {number.format(y.paid)} que pagaron.
                                </li>
                            ))}
                        </ul>
                        <p className="mt-1">Para contar ferias anteriores, importa sus listas en Contactos › Importar con su año.</p>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}

function Card({ name, hint, count, onWrite, onDelete }: { name: string; hint: string; count: number; onWrite?: () => void; onDelete?: () => void }) {
    return (
        <li className="flex flex-col gap-3 rounded-xl border p-4">
            <div className="flex items-start justify-between gap-3">
                <h3 className="text-sm font-medium">{name}</h3>
                <span className={`text-xl leading-none font-semibold tabular-nums ${count === 0 ? 'text-muted-foreground' : 'text-primary'}`}>
                    {number.format(count)}
                    <span className="sr-only"> personas</span>
                </span>
            </div>
            <p className="text-muted-foreground flex-1 text-xs">{hint}</p>
            {onWrite && (
                <div className="flex gap-2">
                    <Button variant="outline" size="sm" onClick={onWrite}>
                        <Mail aria-hidden />
                        Escribirles
                    </Button>
                    {onDelete && (
                        <Button variant="ghost" size="sm" className="text-destructive" aria-label={`Borrar ${name}`} onClick={onDelete}>
                            <Trash2 aria-hidden />
                        </Button>
                    )}
                </div>
            )}
        </li>
    );
}
