import { Head, router, useForm } from '@inertiajs/react';
import { Coins, Plus } from 'lucide-react';
import { type FormEvent, useState } from 'react';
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
import { money } from '@/lib/format';

type Worker = {
    id: number;
    code: string;
    name: string;
    phone: string | null;
    rate_per_kg: number | null;
    is_active: boolean;
    balance: number;
};

export default function WagesIndex({
    workers,
    totalOwed,
}: {
    workers: Worker[];
    totalOwed: number;
}) {
    const { can } = usePermissions();
    const [open, setOpen] = useState(false);
    const form = useForm({
        code: '',
        name: '',
        phone: '',
        cnic: '',
        rate_per_kg: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/hr/wages', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <>
            <Head title="Dihari" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                            <Coins className="size-6" /> Dihari Mazdoor
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            Fi-unit (jaise per KG) kaam karne wale mazdoor. Har
                            mazdoor ka apna khata hai — abhi kul baqi:{' '}
                            <span className="font-mono font-medium">
                                {money(totalOwed)}
                            </span>
                            .
                        </p>
                    </div>
                    {can('hr.payroll.run') && (
                        <Dialog open={open} onOpenChange={setOpen}>
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="size-4" /> Naya Mazdoor
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <form onSubmit={submit}>
                                    <DialogHeader>
                                        <DialogTitle>
                                            Naya Dihari Mazdoor
                                        </DialogTitle>
                                    </DialogHeader>
                                    <div className="grid gap-4 py-4">
                                        <div className="grid grid-cols-3 gap-3">
                                            <div className="grid min-w-0 gap-1.5">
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
                                                    placeholder="Maslan W-01"
                                                />
                                                {form.errors.code && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.code}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="col-span-2 grid min-w-0 gap-1.5">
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
                                        <div className="grid grid-cols-3 gap-3">
                                            <div className="grid min-w-0 gap-1.5">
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
                                                    placeholder="Zaroori nahi"
                                                />
                                                {form.errors.phone && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.phone}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label htmlFor="cnic">
                                                    CNIC
                                                </Label>
                                                <Input
                                                    id="cnic"
                                                    value={form.data.cnic}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'cnic',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Zaroori nahi"
                                                />
                                                {form.errors.cnic && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.cnic}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label htmlFor="rate">
                                                    Rate (fi KG)
                                                </Label>
                                                <Input
                                                    id="rate"
                                                    inputMode="decimal"
                                                    className="text-right font-mono"
                                                    value={
                                                        form.data.rate_per_kg
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'rate_per_kg',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="0"
                                                />
                                                {form.errors.rate_per_kg && (
                                                    <p className="text-destructive text-xs">
                                                        {
                                                            form.errors
                                                                .rate_per_kg
                                                        }
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    <DialogFooter>
                                        <Button
                                            type="submit"
                                            disabled={form.processing}
                                        >
                                            Mazdoor Shamil Karein
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    )}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[560px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-24">Code</th>
                                <th>Mazdoor</th>
                                <th className="w-32">Phone</th>
                                <th className="w-28 text-right">
                                    Rate (fi KG)
                                </th>
                                <th className="w-40 text-right">
                                    Khata (baqi)
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {workers.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Abhi koi mazdoor nahi. Pehla dihari
                                        mazdoor shamil karne ke liye{' '}
                                        <strong>Naya Mazdoor</strong> dabayein.
                                    </td>
                                </tr>
                            )}
                            {workers.map((w) => (
                                <tr
                                    key={w.id}
                                    onClick={() =>
                                        router.visit(`/hr/wages/${w.id}`)
                                    }
                                    className="hover:bg-muted/40 cursor-pointer"
                                >
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {w.code}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {w.name}
                                        {!w.is_active && (
                                            <span className="bg-muted text-muted-foreground ml-2 rounded px-1.5 py-0.5 text-xs">
                                                Band
                                            </span>
                                        )}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {w.phone ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {w.rate_per_kg !== null
                                            ? money(w.rate_per_kg)
                                            : '—'}
                                    </td>
                                    <td
                                        className={`px-4 py-2.5 text-right font-mono tabular-nums ${w.balance > 0 ? 'text-amber-600 dark:text-amber-400' : ''}`}
                                    >
                                        {w.balance < -0.004
                                            ? `${money(-w.balance)} peshgi`
                                            : money(w.balance)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Kisi mazdoor par click karke uska khata kholein — per-KG
                    kaam likhein aur unhein rozana, haftawar ya jab chahein
                    paisa dein.
                </p>
            </div>
        </>
    );
}
