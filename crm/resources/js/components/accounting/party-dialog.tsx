import { selectClass } from '@/components/finance/period-filter';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { type FormEventHandler, useEffect } from 'react';
import { type Entry } from './types';

const FIELDS = ['name', 'document_type', 'document_number', 'email', 'phone', 'address', 'city', 'state', 'country'] as const;
type Field = (typeof FIELDS)[number];

/**
 * Corrects who the invoice goes to (a company and its NIT, another email…). The order in the plugin never changes:
 * what is typed here is kept apart, and a field left as the order has it is not stored.
 */
export default function PartyDialog({
    entry,
    fields,
    documentTypes,
    onClose,
}: {
    entry: Entry | null;
    fields: Record<string, string>;
    documentTypes: Record<string, string>;
    onClose: () => void;
}) {
    const current = (e: Entry | null) => Object.fromEntries(FIELDS.map((f) => [f, e ? String(e.party[f] ?? '') : ''])) as Record<Field, string>;
    const { data, setData, put, processing, errors, clearErrors } = useForm(current(entry));

    useEffect(() => {
        if (entry) {
            setData(current(entry));
            clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [entry?.id]);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        if (entry) put(`/contabilidad/${entry.id}/datos-factura`, { preserveScroll: true, onSuccess: onClose });
    };

    const restore = () => {
        if (!entry) return;
        FIELDS.forEach((f) => setData(f, String(entry.party.original[f] ?? '')));
    };

    const knownType = !data.document_type || Object.keys(documentTypes).includes(data.document_type.toLowerCase());

    return (
        <Dialog open={entry !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Datos de la factura · pedido #{entry?.number}</DialogTitle>
                    <DialogDescription>
                        Corrige a quién se factura sin cambiar el pedido. Lo que dejes igual al pedido sigue saliendo de WordPress.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        {FIELDS.map((f) => (
                            <div key={f} className={f === 'name' || f === 'address' ? 'grid gap-2 sm:col-span-2' : 'grid gap-2'}>
                                <Label htmlFor={`party-${f}`}>{fields[f]}</Label>
                                {f === 'document_type' && knownType ? (
                                    <select
                                        id={`party-${f}`}
                                        className={selectClass}
                                        value={data.document_type.toLowerCase()}
                                        onChange={(e) => setData('document_type', e.target.value)}
                                    >
                                        <option value="">Sin dato</option>
                                        {Object.entries(documentTypes).map(([k, v]) => (
                                            <option key={k} value={k}>
                                                {v}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <Input
                                        id={`party-${f}`}
                                        type={f === 'email' ? 'email' : 'text'}
                                        maxLength={f === 'address' ? 250 : 150}
                                        value={data[f]}
                                        onChange={(e) => setData(f, e.target.value)}
                                    />
                                )}
                                {entry && entry.party.original[f] !== data[f] && entry.party.original[f] && (
                                    <p className="text-muted-foreground text-xs">En el pedido: {entry.party.original[f]}</p>
                                )}
                                <InputError message={errors[f]} />
                            </div>
                        ))}
                    </div>
                    <DialogFooter className="gap-2 sm:justify-between">
                        <Button type="button" variant="ghost" onClick={restore}>
                            Volver a los datos del pedido
                        </Button>
                        <div className="flex gap-2">
                            <Button type="button" variant="outline" onClick={onClose}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {processing && <LoaderCircle className="animate-spin" aria-hidden />}
                                Guardar
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
