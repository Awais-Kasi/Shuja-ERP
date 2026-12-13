import { Head, useForm } from '@inertiajs/react';
import { Contact, Pencil, Plus } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import {
    type EditableParty,
    PartyEditDialog,
} from '@/components/party-edit-dialog';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/hooks/use-permissions';

type Customer = EditableParty;

export default function Customers({ customers }: { customers: Customer[] }) {
    const { can } = usePermissions();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Customer | null>(null);
    const canManage = can('sales.customer.manage');
    const form = useForm({
        code: '',
        name: '',
        tax_registration_no: '',
        phone: '',
        email: '',
        address: '',
        payment_terms_days: '0',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/sales/customers', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <>
            <Head title="Gahak" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Gahak
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {customers.length} gahak
                        </p>
                    </div>
                    {can('sales.customer.manage') && (
                        <Dialog open={open} onOpenChange={setOpen}>
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="size-4" /> Naya Gahak
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <form onSubmit={submit}>
                                    <DialogHeader>
                                        <DialogTitle>Naya Gahak</DialogTitle>
                                    </DialogHeader>
                                    <div className="grid gap-4 py-4">
                                        <div className="grid grid-cols-3 gap-3">
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="code">
                                                    Code
                                                </Label>
                                                <Input
                                                    id="code"
                                                    value={form.data.code}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'code',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                                {form.errors.code && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.code}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="col-span-2 grid gap-1.5">
                                                <Label htmlFor="name">
                                                    Naam
                                                </Label>
                                                <Input
                                                    id="name"
                                                    value={form.data.name}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'name',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                                {form.errors.name && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.name}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="ntn">
                                                    Tax No. (NTN)
                                                </Label>
                                                <Input
                                                    id="ntn"
                                                    value={
                                                        form.data
                                                            .tax_registration_no
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'tax_registration_no',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="phone">
                                                    Phone
                                                </Label>
                                                <Input
                                                    id="phone"
                                                    value={form.data.phone}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'phone',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="terms">
                                                Udhaar ke din
                                            </Label>
                                            <Input
                                                id="terms"
                                                type="number"
                                                value={
                                                    form.data.payment_terms_days
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'payment_terms_days',
                                                        e.target.value,
                                                    )
                                                }
                                                className="w-32"
                                            />
                                        </div>
                                    </div>
                                    <DialogFooter>
                                        <Button
                                            type="submit"
                                            disabled={form.processing}
                                        >
                                            Gahak banayein
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    )}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table data-phone-cards className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-28">Code</th>
                                <th>Naam</th>
                                <th className="w-40">Tax No.</th>
                                <th className="w-32">Phone</th>
                                <th className="w-28 text-right">
                                    Udhaar (din)
                                </th>
                                {canManage && (
                                    <th className="w-28">
                                        <span className="sr-only">Badlein</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {customers.length === 0 && (
                                <tr>
                                    <td colSpan={canManage ? 6 : 5}>
                                        <EmptyState
                                            icon={Contact}
                                            title="Abhi tak koi gahak nahi"
                                            hint="Upar 'Naya Gahak' se apne gahak daalein — naam aur phone kaafi hai."
                                        />
                                    </td>
                                </tr>
                            )}
                            {customers.map((c) => (
                                <tr key={c.id} className="hover:bg-muted/40">
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {c.code}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {c.name}
                                        {!c.is_active && (
                                            <span className="bg-muted text-muted-foreground ml-2 rounded px-1.5 py-0.5 text-xs">
                                                Band
                                            </span>
                                        )}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {c.tax_registration_no ?? '—'}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {c.phone ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right tabular-nums">
                                        {c.payment_terms_days} d
                                    </td>
                                    {canManage && (
                                        <td className="px-2 py-1.5 text-right">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                className="h-11 md:h-8"
                                                onClick={() => setEditing(c)}
                                            >
                                                <Pencil className="size-4" />{' '}
                                                Badlein
                                            </Button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
            {editing && (
                <PartyEditDialog
                    key={editing.id}
                    kind="customer"
                    party={editing}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
