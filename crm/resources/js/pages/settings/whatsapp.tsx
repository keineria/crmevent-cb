import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { dateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/react';
import { CircleCheck, CircleX, LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

interface PageProps {
    settings: { has_token: boolean; sender: string | null; template: string | null; verified_at: string | null };
    templateText: string;
    flash: { success?: string | null; error?: string | null };
    [key: string]: unknown;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'WhatsApp', href: '/settings/whatsapp' }];

export default function WhatsAppSettings() {
    const { settings, templateText, flash } = usePage<PageProps>().props;
    const form = useForm({ token: '', sender: settings.sender ?? '', template: settings.template ?? '' });
    const test = useForm({ to: '' });
    const complete = settings.has_token && settings.sender && settings.template;

    const save: FormEventHandler = (e) => {
        e.preventDefault();
        form.put('/settings/whatsapp', { preserveScroll: true, onSuccess: () => form.setData('token', '') });
    };
    const sendTest: FormEventHandler = (e) => {
        e.preventDefault();
        test.post('/settings/whatsapp/test', { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="WhatsApp" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="WhatsApp"
                        description="Cuenta de Zoho CPaaS con la que el CRM avisa a las personas de una salida (Check-in › Salidas › Avisar a esta salida)."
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

                    <p className="flex flex-wrap items-center gap-2 text-sm">
                        <Badge variant={settings.verified_at ? 'default' : 'outline'}>{settings.verified_at ? 'Activo' : 'Sin activar'}</Badge>
                        {settings.verified_at && (
                            <span className="text-muted-foreground">desde el {dateTime.format(new Date(settings.verified_at))}</span>
                        )}
                    </p>

                    <ol className="text-muted-foreground list-decimal space-y-2 pl-5 text-sm">
                        <li>
                            En Zoho CPaaS conecta tu número en Configuración › WhatsApp. Lo más seguro es usar uno que no esté en la app de WhatsApp
                            de un celular.
                        </li>
                        <li>
                            Crea una plantilla de categoría Utilidad, en español, con este texto y envíala a aprobar:
                            <span className="bg-muted text-foreground mt-2 block rounded-md p-3 select-all">{templateText}</span>
                        </li>
                        <li>Cuando Meta la apruebe, copia aquí la clave de la plantilla, el remitente y la clave de envío.</li>
                    </ol>

                    <form onSubmit={save} className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="wa-token">Clave de envío (API key)</Label>
                            <Input
                                id="wa-token"
                                type="password"
                                autoComplete="off"
                                placeholder={settings.has_token ? 'Guardada. Escribe otra solo para cambiarla.' : ''}
                                value={form.data.token}
                                onChange={(e) => form.setData('token', e.target.value)}
                            />
                            <InputError message={form.errors.token} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="wa-sender">Remitente</Label>
                            <Input
                                id="wa-sender"
                                placeholder="Número o clave del remitente en Zoho"
                                value={form.data.sender}
                                onChange={(e) => form.setData('sender', e.target.value)}
                            />
                            <InputError message={form.errors.sender} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="wa-template">Clave de la plantilla (template key)</Label>
                            <Input id="wa-template" value={form.data.template} onChange={(e) => form.setData('template', e.target.value)} />
                            <InputError message={form.errors.template} />
                        </div>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                            Guardar
                        </Button>
                    </form>

                    {complete && (
                        <form onSubmit={sendTest} className="bg-muted/30 space-y-3 rounded-xl border p-4">
                            <div className="grid gap-2">
                                <Label htmlFor="wa-test">Enviar una prueba a</Label>
                                <div className="flex gap-2">
                                    <Input
                                        id="wa-test"
                                        type="tel"
                                        required
                                        placeholder="+57 300 123 4567"
                                        value={test.data.to}
                                        onChange={(e) => test.setData('to', e.target.value)}
                                    />
                                    <Button type="submit" variant="outline" disabled={test.processing}>
                                        {test.processing && <LoaderCircle className="animate-spin" aria-hidden />}
                                        Enviar prueba
                                    </Button>
                                </div>
                                <InputError message={test.errors.to} />
                            </div>
                        </form>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
