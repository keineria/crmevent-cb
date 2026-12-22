import { crmJson } from '@/components/checkin/types';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime, day, number } from '@/lib/format';
import { CalendarClock, LoaderCircle, Send } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { type SegmentOptions } from './segment-builder';
import { type Anchor, type Fair, type Segment, type SegmentCount } from './types';

export interface Sender {
    ready: boolean;
    from: string | null;
    hourly: number;
    daily: number | null;
}

export interface LaunchData {
    scheduled_at?: string | null;
    anchor?: Anchor | null;
    business_hours: boolean;
    continuous_until?: string | null;
}

export interface StaggerData {
    levels: number[];
    starts_at: string;
    gap_days: number;
    business_hours: boolean;
}

type Mode = 'now' | 'later' | 'event' | 'levels';

const selectClass =
    'border-input bg-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden';

/** Y-m-d plus days, without time zones. */
const addDays = (date: string, days: number) => new Date(Date.parse(`${date}T00:00:00Z`) + days * 86400000).toISOString().slice(0, 10);

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

/**
 * When a campaign goes out: now, on a date, counted from the fair or an activity, or in waves by loyalty. Shows who gets
 * it and when it would be done before confirming.
 */
export default function LaunchDialog({
    segment,
    sender,
    campaign,
    options,
    fair,
    window: allowedHours,
    onLaunch,
    onStagger,
}: {
    segment: Segment;
    sender: Sender;
    campaign: { status: string; scheduled_at: string | null; anchor: Anchor | null; business_hours: boolean; continuous_until: string | null };
    options: SegmentOptions;
    fair: Fair | null;
    window: string;
    onLaunch: (data: LaunchData) => void;
    onStagger: (data: StaggerData) => void;
}) {
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState<Mode>(campaign.anchor ? 'event' : campaign.scheduled_at ? 'later' : 'now');
    const [when, setWhen] = useState(campaign.scheduled_at ?? '');
    const [anchor, setAnchor] = useState<Anchor>(campaign.anchor ?? { tipo: 'inicio', anio: fair?.year ?? null, dias: -30, hora: '09:00' });
    const [businessHours, setBusinessHours] = useState(campaign.business_hours);
    const [stayOpen, setStayOpen] = useState(campaign.continuous_until !== null);
    const [until, setUntil] = useState(campaign.continuous_until ?? (fair && fair.start > today() ? addDays(fair.start, -1) : ''));
    const [levels, setLevels] = useState<number[]>(() => Array.from({ length: Math.max(2, options.heldYears.length) + 1 }, (_, i) => i).reverse());
    const [gap, setGap] = useState(1);
    const [preview, setPreview] = useState<SegmentCount | null>(null);
    const [error, setError] = useState<string | null>(null);

    const upcoming = useMemo(
        () => options.activities.filter((a) => a.date && a.date >= today()).sort((a, b) => (a.date! < b.date! ? -1 : 1)),
        [options],
    );

    const eventDate =
        anchor.tipo === 'actividad'
            ? (options.activities.find((a) => a.id === anchor.actividad)?.date ?? null)
            : fair
              ? anchor.tipo === 'inicio'
                  ? fair.start
                  : fair.end
              : null;
    const anchorDate = eventDate ? addDays(eventDate, anchor.dias) : null;

    const startsAt = mode === 'later' || mode === 'levels' ? when || null : mode === 'event' && anchorDate ? `${anchorDate}T${anchor.hora}` : null;
    const past = startsAt !== null && startsAt.slice(0, 10) < today();

    // The waves set the number of fairs themselves, from the lowest level up.
    const audience = mode === 'levels' ? { ...segment, min_visitas: levels[levels.length - 1] || undefined, max_visitas: undefined } : segment;

    const key = JSON.stringify([audience, startsAt, businessHours]);
    useEffect(() => {
        if (!open) return;
        let current = true;
        setError(null);
        crmJson<SegmentCount>('/campaigns/segment/count', { segment: audience, starts_at: startsAt, business_hours: businessHours })
            .then((r) => current && setPreview(r))
            .catch((e: Error) => current && setError(e.message));
        return () => {
            current = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, key]);

    const canStayOpen = mode !== 'levels';
    const waits = mode !== 'now' || (stayOpen && canStayOpen);
    const invalid =
        !preview ||
        (preview.count === 0 && !waits) ||
        (mode === 'later' && !when) ||
        (mode === 'event' && (!anchorDate || past)) ||
        (mode === 'levels' && (!when || levels.length < 2)) ||
        (stayOpen && canStayOpen && !until);

    const confirm = () => {
        setOpen(false);
        if (mode === 'levels') {
            onStagger({ levels, starts_at: when, gap_days: gap, business_hours: businessHours });
            return;
        }
        onLaunch({
            scheduled_at: mode === 'later' ? when : null,
            anchor: mode === 'event' ? anchor : null,
            business_hours: businessHours,
            continuous_until: stayOpen ? until : null,
        });
    };

    const modes: [Mode, string][] = [
        ['now', 'Ahora'],
        ['later', 'En una fecha'],
        ['event', 'Según la feria o una actividad'],
        ...(campaign.status === 'draft' ? ([['levels', 'Preventa por fidelidad']] as [Mode, string][]) : []),
    ];

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" disabled={!sender.ready}>
                    <Send aria-hidden />
                    Enviar…
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Enviar la campaña</DialogTitle>
                    <DialogDescription>Revisa a quién le llega antes de confirmar. Lo que ya salió no se puede deshacer.</DialogDescription>
                </DialogHeader>

                <fieldset className="grid gap-2">
                    <legend className="mb-2 text-sm font-medium">¿Cuándo sale?</legend>
                    {modes.map(([m, label]) => (
                        <label key={m} className="flex items-center gap-2 text-sm">
                            <input type="radio" name="when" checked={mode === m} onChange={() => setMode(m)} />
                            {label}
                        </label>
                    ))}
                </fieldset>

                {mode === 'later' && (
                    <div className="grid gap-2">
                        <Label htmlFor="when">Fecha y hora de Colombia</Label>
                        <Input id="when" type="datetime-local" value={when} onChange={(e) => setWhen(e.target.value)} />
                    </div>
                )}

                {mode === 'event' && (
                    <div className="grid gap-3 rounded-lg border p-3">
                        <div className="grid grid-cols-[5rem_1fr] gap-2">
                            <div className="grid gap-2">
                                <Label htmlFor="anchor-days">Días</Label>
                                <Input
                                    id="anchor-days"
                                    type="number"
                                    min={0}
                                    max={365}
                                    value={Math.abs(anchor.dias)}
                                    onChange={(e) => {
                                        const n = Math.min(365, Math.abs(Math.trunc(Number(e.target.value) || 0)));
                                        setAnchor({ ...anchor, dias: anchor.dias > 0 ? n : -n || 0 });
                                    }}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="anchor-side">Antes o después</Label>
                                <select
                                    id="anchor-side"
                                    className={selectClass}
                                    value={anchor.dias > 0 ? 'after' : 'before'}
                                    onChange={(e) =>
                                        setAnchor({ ...anchor, dias: (e.target.value === 'after' ? 1 : -1) * Math.max(1, Math.abs(anchor.dias)) })
                                    }
                                >
                                    <option value="before">días antes de</option>
                                    <option value="after">días después de</option>
                                </select>
                            </div>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="anchor-what">¿De qué?</Label>
                            <select
                                id="anchor-what"
                                className={selectClass}
                                value={anchor.tipo === 'actividad' ? String(anchor.actividad) : anchor.tipo}
                                onChange={(e) => {
                                    const v = e.target.value;
                                    setAnchor(
                                        v === 'inicio' || v === 'fin'
                                            ? { ...anchor, tipo: v, anio: fair?.year ?? null, actividad: null }
                                            : { ...anchor, tipo: 'actividad', actividad: Number(v), anio: null },
                                    );
                                }}
                            >
                                {fair && (
                                    <>
                                        <option value="inicio">
                                            Inicio de la feria {fair.year} ({day(fair.start)})
                                        </option>
                                        <option value="fin">
                                            Cierre de la feria {fair.year} ({day(fair.end)})
                                        </option>
                                    </>
                                )}
                                {upcoming.length > 0 && (
                                    <optgroup label="Actividades">
                                        {upcoming.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.name} ({day(a.date)})
                                            </option>
                                        ))}
                                    </optgroup>
                                )}
                            </select>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="anchor-time">Hora de Colombia</Label>
                            <Input
                                id="anchor-time"
                                type="time"
                                value={anchor.hora}
                                onChange={(e) => setAnchor({ ...anchor, hora: e.target.value })}
                            />
                        </div>
                        <p className={`text-xs ${past ? 'text-destructive' : 'text-muted-foreground'}`}>
                            {!anchorDate
                                ? 'Esa feria o actividad aún no tiene fecha.'
                                : past
                                  ? `Ese día ya pasó (${day(anchorDate)} de ${anchorDate.slice(0, 4)}).`
                                  : `Sale el ${day(anchorDate)} de ${anchorDate.slice(0, 4)}. Si cambia la fecha del evento, el envío se mueve solo.`}
                        </p>
                    </div>
                )}

                {mode === 'levels' && (
                    <div className="grid gap-3 rounded-lg border p-3">
                        <p className="text-muted-foreground text-xs">
                            Crea una campaña programada por nivel, con este mismo correo. Quien ha ido a más ferias la recibe primero; nadie la recibe
                            dos veces. Reemplaza el filtro «Número de ferias» del público.
                        </p>
                        <div className="grid gap-3 sm:grid-cols-[1fr_8rem]">
                            <div className="grid min-w-0 gap-2">
                                <Label htmlFor="levels-start">Primer envío, hora de Colombia</Label>
                                <Input id="levels-start" type="datetime-local" value={when} onChange={(e) => setWhen(e.target.value)} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="levels-gap">Días entre niveles</Label>
                                <Input
                                    id="levels-gap"
                                    type="number"
                                    min={1}
                                    max={30}
                                    value={gap}
                                    onChange={(e) => setGap(Math.min(30, Math.max(1, Math.trunc(Number(e.target.value) || 1))))}
                                />
                            </div>
                        </div>
                        <ol className="grid gap-1 text-sm">
                            {Array.from({ length: Math.max(2, options.heldYears.length) + 1 }, (_, i) => i)
                                .reverse()
                                .map((level) => {
                                    const position = levels.indexOf(level);
                                    const max = position > 0 ? levels[position - 1] - 1 : null;
                                    return (
                                        <li key={level} className="flex items-center gap-2">
                                            <Checkbox
                                                id={`level-${level}`}
                                                checked={position >= 0}
                                                onCheckedChange={(on) =>
                                                    setLevels(
                                                        on === true ? [...levels, level].sort((a, b) => b - a) : levels.filter((l) => l !== level),
                                                    )
                                                }
                                            />
                                            <Label htmlFor={`level-${level}`} className="flex-1 cursor-pointer font-normal">
                                                {position < 0
                                                    ? level === 0
                                                        ? 'Nunca han ido (no reciben)'
                                                        : `${level} ${level === 1 ? 'feria' : 'ferias'} (sin su propio envío)`
                                                    : max === null
                                                      ? `${level} o más ferias`
                                                      : max === 0
                                                        ? 'Nunca han ido'
                                                        : level === max
                                                          ? `${level} ${level === 1 ? 'feria' : 'ferias'}`
                                                          : `De ${level} a ${max} ferias`}
                                            </Label>
                                            {position >= 0 && when && (
                                                <span className="text-muted-foreground text-xs">
                                                    {day(addDays(when.slice(0, 10), position * gap))}
                                                </span>
                                            )}
                                        </li>
                                    );
                                })}
                        </ol>
                    </div>
                )}

                <div className="grid gap-3">
                    <div className="flex items-start gap-2">
                        <Checkbox id="business-hours" checked={businessHours} onCheckedChange={(on) => setBusinessHours(on === true)} />
                        <Label htmlFor="business-hours" className="grid cursor-pointer gap-1 font-normal">
                            Enviar solo en el horario permitido para publicidad
                            <span className="text-muted-foreground text-xs">Ley 2300 de 2023: {allowedHours}. Fuera de ese horario, espera.</span>
                        </Label>
                    </div>
                    {canStayOpen && (
                        <div className="flex items-start gap-2">
                            <Checkbox id="stay-open" checked={stayOpen} onCheckedChange={(on) => setStayOpen(on === true)} />
                            <div className="grid flex-1 gap-2">
                                <Label htmlFor="stay-open" className="grid cursor-pointer gap-1 font-normal">
                                    Dejarla abierta
                                    <span className="text-muted-foreground text-xs">
                                        Quien empiece a cumplir los filtros también la recibe, una sola vez. Sirve para bienvenidas y recordatorios de
                                        pago.
                                    </span>
                                </Label>
                                {stayOpen && (
                                    <div className="flex items-center gap-2">
                                        <Label htmlFor="until" className="font-normal">
                                            Hasta el
                                        </Label>
                                        <Input
                                            id="until"
                                            type="date"
                                            className="w-auto"
                                            min={today()}
                                            value={until}
                                            onChange={(e) => setUntil(e.target.value)}
                                        />
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                </div>

                {error && <InputError message={error} />}
                {preview ? (
                    <div className="bg-muted/40 grid gap-2 rounded-lg p-3 text-sm">
                        <p>
                            {waits ? 'Hoy llegaría' : 'Llegará'} a <strong className="tabular-nums">{number.format(preview.count)}</strong>{' '}
                            {preview.count === 1 ? 'persona' : 'personas'}
                            {sender.from && (
                                <>
                                    {' '}
                                    desde <span className="font-medium">{sender.from}</span>
                                </>
                            )}
                            .{waits && ' La lista se arma con los filtros cuando empiece el envío.'}
                        </p>
                        <ul className="text-muted-foreground list-disc pl-5">
                            {preview.summary.map((s) => (
                                <li key={s}>{s}</li>
                            ))}
                        </ul>
                        <p className="text-muted-foreground">
                            Salen hasta {number.format(sender.hourly)} por hora{sender.daily ? ` y ${number.format(sender.daily)} por día` : ''}.
                            {mode !== 'levels' &&
                                preview.finishes_at &&
                                ` Si no hay otra campaña en curso, terminaría hacia el ${dateTime.format(new Date(preview.finishes_at))}`}
                        </p>
                    </div>
                ) : (
                    !error && <LoaderCircle className="h-5 w-5 animate-spin" aria-label="Contando" />
                )}

                <DialogFooter>
                    <Button type="button" disabled={invalid} onClick={confirm}>
                        {mode === 'now' ? <Send aria-hidden /> : <CalendarClock aria-hidden />}
                        {mode === 'now'
                            ? preview?.count === 0 && waits
                                ? 'Dejar abierta'
                                : `Enviar a ${preview ? number.format(preview.count) : '…'}`
                            : mode === 'levels'
                              ? `Programar ${levels.length} envíos`
                              : 'Programar'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
