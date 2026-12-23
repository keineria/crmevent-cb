import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { dateTime, number } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { CircleCheck, CircleX, DatabaseBackup, Download, LoaderCircle, Lock } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';

interface Backup {
    name: string;
    size: number;
    created_at: string;
}

interface PageProps {
    backups: Backup[];
    status: { running: boolean; ok: boolean | null; at: string | null; error: string | null; stale: boolean };
    keepDays: number;
    unlocked: boolean;
    flash: { success?: string | null; error?: string | null };
    [key: string]: unknown;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Copias de seguridad', href: '/settings/backups' }];

const size = (bytes: number) =>
    bytes < 1024 * 1024 ? `${number.format(Math.max(1, Math.round(bytes / 1024)))} KB` : `${number.format(Math.round(bytes / 1024 / 102.4) / 10)} MB`;

function Unlock() {
    const form = useForm({ password: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.post(route('backups.unlock'), { preserveScroll: true, onFinish: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="bg-muted/30 space-y-3 rounded-xl border p-4">
            <div className="grid gap-2">
                <Label htmlFor="backup-password">Confirma tu contraseña para descargar</Label>
                <div className="flex gap-2">
                    <Input
                        id="backup-password"
                        type="password"
                        required
                        autoComplete="current-password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                    />
                    <Button type="submit" variant="outline" disabled={form.processing}>
                        <Lock aria-hidden />
                        Confirmar
                    </Button>
                </div>
                <InputError message={form.errors.password} />
                <p className="text-muted-foreground text-xs">Cada copia trae los datos personales de todos los inscritos.</p>
            </div>
        </form>
    );
}

export default function Backups() {
    const { backups, status, keepDays, unlocked, flash } = usePage<PageProps>().props;
    const [waiting, setWaiting] = useState(false);
    const busy = status.running || waiting;

    // While a copy is being made, look for it every few seconds. Stop after two minutes if the queue never picked it up.
    useEffect(() => {
        if (!busy) return;
        const timer = setInterval(() => router.reload({ only: ['backups', 'status'] }), 3000);
        const limit = setTimeout(() => setWaiting(false), 120_000);
        return () => {
            clearInterval(timer);
            clearTimeout(limit);
        };
    }, [busy]);

    // Any new result (good or bad) ends the wait.
    const [asked, setAsked] = useState<string | null>(null);
    useEffect(() => {
        if (waiting && !status.running && status.at !== asked) setWaiting(false);
    }, [waiting, status.running, status.at, asked]);

    const create = () => {
        setAsked(status.at);
        router.post(route('backups.store'), {}, { preserveScroll: true, onSuccess: () => setWaiting(true) });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Copias de seguridad" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="Copias de seguridad"
                        description={`Cada noche a las 3:15 se guarda la base de datos y los archivos subidos. Se conservan las de los últimos ${keepDays} días.`}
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
                    {status.ok === false && !busy && (
                        <Alert variant="destructive">
                            <CircleX className="h-4 w-4" aria-hidden />
                            <AlertDescription>
                                La última copia falló{status.at && ` el ${dateTime.format(new Date(status.at))}`}. {status.error}
                            </AlertDescription>
                        </Alert>
                    )}
                    {status.ok !== false && status.stale && backups.length > 0 && !busy && (
                        <Alert variant="destructive">
                            <CircleX className="h-4 w-4" aria-hidden />
                            <AlertDescription>
                                Hace más de un día que no se guarda una copia. Haz una ahora y avisa al soporte del servidor.
                            </AlertDescription>
                        </Alert>
                    )}

                    <Button onClick={create} disabled={busy}>
                        {busy ? <LoaderCircle className="animate-spin" aria-hidden /> : <DatabaseBackup aria-hidden />}
                        {busy ? 'Haciendo la copia…' : 'Hacer una copia ahora'}
                    </Button>

                    {backups.length > 0 && !unlocked && <Unlock />}

                    {backups.length === 0 ? (
                        <p className="text-muted-foreground rounded-xl border border-dashed p-6 text-center text-sm">
                            Todavía no hay copias. La primera se hace esta noche, o puedes hacerla ahora.
                        </p>
                    ) : (
                        <ul className="divide-y rounded-xl border">
                            {backups.map((b) => (
                                <li key={b.name} className="flex items-center gap-3 px-4 py-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">{dateTime.format(new Date(b.created_at))}</p>
                                        <p className="text-muted-foreground text-xs">{size(b.size)}</p>
                                    </div>
                                    {unlocked && (
                                        <Button size="sm" variant="outline" asChild>
                                            <a href={route('backups.download', b.name)}>
                                                <Download aria-hidden />
                                                Descargar
                                            </a>
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}

                    <p className="text-muted-foreground text-sm">
                        Estas copias viven en el mismo servidor que el CRM. Descarga una de vez en cuando y guárdala en otro lugar, por si el servidor
                        se daña.
                    </p>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
