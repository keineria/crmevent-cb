import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { money } from '@/lib/format';
import { useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { type FormEventHandler, useEffect } from 'react';
import { type Entry } from './types';

/** Marks a purchase's invoice as sent, or takes the mark away when it was a mistake. */
export default function InvoiceDialog({ entry, today, onClose }: { entry: Entry | null; today: string; onClose: () => void }) {
    const undo = entry?.invoice.sent ?? false;
    const {
        data,
        setData,
        post,
        delete: destroy,
        processing,
        errors,
        reset,
        clearErrors,
        transform,
    } = useForm({
        invoice_number: '',
        sent_on: today,
        note: '',
        reason: '',
    });

    useEffect(() => {
        if (entry) {
            reset();
            clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [entry?.id]);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        if (!entry) return;
        const options = { preserveScroll: true, onSuccess: onClose };
        if (undo) {
            transform((d) => ({ reason: d.reason }));
            destroy(`/contabilidad/${entry.id}/factura`, options);
        } else {
            transform((d) => ({ invoice_number: d.invoice_number, sent_on: d.sent_on, note: d.note }));
            post(`/contabilidad/${entry.id}/factura`, options);
        }
    };

    const who = entry ? entry.party.company || entry.party.name : '';

    return (
        <Dialog open={entry !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{undo ? 'Quitar la marca de factura enviada' : 'Marcar factura enviada'}</DialogTitle>
                    <DialogDescription>
                        Pedido #{entry?.number} · {who} · {entry ? money.format(entry.total) : ''}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    {undo ? (
                        <div className="grid gap-2">
                            <p className="text-muted-foreground text-sm">
                                La compra vuelve a quedar con la factura pendiente. Auditoría guarda quién la había marcado, cuándo y con qué número.
                            </p>
                            <Label htmlFor="inv-reason">Motivo (opcional)</Label>
                            <Input id="inv-reason" maxLength={300} value={data.reason} onChange={(e) => setData('reason', e.target.value)} />
                            <InputError message={errors.reason} />
                        </div>
                    ) : (
                        <>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="inv-number">N.º de factura (opcional)</Label>
                                    <Input
                                        id="inv-number"
                                        maxLength={60}
                                        placeholder="FE-1234"
                                        value={data.invoice_number}
                                        onChange={(e) => setData('invoice_number', e.target.value)}
                                    />
                                    <InputError message={errors.invoice_number} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="inv-date">Fecha de envío</Label>
                                    <Input
                                        id="inv-date"
                                        type="date"
                                        max={today}
                                        value={data.sent_on}
                                        onChange={(e) => setData('sent_on', e.target.value)}
                                    />
                                    <InputError message={errors.sent_on} />
                                </div>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="inv-note">Nota (opcional)</Label>
                                <Textarea
                                    id="inv-note"
                                    maxLength={500}
                                    rows={2}
                                    value={data.note}
                                    onChange={(e) => setData('note', e.target.value)}
                                />
                                <InputError message={errors.note} />
                            </div>
                        </>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            Cancelar
                        </Button>
                        <Button type="submit" variant={undo ? 'destructive' : 'default'} disabled={processing}>
                            {processing && <LoaderCircle className="animate-spin" aria-hidden />}
                            {undo ? 'Quitar la marca' : 'Marcar enviada'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
