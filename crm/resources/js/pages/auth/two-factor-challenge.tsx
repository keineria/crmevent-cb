import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler, useRef, useState } from 'react';

export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('two-factor.challenge'), {
            onError: () => {
                reset('code');
                input.current?.focus();
            },
        });
    };

    const swap = () => {
        setRecovery(!recovery);
        reset('code');
        clearErrors();
        input.current?.focus();
    };

    return (
        <AuthLayout
            title="Verificación en dos pasos"
            description={
                recovery
                    ? 'Escribe uno de los códigos de recuperación que guardaste. Cada uno sirve una sola vez.'
                    : 'Abre la aplicación de códigos de tu celular y escribe los 6 números del CRM.'
            }
        >
            <Head title="Verificación en dos pasos" />

            <form className="space-y-6" onSubmit={submit}>
                <div className="grid gap-2">
                    <Label htmlFor="code">{recovery ? 'Código de recuperación' : 'Código'}</Label>
                    <Input
                        key={recovery ? 'recovery' : 'app'}
                        id="code"
                        ref={input}
                        required
                        autoFocus
                        autoComplete="one-time-code"
                        inputMode={recovery ? 'text' : 'numeric'}
                        maxLength={recovery ? 20 : 7}
                        placeholder={recovery ? 'abcde-12345' : '123456'}
                        className="h-12 text-center font-mono text-lg tracking-widest"
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                    />
                    <InputError message={errors.code} />
                </div>

                <Button type="submit" className="w-full" disabled={processing}>
                    {processing && <LoaderCircle className="animate-spin" aria-hidden />}
                    Entrar
                </Button>

                <div className="flex flex-col items-center gap-3 text-sm">
                    <button type="button" onClick={swap} className="underline underline-offset-4">
                        {recovery ? 'Usar el código de la aplicación' : 'No tengo el celular, usar un código de recuperación'}
                    </button>
                    <TextLink href={route('login')}>Volver a ingresar</TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
