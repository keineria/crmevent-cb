import InputError from '@/components/input-error';
import LoginLogo from '@/components/login-logo';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PORTAL_TEXTS, portalDates, type Lang } from '@/lib/portal-texts';
import { cn } from '@/lib/utils';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { CalendarDays, CalendarPlus, Download, Languages, ListChecks, LoaderCircle, Search } from 'lucide-react';
import { createContext, FormEventHandler, useContext, useEffect, useMemo, useRef, useState } from 'react';

interface PortalActivity {
    id: number;
    name: string | null;
    type: string | null;
    date: string | null;
    start_time: string | null;
    checked_in: boolean;
    google_calendar: string | null;
}

interface Person {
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

type Challenge = { type: 'turnstile'; site_key: string } | { type: 'sum'; question: string };

interface Props {
    lang: Lang;
    people: Person[];
    challenge: Challenge | null;
    helpEmail: string | null;
}

interface Flash {
    [key: string]: unknown;
    flash: { success?: string | null; error?: string | null };
}

declare global {
    interface Window {
        turnstile?: {
            render: (
                el: HTMLElement,
                options: { sitekey: string; language?: string; callback: (token: string) => void; 'expired-callback'?: () => void },
            ) => string;
            remove: (id: string) => void;
        };
    }
}

const TYPE_DOT: Record<string, string> = { conference: 'bg-primary', birding: 'bg-cta', workshop: 'bg-success', other: 'bg-muted-foreground' };

function utcDate(value: string): Date {
    const [y, m, d] = value.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, d));
}

const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

const LangContext = createContext<Lang>('es');

function usePortal() {
    const lang = useContext(LangContext);
    return useMemo(() => ({ lang, t: PORTAL_TEXTS[lang], dates: portalDates(lang) }), [lang]);
}

export default function Portal({ lang, people, challenge, helpEmail }: Props) {
    const { flash } = usePage<Flash>().props;
    const t = PORTAL_TEXTS[lang];
    const other = lang === 'es' ? 'en' : 'es';

    return (
        <LangContext.Provider value={lang}>
            <div className="bg-background min-h-svh">
                <Head title={t.title} />
                <header className="border-b">
                    <div className="mx-auto flex max-w-3xl items-center justify-between gap-3 px-4 py-3">
                        <div className="flex items-center gap-2">
                            <LoginLogo className="size-7" imageClassName="h-9 max-w-[160px]" />
                            <div className="leading-tight">
                                <p className="font-semibold">Colombia Birdfair</p>
                                <p className="text-muted-foreground text-xs">{t.title}</p>
                            </div>
                        </div>
                        <div className="flex items-center gap-1">
                            {people.length > 0 && (
                                <Button variant="ghost" size="sm" onClick={() => router.post('/inscritos/salir')}>
                                    <Search className="size-4" /> {t.other}
                                </Button>
                            )}
                            <Button variant="outline" size="sm" asChild>
                                <a href={`/inscritos?idioma=${other}`} lang={other} hrefLang={other}>
                                    <Languages className="size-4" aria-hidden />
                                    <span className="sr-only sm:not-sr-only">{t.switchTo}</span>
                                    <span className="uppercase sm:hidden" aria-hidden>
                                        {other}
                                    </span>
                                </a>
                            </Button>
                        </div>
                    </div>
                </header>

                <main className="mx-auto max-w-3xl space-y-4 px-4 py-6">
                    {flash.error && (
                        <Alert variant="destructive">
                            <AlertDescription>{flash.error}</AlertDescription>
                        </Alert>
                    )}

                    {people.length > 0 ? <Registered people={people} helpEmail={helpEmail} /> : challenge && <Lookup challenge={challenge} />}
                </main>
            </div>
        </LangContext.Provider>
    );
}

function Lookup({ challenge }: { challenge: Challenge }) {
    const { t } = usePortal();
    const { data, setData, post, processing, errors } = useForm({ document: '', human: '', website: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/inscritos/consultar', { preserveScroll: true, onError: () => setData('human', '') });
    };

    return (
        <section className="mx-auto max-w-sm space-y-6 pt-6">
            <div className="space-y-2 text-center">
                <h1 className="text-2xl font-semibold">{t.lookup.title}</h1>
                <p className="text-muted-foreground text-sm">{t.lookup.intro}</p>
            </div>
            <form onSubmit={submit} className="space-y-4">
                <div className="space-y-2">
                    <Label htmlFor="document">{t.lookup.document}</Label>
                    <Input
                        id="document"
                        inputMode="text"
                        autoComplete="off"
                        required
                        value={data.document}
                        onChange={(e) => setData('document', e.target.value)}
                        placeholder={t.lookup.placeholder}
                    />
                    <InputError message={errors.document} />
                </div>

                {/* Honeypot: hidden from people, filled by bots. */}
                <input
                    type="text"
                    name="website"
                    tabIndex={-1}
                    autoComplete="off"
                    className="hidden"
                    aria-hidden="true"
                    value={data.website}
                    onChange={(e) => setData('website', e.target.value)}
                />

                {challenge.type === 'turnstile' ? (
                    <Turnstile siteKey={challenge.site_key} onToken={(t) => setData('human', t)} />
                ) : (
                    <div className="space-y-2">
                        <Label htmlFor="human">{challenge.question}</Label>
                        <Input
                            id="human"
                            inputMode="numeric"
                            autoComplete="off"
                            required
                            value={data.human}
                            onChange={(e) => setData('human', e.target.value)}
                        />
                    </div>
                )}
                <InputError message={errors.human} />

                <Button type="submit" className="w-full" disabled={processing || !data.human}>
                    {processing ? <LoaderCircle className="size-4 animate-spin" /> : <Search className="size-4" />}
                    {t.lookup.submit}
                </Button>
            </form>
        </section>
    );
}

function Turnstile({ siteKey, onToken }: { siteKey: string; onToken: (token: string) => void }) {
    const { lang } = usePortal();
    const box = useRef<HTMLDivElement>(null);
    const callback = useRef(onToken);
    callback.current = onToken;

    useEffect(() => {
        let id: string | undefined;
        const mount = () => {
            if (box.current && window.turnstile && !id) {
                id = window.turnstile.render(box.current, {
                    sitekey: siteKey,
                    language: lang,
                    callback: (t) => callback.current(t),
                    'expired-callback': () => callback.current(''),
                });
            }
        };

        let script = document.querySelector<HTMLScriptElement>('script[data-turnstile]');
        if (!script) {
            script = document.createElement('script');
            script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
            script.async = true;
            script.dataset.turnstile = '1';
            document.head.appendChild(script);
        }
        script.addEventListener('load', mount);
        mount();

        return () => {
            script?.removeEventListener('load', mount);
            if (id) window.turnstile?.remove(id);
        };
    }, [siteKey, lang]);

    return <div ref={box} className="flex justify-center" />;
}

function Registered({ people, helpEmail }: { people: Person[]; helpEmail: string | null }) {
    const { t } = usePortal();
    const [key, setKey] = useState(people[0].key);
    const person = people.find((p) => p.key === key) ?? people[0];

    return (
        <div className="space-y-4">
            {people.length > 1 && (
                <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label={t.people}>
                    {people.map((p) => (
                        <Button
                            key={p.key}
                            role="tab"
                            aria-selected={p.key === person.key}
                            variant={p.key === person.key ? 'default' : 'outline'}
                            size="sm"
                            className="shrink-0"
                            onClick={() => setKey(p.key)}
                        >
                            {p.name}
                        </Button>
                    ))}
                </div>
            )}

            <Tabs defaultValue="inscripcion">
                <TabsList className="grid w-full grid-cols-2">
                    <TabsTrigger value="inscripcion">
                        <ListChecks className="mr-1.5 size-4" /> {t.tabs.registration}
                    </TabsTrigger>
                    <TabsTrigger value="calendario">
                        <CalendarDays className="mr-1.5 size-4" /> {t.tabs.calendar}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="inscripcion" className="mt-4">
                    <Registration person={person} helpEmail={helpEmail} />
                </TabsContent>
                <TabsContent value="calendario" className="mt-4">
                    <Calendar key={person.key} person={person} />
                </TabsContent>
            </Tabs>
        </div>
    );
}

function Registration({ person, helpEmail }: { person: Person; helpEmail: string | null }) {
    const { t, dates } = usePortal();
    const details: [string, string | null][] = [
        [t.details.document, person.document],
        [t.details.entity, person.entity],
        [t.details.shirt, person.shirt_size],
        [t.details.meal, person.meal_type ? (t.meals[person.meal_type] ?? person.meal_type) : null],
        [person.orders.length === 1 ? t.details.order : t.details.orders, person.orders.map((o) => `#${o}`).join(', ')],
    ];

    return (
        <div className="space-y-4">
            <section className="rounded-xl border px-4 py-4">
                <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{t.paid}</p>
                <h1 className="text-xl font-semibold">{person.name}</h1>
                <dl className="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    {details
                        .filter(([, v]) => v)
                        .map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-muted-foreground text-xs">{label}</dt>
                                <dd className="break-words">{value}</dd>
                            </div>
                        ))}
                </dl>
                <p className="text-muted-foreground mt-3 text-sm">
                    {person.qr_sent && person.email ? t.qrSent(person.email) : person.email ? t.qrSoon(person.email) : t.noEmail}
                </p>
            </section>

            <section className="rounded-xl border">
                <h2 className="border-b px-4 py-3 font-semibold">{t.mine}</h2>
                {person.activities.length === 0 ? (
                    <p className="text-muted-foreground px-4 py-6 text-sm">{t.noActivities}</p>
                ) : (
                    <ul className="divide-y">
                        {person.activities.map((a) => (
                            <li key={a.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <div className="min-w-0">
                                    <p className="font-medium">{a.name}</p>
                                    <p className="text-muted-foreground text-sm">
                                        {[t.types[a.type ?? ''] ?? a.type, a.date ? dates.short.format(utcDate(a.date)) : null, a.start_time]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                {a.checked_in && (
                                    <Badge className="bg-success/15 text-success border-success/30" variant="outline">
                                        {t.arrived}
                                    </Badge>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                <p className="text-muted-foreground border-t px-4 py-3 text-xs">
                    {t.wrong}{' '}
                    {helpEmail ? (
                        <>
                            {t.writeTo}{' '}
                            <a className="text-primary underline" href={`mailto:${helpEmail}`}>
                                {helpEmail}
                            </a>
                            .
                        </>
                    ) : (
                        t.contactTeam
                    )}
                </p>
            </section>
        </div>
    );
}

function Calendar({ person }: { person: Person }) {
    const { t, dates } = usePortal();
    const days = person.days;
    const [selected, setSelected] = useState(() => (days.includes(today) ? today : (days[0] ?? null)));
    const items = useMemo(() => person.activities.filter((a) => a.date === selected), [person, selected]);

    if (!days.length || !selected) {
        return <p className="text-muted-foreground rounded-xl border px-4 py-6 text-sm">{t.noDated}</p>;
    }

    return (
        <section className="space-y-4">
            <AddToCalendar calendar={person.calendar} />

            <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label={t.days}>
                {days.map((d) => {
                    const has = person.activities.some((a) => a.date === d);
                    const active = d === selected;
                    return (
                        <button
                            key={d}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            aria-label={dates.long.format(utcDate(d))}
                            onClick={() => setSelected(d)}
                            className={cn(
                                'flex min-w-14 shrink-0 flex-col items-center rounded-xl border px-3 py-2 transition-colors',
                                active ? 'bg-primary text-primary-foreground border-primary' : 'hover:bg-muted/50',
                                !has && !active && 'text-muted-foreground',
                            )}
                        >
                            <span className="text-[11px] font-medium uppercase">{dates.weekday.format(utcDate(d)).replace('.', '')}</span>
                            <span className="text-lg leading-tight font-bold">{utcDate(d).getUTCDate()}</span>
                            <span
                                className={cn(
                                    'mt-0.5 size-1.5 rounded-full',
                                    has ? (active ? 'bg-primary-foreground' : 'bg-primary') : 'bg-transparent',
                                )}
                            />
                        </button>
                    );
                })}
            </div>

            <h2 className="font-semibold first-letter:uppercase">{dates.long.format(utcDate(selected))}</h2>

            {items.length === 0 ? (
                <p className="text-muted-foreground rounded-xl border px-4 py-6 text-sm">{t.noneThisDay}</p>
            ) : (
                <ol className="space-y-2">
                    {items.map((a) => (
                        <li key={a.id} className="flex items-stretch gap-3 rounded-xl border p-3">
                            <p className="w-16 shrink-0 text-center text-sm font-semibold tabular-nums">{a.start_time ?? t.allDay}</p>
                            <div className="bg-border w-px" />
                            <div className="min-w-0 flex-1">
                                <p className="font-medium">{a.name}</p>
                                <p className="text-muted-foreground flex items-center gap-1.5 text-sm">
                                    <span className={cn('size-2 rounded-full', TYPE_DOT[a.type ?? ''] ?? 'bg-muted-foreground')} />
                                    {t.types[a.type ?? ''] ?? a.type}
                                    {a.checked_in ? ` · ${t.arrived}` : ''}
                                </p>
                            </div>
                            {a.google_calendar && (
                                <Button asChild variant="ghost" size="icon" className="shrink-0 self-center" title={t.add}>
                                    <a href={a.google_calendar} target="_blank" rel="noopener noreferrer" aria-label={t.addOne(a.name ?? t.activity)}>
                                        <CalendarPlus className="size-4" />
                                    </a>
                                </Button>
                            )}
                        </li>
                    ))}
                </ol>
            )}
        </section>
    );
}

function AddToCalendar({ calendar }: { calendar: Person['calendar'] }) {
    const { t } = usePortal();
    return (
        <div className="bg-muted/40 space-y-2 rounded-xl border px-4 py-3">
            <p className="text-sm font-medium">{t.calendarTitle}</p>
            <div className="flex flex-wrap gap-2">
                <Button asChild size="sm">
                    <a href={calendar.google} target="_blank" rel="noopener noreferrer">
                        <CalendarPlus className="size-4" /> Google Calendar
                    </a>
                </Button>
                <Button asChild size="sm" variant="outline">
                    <a href={calendar.ics}>
                        <Download className="size-4" /> {t.ics}
                    </a>
                </Button>
            </div>
            <p className="text-muted-foreground text-xs">{t.calendarNote}</p>
        </div>
    );
}
