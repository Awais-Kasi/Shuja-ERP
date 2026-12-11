import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAppMode } from '@/hooks/use-app-mode';

export type EditableParty = {
    id: number;
    code: string;
    name: string;
    legal_name: string | null;
    tax_registration_no: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    payment_terms_days: number;
    is_active: boolean;
};

/**
 * "Badlein" for a gahak or supplier. Mount it with `key={party.id}` so every
 * open starts from the row being edited (never the previous row's data).
 */
export function PartyEditDialog({
    kind,
    party,
    onClose,
}: {
    kind: 'customer' | 'supplier';
    party: EditableParty;
    onClose: () => void;
}) {
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const noun = kind === 'customer' ? 'Gahak' : 'Supplier';
    const url =
        kind === 'customer'
            ? `/sales/customers/${party.id}`
            : `/purchase/suppliers/${party.id}`;

    const form = useForm({
        name: party.name,
        legal_name: party.legal_name ?? '',
        tax_registration_no: party.tax_registration_no ?? '',
        email: party.email ?? '',
        phone: party.phone ?? '',
        address: party.address ?? '',
        payment_terms_days: String(party.payment_terms_days ?? 0),
        is_active: party.is_active,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(url, { preserveScroll: true, onSuccess: onClose });
    };

    const field = (
        key: 'name' | 'phone' | 'address' | 'email' | 'tax_registration_no',
        label: string,
        props: { placeholder?: string; type?: string; inputMode?: 'tel' } = {},
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={`edit-${key}`}>{label}</Label>
            <Input
                id={`edit-${key}`}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                className="h-11 md:h-9"
                {...props}
            />
            {form.errors[key] && (
                <p className="text-destructive text-xs">{form.errors[key]}</p>
            )}
        </div>
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>{noun} ki maloomat badlein</DialogTitle>
                        <DialogDescription>
                            Code{' '}
                            <span className="font-mono text-xs">
                                {party.code}
                            </span>{' '}
                            wahi rahega — baqi jo ghalat ho, theek kar dein.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 py-4">
                        {field('name', 'Naam')}
                        <div className="grid grid-cols-2 gap-3">
                            {field('phone', 'Phone', {
                                placeholder: 'Zaroori nahi',
                                inputMode: 'tel',
                            })}
                            <div className="grid gap-1.5">
                                <Label htmlFor="edit-terms">
                                    Udhaar ke din
                                </Label>
                                <Input
                                    id="edit-terms"
                                    type="number"
                                    min={0}
                                    value={form.data.payment_terms_days}
                                    onChange={(e) =>
                                        form.setData(
                                            'payment_terms_days',
                                            e.target.value,
                                        )
                                    }
                                    className="h-11 md:h-9"
                                />
                                {form.errors.payment_terms_days && (
                                    <p className="text-destructive text-xs">
                                        {form.errors.payment_terms_days}
                                    </p>
                                )}
                            </div>
                        </div>
                        {field('address', 'Pata', { placeholder: 'Zaroori nahi' })}
                        {!simple && (
                            <div className="grid grid-cols-2 gap-3">
                                {field('tax_registration_no', 'Tax No. (NTN)', {
                                    placeholder: 'Zaroori nahi',
                                })}
                                {field('email', 'Email', {
                                    placeholder: 'Zaroori nahi',
                                    type: 'email',
                                })}
                            </div>
                        )}
                        <label className="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3">
                            <Checkbox
                                checked={form.data.is_active}
                                onCheckedChange={(v) =>
                                    form.setData('is_active', v === true)
                                }
                                className="mt-0.5"
                            />
                            <span className="grid gap-0.5 text-sm">
                                <span className="font-medium">
                                    Chalu hai — list mein dikhe
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    Purana {noun.toLowerCase()} ho to nishan
                                    hata dein: naye bill mein nahi aayega, magar
                                    us ka khata aur purana hisaab wahi rahega.
                                </span>
                            </span>
                        </label>
                        {form.errors.is_active && (
                            <p className="text-destructive text-xs">
                                {form.errors.is_active}
                            </p>
                        )}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 md:h-9"
                            onClick={onClose}
                        >
                            Nahi
                        </Button>
                        <Button
                            type="submit"
                            className="h-11 md:h-9"
                            disabled={form.processing}
                        >
                            Save Karein
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
