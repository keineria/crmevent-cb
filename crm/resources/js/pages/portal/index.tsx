import InputError from '@/components/input-error';
import LoginLogo from '@/components/login-logo';
import { LangContext, usePortal } from '@/components/portal/context';
import Landscape from '@/components/portal/landscape';
import Registered, { type Person } from '@/components/portal/registered';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PORTAL_TEXTS, type Lang } from '@/lib/portal-texts';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Languages, LoaderCircle, Search } from 'lucide-react';
import { FormEventHandler, useEffect, useRef } from 'react';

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

export default function Portal({ lang, people, challenge, helpEmail }: Props) {
    const { flash } = usePage<Flash>().props;
    const t = PORTAL_TEXTS[lang];
    const other = lang === 'es' ? 'en' : 'es';

    return (
        <LangContext.Provider value={lang}>
            <div className="bg-background min-h-svh">
                <Head title={t.title} />
                <header className="border-b">
                    <div className="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-3">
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
                                    <Search className="size-4" aria-hidden />
                                    <span className="sr-only sm:not-sr-only">{t.other}</span>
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

                <main className="mx-auto max-w-4xl space-y-4 px-4 py-6">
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
        post('/inscritos/consultar', { preserveScroll: true, onFinish: () => setData('human', '') });
    };

    return (
        <section className="bg-card mx-auto max-w-md overflow-hidden rounded-2xl border shadow-xs sm:mt-6">
            <div className="bg-secondary">
                <Landscape className="h-36" />
            </div>
            <div className="space-y-1.5 px-5 pt-5">
                <h1 className="text-2xl font-bold tracking-tight text-balance">{t.lookup.title}</h1>
                <p className="text-muted-foreground text-sm">{t.lookup.intro}</p>
            </div>
            <form onSubmit={submit} className="space-y-4 p-5">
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

                <Button
                    type="submit"
                    size="lg"
                    className="bg-cta text-cta-foreground hover:bg-cta/85 w-full text-base font-semibold"
                    disabled={processing || (challenge.type === 'turnstile' && !data.human)}
                >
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
