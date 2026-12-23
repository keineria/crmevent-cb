import { usePortal } from '@/components/portal/context';
import Landscape from '@/components/portal/landscape';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import {
    Binoculars,
    Building2,
    CalendarPlus,
    CircleCheck,
    IdCard,
    type LucideIcon,
    NotebookPen,
    Presentation,
    QrCode,
    ReceiptText,
    Shirt,
    Users,
    Utensils,
} from 'lucide-react';
import { useState } from 'react';

interface PortalActivity {
    id: number;
    name: string | null;
    type: string | null;
    date: string | null;
    start_time: string | null;
    checked_in: boolean;
    google_calendar: string | null;
}

export interface Person {
    key: string;
    name: string;
    document: string;
    email: string | null;
    entity: string | null;
    shirt_size: string | null;
    meal_type: string | null;
    qr_sent: boolean;
    orders: string[];
    activities: PortalActivity[];
    calendar: { ics: string; google: string };
    days: string[];
}

const TYPE_ICON: Record<string, LucideIcon> = { conference: Presentation, birding: Binoculars, workshop: NotebookPen, other: Users };

function utcDate(value: string): Date {
    const [y, m, d] = value.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, d));
}

/** Date (Y-m-d) and time (H:i) right now in the fair's time zone. */
function bogotaNow() {
    const [date, time] = new Intl.DateTimeFormat('sv-SE', { timeZone: 'America/Bogota', dateStyle: 'short', timeStyle: 'short' })
        .format(new Date())
        .split(' ');
    return { date, time };
}

export default function Registered({ people, helpEmail }: { people: Person[]; helpEmail: string | null }) {
    const { t } = usePortal();
    const [key, setKey] = useState(people[0].key);
    const person = people.find((p) => p.key === key) ?? people[0];

    return (
        <div className="space-y-6">
            {people.length > 1 && (
                <div className="flex flex-wrap gap-2" role="group" aria-label={t.people}>
                    {people.map((p) => (
                        <Button
                            key={p.key}
                            aria-pressed={p.key === person.key}
                            variant="outline"
                            size="sm"
                            className={cn(
                                'h-auto min-h-9 max-w-full py-1.5 whitespace-normal',
                                p.key === person.key && 'border-foreground bg-muted font-semibold',
                            )}
                            onClick={() => setKey(p.key)}
                        >
                            {p.name}
                        </Button>
                    ))}
                </div>
            )}

            <div className="grid items-start gap-8 md:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
                <Ticket person={person} />
                <Agenda person={person} />
            </div>

            <Details person={person} helpEmail={helpEmail} />
        </div>
    );
}

/** Who they are, what comes first and how to get in, with the one highlighted action. */
function Ticket({ person }: { person: Person }) {
    const { t, dates } = usePortal();
    const now = bogotaNow();
    const next = person.activities.find(
        (a) => a.date && !a.checked_in && (a.date > now.date || (a.date === now.date && (a.start_time ?? '24') >= now.time)),
    );
    const daysLeft = next?.date ? Math.round((utcDate(next.date).getTime() - utcDate(now.date).getTime()) / 86_400_000) : 0;

    return (
        <section className="bg-card overflow-hidden rounded-2xl border shadow-xs">
            <div className="bg-secondary">
                <Landscape className="h-28" />
            </div>

            <div className="space-y-5 p-5">
                <div>
                    <h1 className="text-2xl leading-tight font-bold tracking-tight text-balance">{person.name}</h1>
                    <p className="text-muted-foreground mt-1.5 flex items-center gap-1.5 text-sm">
                        <CircleCheck className="size-4" aria-hidden /> {t.paid}
                    </p>
                </div>

                {next?.date && (
                    <div>
                        <p className="text-muted-foreground text-xs">
                            {t.next} · {t.daysLeft(daysLeft)}
                        </p>
                        <p className="mt-1 text-lg leading-snug font-semibold">{next.name}</p>
                        <p className="text-sm">
                            <span className="inline-block first-letter:uppercase">{dates.long.format(utcDate(next.date))}</span>
                            {next.start_time && `, ${dates.time(next.start_time)}`}
                        </p>
                    </div>
                )}

                {person.days.length > 0 && <AddToCalendar calendar={person.calendar} />}
            </div>

            <div className="flex items-start gap-3 border-t border-dashed p-5">
                <QrCode className="size-9 shrink-0" strokeWidth={1.5} aria-hidden />
                <div className="min-w-0">
                    <p className="text-sm font-medium">{t.qrTitle}</p>
                    <p className="text-muted-foreground text-xs leading-relaxed break-words">
                        {person.email ? (person.qr_sent ? t.qrSent(person.email) : t.qrSoon(person.email)) : t.noEmail}
                    </p>
                </div>
            </div>
        </section>
    );
}

/** Phones and Macs open the .ics file in their own calendar app. Other computers get Google Calendar, which updates itself. */
function AddToCalendar({ calendar }: { calendar: Person['calendar'] }) {
    const { t } = usePortal();
    const usesFile = /iPhone|iPad|Macintosh|Android/.test(navigator.userAgent);
    const external = { target: '_blank', rel: 'noopener noreferrer' };

    return (
        <div className="space-y-2">
            <Button asChild size="lg" className="bg-cta text-cta-foreground hover:bg-cta/85 w-full px-4 text-base font-semibold">
                <a href={usesFile ? calendar.ics : calendar.google} {...(usesFile ? {} : external)}>
                    <CalendarPlus aria-hidden /> {t.calendarAdd}
                </a>
            </Button>
            <p className="text-muted-foreground text-center text-xs">
                {usesFile ? t.calendarFile : t.calendarLive}{' '}
                <a
                    href={usesFile ? calendar.google : calendar.ics}
                    {...(usesFile ? external : {})}
                    className="hover:text-foreground inline-block underline underline-offset-2"
                >
                    {usesFile ? t.useGoogle : t.useFile}
                </a>
            </p>
        </div>
    );
}

function Agenda({ person }: { person: Person }) {
    const { t, dates } = usePortal();
    const today = bogotaNow().date;
    const undated = person.activities.filter((a) => !a.date);
    const days = person.days.map((date) => ({ date, items: person.activities.filter((a) => a.date === date) })).filter((d) => d.items.length);

    return (
        <section>
            <h2 className="text-lg font-semibold">{t.mine}</h2>
            {person.activities.length === 0 && <p className="text-muted-foreground mt-2 text-sm">{t.noActivities}</p>}

            <div className="mt-4 space-y-7">
                {days.map(({ date, items }) => (
                    <div key={date} className="grid grid-cols-[3.25rem_minmax(0,1fr)] gap-4">
                        <h3 className="pt-2 text-center">
                            <span className="sr-only">{dates.long.format(utcDate(date))}</span>
                            <span aria-hidden>
                                <span className="text-muted-foreground block text-xs capitalize">
                                    {dates.weekday.format(utcDate(date)).replace('.', '')}
                                </span>
                                <span className="block text-3xl leading-none font-bold tabular-nums">{utcDate(date).getUTCDate()}</span>
                                <span className="text-muted-foreground mt-0.5 block text-xs">
                                    {dates.month.format(utcDate(date)).replace('.', '')}
                                </span>
                            </span>
                            {date === today && <span className="bg-foreground text-background mt-1.5 block rounded-full text-xs">{t.today}</span>}
                        </h3>
                        <ActivityList items={items} />
                    </div>
                ))}

                {undated.length > 0 && (
                    <div className="space-y-2">
                        <h3 className="text-muted-foreground text-xs">{t.undated}</h3>
                        <ActivityList items={undated} />
                    </div>
                )}
            </div>
        </section>
    );
}

function ActivityList({ items }: { items: PortalActivity[] }) {
    const { t, dates } = usePortal();

    return (
        <ol className="bg-card divide-y rounded-2xl border shadow-xs">
            {items.map((a) => {
                const Icon = TYPE_ICON[a.type ?? ''] ?? Users;
                return (
                    <li key={a.id} className="flex items-center gap-3 p-3">
                        <span className="bg-muted flex size-11 shrink-0 items-center justify-center rounded-xl">
                            <Icon className="size-5" strokeWidth={1.75} aria-hidden />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="leading-snug font-semibold">{a.name}</p>
                            <p className="mt-0.5 flex flex-wrap items-baseline gap-x-2 text-sm tabular-nums">
                                {a.start_time ? dates.time(a.start_time) : t.noTime}
                                <span className="text-muted-foreground text-xs">{t.types[a.type ?? ''] ?? a.type}</span>
                            </p>
                            {a.checked_in && (
                                <p className="mt-0.5 flex items-center gap-1 text-xs font-medium">
                                    <CircleCheck className="size-3.5" aria-hidden /> {t.arrived}
                                </p>
                            )}
                        </div>
                        {a.google_calendar && (
                            <Button asChild variant="ghost" size="icon" className="text-muted-foreground shrink-0" title={t.add}>
                                <a href={a.google_calendar} target="_blank" rel="noopener noreferrer" aria-label={t.addOne(a.name ?? t.activity)}>
                                    <CalendarPlus />
                                </a>
                            </Button>
                        )}
                    </li>
                );
            })}
        </ol>
    );
}

/** What they only check once, in small print. */
function Details({ person, helpEmail }: { person: Person; helpEmail: string | null }) {
    const { t } = usePortal();
    const details: [LucideIcon, string, string | null][] = [
        [IdCard, t.details.document, person.document],
        [Building2, t.details.entity, person.entity],
        [Shirt, t.details.shirt, person.shirt_size],
        [Utensils, t.details.meal, person.meal_type ? (t.meals[person.meal_type] ?? person.meal_type) : null],
        [ReceiptText, person.orders.length === 1 ? t.details.order : t.details.orders, person.orders.map((o) => `#${o}`).join(', ')],
    ];

    return (
        <footer className="space-y-4 border-t pt-5 text-xs">
            <h2 className="sr-only">{t.data}</h2>
            <dl className="grid grid-cols-2 gap-x-6 gap-y-3 sm:flex sm:flex-wrap sm:gap-x-10">
                {details
                    .filter(([, , value]) => value)
                    .map(([Icon, label, value]) => (
                        <div key={label} className="flex min-w-0 items-start gap-2">
                            <Icon className="text-muted-foreground mt-0.5 size-4 shrink-0" strokeWidth={1.75} aria-hidden />
                            <div className="min-w-0">
                                <dt className="text-muted-foreground">{label}</dt>
                                <dd className="break-words">{value}</dd>
                            </div>
                        </div>
                    ))}
            </dl>
            <p className="text-muted-foreground">
                {t.wrong}{' '}
                {helpEmail ? (
                    <>
                        {t.writeTo}{' '}
                        <a className="hover:text-foreground underline underline-offset-2" href={`mailto:${helpEmail}`}>
                            {helpEmail}
                        </a>
                        .
                    </>
                ) : (
                    t.contactTeam
                )}
            </p>
        </footer>
    );
}
