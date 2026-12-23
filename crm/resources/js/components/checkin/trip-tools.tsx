import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { dateTime, number } from '@/lib/format';
import { router, useForm } from '@inertiajs/react';
import { Check, ClipboardList, Copy, FileText, LoaderCircle, Megaphone, MessageCircle, RotateCcw } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';

export interface GuideLink {
    url: string;
    guide_name: string | null;
    expires_at: string;
    last_opened_at: string | null;
}

export type Channel = 'whatsapp' | 'correo';

export interface Notice {
    id: number;
    message: string;
    by: string | null;
    at: string;
    pending: number;
    channels: Partial<Record<Channel, { sent: number; total: number }>>;
    failed: { name: string; channel: Channel; error: string | null }[];
}

export interface TripPerson {
    activity: number;
    name: string;
    whatsapp_to: string | null;
}

export interface Trip {
    id: number;
    name: string;
    start_time: string | null;
}

const CHANNEL_NAMES: Record<Channel, string> = { whatsapp: 'WhatsApp', correo: 'Correo' };

export default function TripTools({
    trip,
    people,
    guide,
    notices,
    channels,
}: {
    trip: Trip;
    people: TripPerson[];
    guide: GuideLink | null;
    notices: Notice[];
    channels: Record<Channel, boolean>;
}) {
    const [open, setOpen] = useState<'guide' | 'notice' | null>(null);
    const sending = notices.some((n) => n.pending > 0);

    // Follow the messages while they go out.
    useEffect(() => {
        if (!sending) return;
        const timer = setInterval(() => router.reload({ only: ['notices'] }), 3000);
        const limit = setTimeout(() => clearInterval(timer), 120_000);
        return () => {
            clearInterval(timer);
            clearTimeout(limit);
        };
    }, [sending]);

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" onClick={() => setOpen('guide')}>
                    <ClipboardList aria-hidden />
                    Hoja del guía
                </Button>
                <Button variant="outline" onClick={() => setOpen('notice')} disabled={people.length === 0}>
                    <Megaphone aria-hidden />
                    Avisar a esta salida
                </Button>
            </div>

            {notices.length > 0 && <Notices trip={trip} notices={notices} />}

            {open === 'guide' && <GuideDialog trip={trip} guide={guide} onClose={() => setOpen(null)} />}
            {open === 'notice' && <NoticeDialog trip={trip} people={people} channels={channels} onClose={() => setOpen(null)} />}
        </div>
    );
}

function GuideDialog({ trip, guide, onClose }: { trip: Trip; guide: GuideLink | null; onClose: () => void }) {
    const base = `/checkin/salida/${trip.id}/hoja-guia`;
    const form = useForm({ guide_name: '' });
    const [copied, setCopied] = useState(false);

    const create: FormEventHandler = (e) => {
        e.preventDefault();
        form.post(base, { preserveScroll: true, preserveState: true });
    };

    const invitation = guide
        ? `Hola${guide.guide_name ? ` ${guide.guide_name}` : ''}, esta es la lista de la salida ${trip.name}. Ábrela una vez con internet y queda guardada en tu celular, también sin señal: ${guide.url}`
        : '';

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Hoja del guía</DialogTitle>
                    <DialogDescription>
                        Quiénes van a {trip.name}, con WhatsApp, comida, alergias y a quién llamar en una emergencia.
                    </DialogDescription>
                </DialogHeader>

                <section className="space-y-2">
                    <h3 className="text-sm font-semibold">En papel</h3>
                    <Button variant="outline" asChild>
                        <a href={`${base}.pdf`} target="_blank" rel="noreferrer">
                            <FileText aria-hidden />
                            Abrir PDF para imprimir
                        </a>
                    </Button>
                </section>

                <section className="space-y-3 border-t pt-4">
                    <h3 className="text-sm font-semibold">En el celular del guía</h3>
                    {guide ? (
                        <>
                            <div className="flex gap-2">
                                <Input readOnly value={guide.url} aria-label="Enlace del guía" onFocus={(e) => e.target.select()} />
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        navigator.clipboard.writeText(guide.url).then(() => {
                                            setCopied(true);
                                            setTimeout(() => setCopied(false), 2000);
                                        })
                                    }
                                >
                                    {copied ? <Check aria-hidden /> : <Copy aria-hidden />}
                                    {copied ? 'Copiado' : 'Copiar'}
                                </Button>
                            </div>
                            <Button asChild>
                                <a href={`https://wa.me/?text=${encodeURIComponent(invitation)}`} target="_blank" rel="noreferrer">
                                    <MessageCircle aria-hidden />
                                    Enviar por WhatsApp
                                </a>
                            </Button>
                            <p className="text-muted-foreground text-sm">
                                {guide.last_opened_at
                                    ? `La abrieron por última vez: ${dateTime.format(new Date(guide.last_opened_at))}`
                                    : 'Aún no la han abierto.'}
                                <br />
                                Deja de funcionar: {dateTime.format(new Date(guide.expires_at))}
                            </p>
                            <Button
                                variant="ghost"
                                className="text-destructive"
                                onClick={() => {
                                    if (confirm('¿Anular el enlace? El guía ya no podrá abrir la lista ni enviar llegadas.')) {
                                        router.delete(base, { preserveScroll: true, preserveState: true });
                                    }
                                }}
                            >
                                Anular enlace
                            </Button>
                        </>
                    ) : (
                        <form onSubmit={create} className="space-y-3">
                            <p className="text-muted-foreground text-sm">
                                Crea un enlace privado. El guía no necesita usuario, la lista le funciona sin señal y las llegadas que marque aparecen
                                aquí cuando recupere el internet.
                            </p>
                            <div className="grid gap-2">
                                <Label htmlFor="guide-name">Nombre del guía (opcional)</Label>
                                <Input id="guide-name" value={form.data.guide_name} onChange={(e) => form.setData('guide_name', e.target.value)} />
                                <InputError message={form.errors.guide_name} />
                            </div>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                                Crear enlace
                            </Button>
                        </form>
                    )}
                </section>
            </DialogContent>
        </Dialog>
    );
}

const PRESETS: [string, (t: Trip) => string][] = [
    ['Cambio de hora', () => 'La hora de encuentro cambió: ahora es a las __:__. El punto de encuentro es el mismo.'],
    ['Punto de encuentro', (t) => `El punto de encuentro cambió: nos vemos en ______${t.start_time ? ` a las ${t.start_time}` : ''}.`],
    ['Lluvia', () => 'La salida sigue en pie aunque llueva. Trae impermeable y botas.'],
    ['Cancelada', () => 'Por seguridad, la salida se cancela. Te escribimos pronto para contarte qué sigue.'],
];

function NoticeDialog({
    trip,
    people,
    channels,
    onClose,
}: {
    trip: Trip;
    people: TripPerson[];
    channels: Record<Channel, boolean>;
    onClose: () => void;
}) {
    const form = useForm<{ message: string; channels: Channel[] }>({
        message: '',
        channels: (['whatsapp', 'correo'] as Channel[]).filter((c) => channels[c]),
    });
    const [oneByOne, setOneByOne] = useState(false);
    const [opened, setOpened] = useState<number[]>([]);
    const message = form.data.message.trim();
    const unfinished = /__/.test(message);
    const ready = message.length >= 5 && !unfinished;
    const withPhone = people.filter((p) => p.whatsapp_to);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        const by = form.data.channels.map((c) => CHANNEL_NAMES[c]).join(' y ');
        if (!confirm(`¿Enviar este aviso por ${by} a las ${people.length} personas de ${trip.name}?\n\n${message}`)) return;
        form.post(`/checkin/salida/${trip.id}/avisos`, { preserveScroll: true, preserveState: true, onSuccess: onClose });
    };

    const personal = (name: string) => `Hola ${name.split(' ')[0]}, te escribimos de Colombia Birdfair sobre tu salida ${trip.name}. ${message}`;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Avisar a {trip.name}</DialogTitle>
                    <DialogDescription>
                        Le llega a las {number.format(people.length)} personas con cupo pago. El saludo y el nombre de la salida se agregan solos.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    <div className="flex flex-wrap gap-1" role="group" aria-label="Textos de ejemplo">
                        {PRESETS.map(([label, text]) => (
                            <Button key={label} type="button" size="sm" variant="outline" onClick={() => form.setData('message', text(trip))}>
                                {label}
                            </Button>
                        ))}
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="notice-message">Aviso</Label>
                        <Textarea
                            id="notice-message"
                            rows={4}
                            required
                            maxLength={600}
                            value={form.data.message}
                            onChange={(e) => form.setData('message', e.target.value)}
                        />
                        {unfinished && <p className="text-warning text-sm font-medium">Completa los espacios con la raya antes de enviar.</p>}
                        <InputError message={form.errors.message} />
                    </div>

                    <fieldset className="space-y-2">
                        <legend className="mb-2 text-sm font-medium">Enviar por</legend>
                        {(['whatsapp', 'correo'] as Channel[]).map((c) => (
                            <label key={c} className="flex items-start gap-3 text-sm">
                                <Checkbox
                                    className="mt-0.5"
                                    disabled={!channels[c]}
                                    checked={form.data.channels.includes(c)}
                                    onCheckedChange={(on) =>
                                        form.setData('channels', on ? [...form.data.channels, c] : form.data.channels.filter((x) => x !== c))
                                    }
                                />
                                <span>
                                    {CHANNEL_NAMES[c]}
                                    {!channels[c] && (
                                        <span className="text-muted-foreground block text-xs">
                                            {c === 'whatsapp'
                                                ? 'Un administrador lo activa en Configuración › WhatsApp.'
                                                : 'Un administrador lo activa en Configuración › Correo de envíos.'}
                                        </span>
                                    )}
                                    {c === 'whatsapp' && channels[c] && withPhone.length < people.length && (
                                        <span className="text-muted-foreground block text-xs">
                                            {people.length - withPhone.length} sin un número válido.
                                        </span>
                                    )}
                                </span>
                            </label>
                        ))}
                        <InputError message={form.errors.channels} />
                    </fieldset>

                    <DialogFooter className="gap-2">
                        <Button type="button" variant="ghost" disabled={!ready} onClick={() => setOneByOne(!oneByOne)} aria-expanded={oneByOne}>
                            Escribir uno por uno desde mi WhatsApp
                        </Button>
                        <Button type="submit" disabled={form.processing || !ready || form.data.channels.length === 0}>
                            {form.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                            Enviar aviso
                        </Button>
                    </DialogFooter>
                </form>

                {oneByOne && ready && (
                    <section className="space-y-2 border-t pt-4">
                        <p className="text-muted-foreground text-sm">
                            Cada botón abre WhatsApp con el mensaje listo; solo falta tocar enviar. Van {opened.length} de {withPhone.length}.
                        </p>
                        <ul className="divide-y rounded-xl border">
                            {withPhone.map((p) => (
                                <li key={p.activity} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                    <span className="min-w-0 truncate">{p.name}</span>
                                    <Button size="sm" variant={opened.includes(p.activity) ? 'ghost' : 'outline'} asChild>
                                        <a
                                            href={`https://wa.me/${p.whatsapp_to}?text=${encodeURIComponent(personal(p.name))}`}
                                            target="_blank"
                                            rel="noreferrer"
                                            onClick={() => setOpened((o) => (o.includes(p.activity) ? o : [...o, p.activity]))}
                                        >
                                            {opened.includes(p.activity) ? <Check aria-hidden /> : <MessageCircle aria-hidden />}
                                            {opened.includes(p.activity) ? 'Abierto' : 'Abrir'}
                                        </a>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </DialogContent>
        </Dialog>
    );
}

function Notices({ trip, notices }: { trip: Trip; notices: Notice[] }) {
    return (
        <section aria-label="Avisos enviados" className="space-y-2">
            {notices.map((n) => (
                <div key={n.id} className="rounded-xl border px-4 py-3 text-sm">
                    <p>{n.message}</p>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {[
                            dateTime.format(new Date(n.at)),
                            n.by,
                            ...(Object.entries(n.channels) as [Channel, { sent: number; total: number }][]).map(
                                ([c, d]) => `${CHANNEL_NAMES[c]}: ${d.sent} de ${d.total}`,
                            ),
                            n.pending ? 'enviando…' : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                    {n.failed.length > 0 && (
                        <Alert variant="destructive" className="mt-2">
                            <AlertDescription className="space-y-2">
                                <p>
                                    No salió para {n.failed.map((f) => `${f.name} (${CHANNEL_NAMES[f.channel]})`).join(', ')}. {n.failed[0].error}
                                </p>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            `/checkin/salida/${trip.id}/avisos/${n.id}/reintentar`,
                                            {},
                                            { preserveScroll: true, preserveState: true },
                                        )
                                    }
                                >
                                    <RotateCcw aria-hidden />
                                    Reintentar
                                </Button>
                            </AlertDescription>
                        </Alert>
                    )}
                </div>
            ))}
        </section>
    );
}
