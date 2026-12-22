import ContentEditor from '@/components/campaigns/content-editor';
import Flash from '@/components/campaigns/flash';
import LaunchDialog, { type Sender } from '@/components/campaigns/launch-dialog';
import SegmentBuilder, { type AudienceOption, type SegmentOptions } from '@/components/campaigns/segment-builder';
import TestDialog from '@/components/campaigns/test-dialog';
import { type Anchor, type CampaignStatus, type Content, type Fair, type Segment, StatusBadge } from '@/components/campaigns/types';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { dateTime, day } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { BookmarkPlus, CalendarClock, LayoutTemplate, LoaderCircle, Save, Trash2, TriangleAlert } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

interface PageProps {
    campaign: Content & {
        id: number;
        segment: Segment;
        status: CampaignStatus;
        scheduled_at: string | null;
        anchor: Anchor | null;
        anchor_label: string | null;
        business_hours: boolean;
        continuous_until: string | null;
    };
    options: SegmentOptions;
    audiences: AudienceOption[];
    fair: Fair | null;
    window: string;
    fields: Record<string, string>;
    sender: Sender;
    testEmail: string;
    [key: string]: unknown;
}

type Form = Content & { segment: Segment };

export default function CampaignEdit() {
    const { campaign, options, audiences, fair, window: allowedHours, fields, sender, testEmail } = usePage<PageProps>().props;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Campañas', href: '/campaigns' },
        { title: campaign.name, href: `/campaigns/${campaign.id}/edit` },
    ];

    const { data, setData, put, processing, errors, isDirty } = useForm<Form>({
        name: campaign.name,
        subject: campaign.subject ?? '',
        preheader: campaign.preheader ?? '',
        body: campaign.body ?? '',
        body_format: campaign.body_format ?? 'markdown',
        segment: campaign.segment ?? {},
    });

    /** Saves, then runs `next` (test send, launch…) on the saved version. */
    const save = (next?: () => void) => put(`/campaigns/${campaign.id}`, { preserveScroll: true, onSuccess: () => next?.() });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        save();
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={campaign.name} />

            <form onSubmit={submit} className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex items-start gap-3">
                        <Heading title={campaign.name} description="Escribe el correo, elige a quién le llega y envíalo o prográmalo." />
                        <StatusBadge status={campaign.status} />
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" variant="outline" disabled={processing}>
                            {processing ? <LoaderCircle className="animate-spin" aria-hidden /> : <Save aria-hidden />}
                            {isDirty ? 'Guardar' : 'Guardado'}
                        </Button>
                        <TestDialog
                            description="Llega solo a este correo, con datos de ejemplo y «[Prueba]» en el asunto. No cuenta en las estadísticas."
                            defaultEmail={testEmail}
                            disabled={!sender.ready}
                            onSend={(email) => save(() => router.post(`/campaigns/${campaign.id}/test`, { email }, { preserveScroll: true }))}
                        />
                        <LaunchDialog
                            segment={data.segment}
                            sender={sender}
                            campaign={campaign}
                            options={options}
                            fair={fair}
                            window={allowedHours}
                            onLaunch={(launch) =>
                                save(() =>
                                    router.post(`/campaigns/${campaign.id}/launch`, {
                                        ...launch,
                                        anchor: launch.anchor ? { ...launch.anchor } : null,
                                    }),
                                )
                            }
                            onStagger={(stagger) => save(() => router.post(`/campaigns/${campaign.id}/stagger`, { ...stagger }))}
                        />
                    </div>
                </div>

                <Flash />

                {!sender.ready && (
                    <Alert>
                        <TriangleAlert className="h-4 w-4" aria-hidden />
                        <AlertDescription>
                            El correo de difusión aún no está verificado. Puedes preparar la campaña, pero para probarla o enviarla primero
                            configúralo en Configuración › Correo de envíos.
                        </AlertDescription>
                    </Alert>
                )}
                {campaign.status === 'scheduled' && (
                    <Alert>
                        <CalendarClock className="h-4 w-4" aria-hidden />
                        <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                Está programada
                                {campaign.scheduled_at && ` para el ${dateTime.format(new Date(`${campaign.scheduled_at}:00-05:00`))}`}
                                {campaign.anchor_label && ` (${campaign.anchor_label.toLowerCase()})`}
                                {campaign.continuous_until && ` y seguirá abierta hasta el ${day(campaign.continuous_until)}`}. Los cambios que
                                guardes se enviarán en esa fecha.
                            </span>
                            <Button type="button" variant="outline" size="sm" onClick={() => router.post(`/campaigns/${campaign.id}/cancel`)}>
                                Quitar programación
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}

                <section aria-labelledby="content-title" className="grid gap-4">
                    <h2 id="content-title" className="text-lg font-semibold">
                        1. Contenido
                    </h2>
                    <ContentEditor data={data} setData={setData} errors={errors} fields={fields} />
                </section>

                <section aria-labelledby="segment-title" className="grid max-w-3xl grid-cols-1 gap-4">
                    <h2 id="segment-title" className="text-lg font-semibold">
                        2. Público
                    </h2>
                    <SegmentBuilder value={data.segment} onChange={(s) => setData('segment', s)} options={options} audiences={audiences} />
                    <SaveAudience segment={data.segment} />
                </section>

                <div className="flex flex-wrap gap-2 border-t pt-4">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => save(() => router.post('/campaigns/templates', { from_campaign: campaign.id }))}
                        disabled={processing}
                    >
                        <LayoutTemplate aria-hidden />
                        Guardar como plantilla
                    </Button>
                    {campaign.status === 'draft' && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="text-destructive"
                            onClick={() => confirm('¿Borrar este borrador?') && router.delete(`/campaigns/${campaign.id}`)}
                        >
                            <Trash2 aria-hidden />
                            Borrar borrador
                        </Button>
                    )}
                </div>
            </form>
        </AppLayout>
    );
}

/** Keeps the current filters with a name, to use them in other campaigns. */
function SaveAudience({ segment }: { segment: Segment }) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    if (Object.keys(segment).length === 0) return null;

    const save = () =>
        router.post(
            '/campaigns/audiences',
            { name, segment: segment as never },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setOpen(false);
                    setName('');
                },
            },
        );

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" className="justify-self-start">
                    <BookmarkPlus aria-hidden />
                    Guardar este público
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Guardar este público</DialogTitle>
                    <DialogDescription>
                        Quedará en Campañas › Públicos. Se guardan los filtros, así que la lista siempre está al día.
                    </DialogDescription>
                </DialogHeader>
                <Input
                    value={name}
                    maxLength={120}
                    placeholder="Por ejemplo: Fieles de Cali"
                    aria-label="Nombre del público"
                    onChange={(e) => setName(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (name.trim()) save();
                        }
                    }}
                />
                <DialogFooter>
                    <Button type="button" disabled={!name.trim()} onClick={save}>
                        Guardar
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
