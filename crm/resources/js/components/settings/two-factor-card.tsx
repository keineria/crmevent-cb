import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime } from '@/lib/format';
import { router, useForm, usePage } from '@inertiajs/react';
import { CircleCheck, CircleX, Copy, Download, LoaderCircle, ShieldAlert, ShieldCheck } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

export interface TwoFactorProps {
    enabled: boolean;
    since: string | null;
    codes_left: number;
    setup: { qr: string; secret: string } | null;
}

interface PageProps {
    twoFactor: TwoFactorProps;
    recoveryCodes: string[] | null;
    flash: { success?: string | null; error?: string | null };
    [key: string]: unknown;
}

/** Asks for the password before anything that weakens or changes the account's protection. */
function PasswordStep({
    label,
    action,
    method = 'post',
    destructive = false,
    onCancel,
}: {
    label: string;
    action: string;
    method?: 'post' | 'delete';
    destructive?: boolean;
    onCancel?: () => void;
}) {
    const form = useForm({ password: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.submit(method, action, { preserveScroll: true, onSuccess: onCancel, onFinish: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="space-y-3">
            <div className="grid gap-2">
                <Label htmlFor="two-factor-password">Tu contraseña</Label>
                <Input
                    id="two-factor-password"
                    type="password"
                    required
                    autoComplete="current-password"
                    value={form.data.password}
                    onChange={(e) => form.setData('password', e.target.value)}
                />
                <InputError message={form.errors.password} />
            </div>
            <div className="flex flex-wrap gap-2">
                <Button type="submit" variant={destructive ? 'destructive' : 'default'} disabled={form.processing}>
                    {form.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                    {label}
                </Button>
                {onCancel && (
                    <Button type="button" variant="ghost" onClick={onCancel}>
                        Cancelar
                    </Button>
                )}
            </div>
        </form>
    );
}

function Setup({ setup }: { setup: { qr: string; secret: string } }) {
    const form = useForm({ code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.post(route('two-factor.confirm'), { preserveScroll: true, onError: () => form.reset() });
    };

    return (
        <ol className="space-y-6 text-sm">
            <li>
                <p className="font-medium">1. Instala una aplicación de códigos en tu celular</p>
                <p className="text-muted-foreground">
                    Sirve Google Authenticator, Microsoft Authenticator o la app Contraseñas del iPhone. Si ya tienes una, usa esa.
                </p>
            </li>
            <li>
                <p className="font-medium">2. Escanea este código desde la aplicación</p>
                <img src={setup.qr} alt="Código QR para la aplicación de códigos" className="my-3 size-48 rounded-lg border bg-white p-2" />
                <p className="text-muted-foreground">Si no puedes escanearlo, escribe esta clave:</p>
                <p className="font-mono text-xs break-all select-all">{setup.secret.match(/.{1,4}/g)?.join(' ')}</p>
            </li>
            <li>
                <form onSubmit={submit} className="space-y-3">
                    <Label htmlFor="two-factor-code" className="font-medium">
                        3. Escribe los 6 números que muestra la aplicación
                    </Label>
                    <Input
                        id="two-factor-code"
                        required
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={7}
                        placeholder="123456"
                        className="max-w-40 font-mono tracking-widest"
                        value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value)}
                    />
                    <InputError message={form.errors.code} />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                            Activar
                        </Button>
                        <Button type="button" variant="ghost" onClick={() => router.delete(route('two-factor.destroy'), { preserveScroll: true })}>
                            Cancelar
                        </Button>
                    </div>
                </form>
            </li>
        </ol>
    );
}

function RecoveryCodes({ codes }: { codes: string[] }) {
    const [copied, setCopied] = useState(false);
    const text = `Códigos de recuperación del CRM\nCada código sirve una sola vez.\n\n${codes.join('\n')}\n`;

    return (
        <div className="space-y-3 rounded-xl border border-amber-500/50 bg-amber-500/10 p-4">
            <p className="text-sm font-medium">Guarda estos códigos ahora. No los volverás a ver.</p>
            <p className="text-sm">Si pierdes el celular, uno de ellos te deja entrar. Guárdalos en un lugar distinto al celular.</p>
            <ul className="grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-sm">
                {codes.map((c) => (
                    <li key={c}>{c}</li>
                ))}
            </ul>
            <div className="flex flex-wrap gap-2">
                <Button type="button" size="sm" variant="outline" onClick={() => navigator.clipboard.writeText(text).then(() => setCopied(true))}>
                    <Copy aria-hidden />
                    {copied ? 'Copiados' : 'Copiar'}
                </Button>
                <Button size="sm" variant="outline" asChild>
                    <a href={`data:text/plain;charset=utf-8,${encodeURIComponent(text)}`} download="codigos-recuperacion-crm.txt">
                        <Download aria-hidden />
                        Descargar
                    </a>
                </Button>
            </div>
        </div>
    );
}

export default function TwoFactorCard() {
    const { twoFactor, recoveryCodes, flash } = usePage<PageProps>().props;
    const [step, setStep] = useState<'start' | 'codes' | 'off' | null>(null);

    return (
        <div className="space-y-6">
            <HeadingSmall
                title="Verificación en dos pasos"
                description="Además de la contraseña, pide un código de tu celular. Así nadie entra aunque conozca tu contraseña."
            />

            {flash.success && (
                <Alert role="status">
                    <CircleCheck className="h-4 w-4" aria-hidden />
                    <AlertDescription>{flash.success}</AlertDescription>
                </Alert>
            )}
            {flash.error && (
                <Alert variant="destructive">
                    <CircleX className="h-4 w-4" aria-hidden />
                    <AlertDescription>{flash.error}</AlertDescription>
                </Alert>
            )}

            {recoveryCodes && <RecoveryCodes codes={recoveryCodes} />}

            {twoFactor.enabled ? (
                <div className="space-y-4">
                    <p className="flex flex-wrap items-center gap-2 text-sm">
                        <Badge>
                            <ShieldCheck className="size-3.5" aria-hidden />
                            Activa
                        </Badge>
                        {twoFactor.since && <span className="text-muted-foreground">desde el {dateTime.format(new Date(twoFactor.since))}</span>}
                    </p>
                    <p className={twoFactor.codes_left < 3 ? 'text-destructive text-sm' : 'text-muted-foreground text-sm'}>
                        Te quedan {twoFactor.codes_left} códigos de recuperación.
                    </p>
                    {step === 'codes' && (
                        <PasswordStep label="Generar códigos nuevos" action={route('two-factor.codes')} onCancel={() => setStep(null)} />
                    )}
                    {step === 'off' && (
                        <PasswordStep
                            label="Apagar la verificación"
                            action={route('two-factor.destroy')}
                            method="delete"
                            destructive
                            onCancel={() => setStep(null)}
                        />
                    )}
                    {!step && (
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" onClick={() => setStep('codes')}>
                                Códigos de recuperación nuevos
                            </Button>
                            <Button variant="ghost" onClick={() => setStep('off')}>
                                Apagar
                            </Button>
                        </div>
                    )}
                </div>
            ) : twoFactor.setup ? (
                <Setup setup={twoFactor.setup} />
            ) : (
                <div className="space-y-4">
                    <Badge variant="outline">
                        <ShieldAlert className="size-3.5" aria-hidden />
                        Apagada
                    </Badge>
                    {step === 'start' ? (
                        <PasswordStep label="Continuar" action={route('two-factor.start')} onCancel={() => setStep(null)} />
                    ) : (
                        <div>
                            <Button onClick={() => setStep('start')}>Activar verificación en dos pasos</Button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
