import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, HandCoins, PackagePlus, Pencil, Undo2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { MoneyAccountPicker } from '@/components/money-account-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
    cnic: string | null;
    rate_per_kg: number | null;
    is_active: boolean;
};
type Row = {
    id: number;
    date: string;
    number: string | null;
    type: string;
    detail: string;
    earned: number;
    paid: number;
    balance: number;
    /** The ulta voucher's number once the row was undone. */
    reversed_by: string | null;
};
type Account = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};

export default function WageWallet({
    worker,
    rows,
    totalEarned,
    totalPaid,
    balance,
    today,
    accounts,
}: {
    worker: Worker;
    rows: Row[];
    totalEarned: number;
    totalPaid: number;
    balance: number;
    today: string;
    accounts: Account[];
}) {
    const { can } = usePermissions();
    const confirm = useConfirm();
    const { errors } = usePage().props as { errors: Record<string, string> };

    // "Galti? Wapas karein" on one row of the wallet.
    const undo = async (r: Row) => {
        const work = r.type === 'work';
        if (
            await confirm({
                title: work
                    ? `Kaam ${r.number ?? ''} wapas karein?`
                    : `Adaigi ${r.number ?? ''} wapas karein?`,
                body: work
                    ? `Rs ${money(r.earned)} ki kamayi is mazdoor ke hisaab se nikal jayegi. Record mitega nahi — "Wapas" likha rahega.`
                    : `Rs ${money(r.paid)} wapas Cash/Bank mein aa jayenge aur mazdoor ka baqi utna barh jayega. Record mitega nahi — "Wapas" likha rahega.`,
                confirmLabel: 'Haan, wapas karein',
                cancelLabel: 'Nahi',
                destructive: true,
            })
        ) {
            router.post(
                work
                    ? `/hr/wages/${worker.id}/work/${r.id}/reverse`
                    : `/hr/wages/${worker.id}/pay/${r.id}/reverse`,
                {},
                { preserveScroll: true },
            );
        }
    };
    const canUndo = (r: Row) =>
        !r.reversed_by &&
        can(r.type === 'work' ? 'hr.payroll.run' : 'hr.payroll.pay');
    const [workOpen, setWorkOpen] = useState(false);
    const [payOpen, setPayOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);

    const workForm = useForm({
        entry_date: today,
        quantity: '',
        rate: worker.rate_per_kg != null ? String(worker.rate_per_kg) : '',
        description: '',
    });
    const payForm = useForm({
        payment_date: today,
        amount: '',
        account_id: accounts[0] ? String(accounts[0].id) : '',
        reference: '',
    });

    const workAmount =
        (parseFloat(workForm.data.quantity) || 0) *
        (parseFloat(workForm.data.rate) || 0);
    // Paying more than is owed: the extra becomes a peshgi (advance).
    const payExtra =
        (parseFloat(payForm.data.amount) || 0) - Math.max(0, balance);

    const submitWork = (e: FormEvent) => {
        e.preventDefault();
        workForm.post(`/hr/wages/${worker.id}/work`, {
            preserveScroll: true,
            onSuccess: () => {
                workForm.reset('quantity', 'description');
                setWorkOpen(false);
            },
        });
    };
    const submitPay = (e: FormEvent) => {
        e.preventDefault();
        payForm.post(`/hr/wages/${worker.id}/pay`, {
            preserveScroll: true,
            onSuccess: () => {
                payForm.reset('amount', 'reference');
                setPayOpen(false);
            },
        });
    };

    return (
        <>
            <Head title={`${worker.name} — Dihari ka Hisaab`} />
            <div className="flex h-full flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button
                            asChild
                            variant="ghost"
                            size="icon"
                            aria-label="Wapas — saare mazdoor"
                            title="Wapas — saare mazdoor"
                        >
                            <Link href="/hr/wages">
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="text-2xl font-semibold tracking-tight">
                                {worker.name}
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {worker.is_active
                                    ? 'Dihari mazdoor'
                                    : 'Dihari mazdoor (band)'}{' '}
                                <span className="font-mono text-xs">
                                    {worker.code}
                                </span>
                                {worker.phone ? ` · ${worker.phone}` : ''}
                                {worker.rate_per_kg != null
                                    ? ` · ${money(worker.rate_per_kg)}/KG`
                                    : ''}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {can('hr.payroll.run') && (
                            <Button
                                variant="ghost"
                                className="h-11 md:h-9"
                                onClick={() => setEditOpen(true)}
                            >
                                <Pencil className="size-4" /> Badlein
                            </Button>
                        )}
                        {can('hr.payroll.run') && (
                            <Dialog open={workOpen} onOpenChange={setWorkOpen}>
                                <DialogTrigger asChild>
                                    <Button variant="outline">
                                        <PackagePlus className="size-4" /> Kaam
                                        Likhein
                                    </Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <form onSubmit={submitWork}>
                                        <DialogHeader>
                                            <DialogTitle>
                                                Kaam Likhein — {worker.name}
                                            </DialogTitle>
                                        </DialogHeader>
                                        <div className="grid gap-4 py-4">
                                            <div className="grid grid-cols-2 gap-3">
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="wd">
                                                        Tareekh
                                                    </Label>
                                                    <Input
                                                        id="wd"
                                                        type="date"
                                                        value={
                                                            workForm.data
                                                                .entry_date
                                                        }
                                                        onChange={(e) =>
                                                            workForm.setData(
                                                                'entry_date',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    {workForm.errors
                                                        .entry_date && (
                                                        <p className="text-destructive text-xs">
                                                            {
                                                                workForm.errors
                                                                    .entry_date
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="desc">
                                                        Kaam / Note
                                                    </Label>
                                                    <Input
                                                        id="desc"
                                                        value={
                                                            workForm.data
                                                                .description
                                                        }
                                                        onChange={(e) =>
                                                            workForm.setData(
                                                                'description',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Maslan: bag silai"
                                                    />
                                                </div>
                                            </div>
                                            <div className="grid grid-cols-2 gap-3">
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="qty">
                                                        Kitne KG
                                                    </Label>
                                                    <Input
                                                        id="qty"
                                                        inputMode="decimal"
                                                        className="text-right font-mono"
                                                        value={
                                                            workForm.data
                                                                .quantity
                                                        }
                                                        onChange={(e) =>
                                                            workForm.setData(
                                                                'quantity',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="0"
                                                        autoFocus
                                                    />
                                                    {workForm.errors
                                                        .quantity && (
                                                        <p className="text-destructive text-xs">
                                                            {
                                                                workForm.errors
                                                                    .quantity
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="rt">
                                                        Rate (fi KG)
                                                    </Label>
                                                    <Input
                                                        id="rt"
                                                        inputMode="decimal"
                                                        className="text-right font-mono"
                                                        value={
                                                            workForm.data.rate
                                                        }
                                                        onChange={(e) =>
                                                            workForm.setData(
                                                                'rate',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="0"
                                                    />
                                                    {workForm.errors.rate && (
                                                        <p className="text-destructive text-xs">
                                                            {
                                                                workForm.errors
                                                                    .rate
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="bg-muted/40 flex items-center justify-between rounded-lg px-3 py-2 text-sm">
                                                <span className="text-muted-foreground">
                                                    Kamayi (mazdoor ke hisaab
                                                    mein jayegi)
                                                </span>
                                                <span className="font-mono font-semibold tabular-nums">
                                                    {money(workAmount)}
                                                </span>
                                            </div>
                                            {errors.work && (
                                                <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-3 py-2 text-sm">
                                                    {errors.work}
                                                </div>
                                            )}
                                        </div>
                                        <DialogFooter>
                                            <Button
                                                type="submit"
                                                disabled={workForm.processing}
                                            >
                                                Kaam Save Karein
                                            </Button>
                                        </DialogFooter>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        )}
                        {can('hr.payroll.pay') && (
                            <Dialog open={payOpen} onOpenChange={setPayOpen}>
                                <DialogTrigger asChild>
                                    <Button>
                                        <HandCoins className="size-4" /> Paisa
                                        Dein
                                    </Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <form onSubmit={submitPay}>
                                        <DialogHeader>
                                            <DialogTitle>
                                                {worker.name} ko Paisa Dein
                                            </DialogTitle>
                                        </DialogHeader>
                                        <div className="grid gap-4 py-4">
                                            <div className="bg-muted/40 flex items-center justify-between rounded-lg px-3 py-2 text-sm">
                                                <span className="text-muted-foreground">
                                                    Abhi dena baqi
                                                </span>
                                                <span className="font-mono font-semibold tabular-nums">
                                                    {money(balance)}
                                                </span>
                                            </div>
                                            <div className="grid grid-cols-2 gap-3">
                                                <div className="grid gap-1.5">
                                                    <Label htmlFor="pd">
                                                        Tareekh
                                                    </Label>
                                                    <Input
                                                        id="pd"
                                                        type="date"
                                                        value={
                                                            payForm.data
                                                                .payment_date
                                                        }
                                                        onChange={(e) =>
                                                            payForm.setData(
                                                                'payment_date',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    {payForm.errors
                                                        .payment_date && (
                                                        <p className="text-destructive text-xs">
                                                            {
                                                                payForm.errors
                                                                    .payment_date
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="grid gap-1.5">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <Label htmlFor="amt">
                                                            Raqam
                                                        </Label>
                                                        {balance > 0 && (
                                                            <button
                                                                type="button"
                                                                className="text-primary text-xs font-medium hover:underline"
                                                                onClick={() =>
                                                                    payForm.setData(
                                                                        'amount',
                                                                        String(
                                                                            balance,
                                                                        ),
                                                                    )
                                                                }
                                                            >
                                                                Poora baqi
                                                            </button>
                                                        )}
                                                    </div>
                                                    <Input
                                                        id="amt"
                                                        inputMode="decimal"
                                                        className="text-right font-mono"
                                                        value={
                                                            payForm.data.amount
                                                        }
                                                        onChange={(e) =>
                                                            payForm.setData(
                                                                'amount',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="0"
                                                        autoFocus
                                                    />
                                                    {payForm.errors.amount && (
                                                        <p className="text-destructive text-xs">
                                                            {
                                                                payForm.errors
                                                                    .amount
                                                            }
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                            {payExtra > 0.004 && (
                                                <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-300">
                                                    Yeh baqi se{' '}
                                                    <b>{money(payExtra)}</b>{' '}
                                                    zyada hai — itni raqam{' '}
                                                    <b>peshgi (advance)</b> mein
                                                    jayegi aur agle kaam se kat
                                                    jayegi.
                                                </div>
                                            )}
                                            <MoneyAccountPicker
                                                accounts={accounts}
                                                value={payForm.data.account_id}
                                                onChange={(v) =>
                                                    payForm.setData(
                                                        'account_id',
                                                        v,
                                                    )
                                                }
                                                label="Paisa kahan se diya?"
                                                id="pay_account_id"
                                                error={
                                                    payForm.errors.account_id
                                                }
                                            />
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="ref">
                                                    Note
                                                </Label>
                                                <Input
                                                    id="ref"
                                                    value={
                                                        payForm.data.reference
                                                    }
                                                    onChange={(e) =>
                                                        payForm.setData(
                                                            'reference',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Zaroori nahi"
                                                />
                                            </div>
                                            {errors.pay && (
                                                <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-3 py-2 text-sm">
                                                    {errors.pay}
                                                </div>
                                            )}
                                        </div>
                                        <DialogFooter>
                                            <Button
                                                type="submit"
                                                disabled={payForm.processing}
                                            >
                                                Paisa Pakka Karein
                                            </Button>
                                        </DialogFooter>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        )}
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Kul kamayi
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(totalEarned)}
                        </div>
                    </div>
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Kul diya
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(totalPaid)}
                        </div>
                    </div>
                    <div className="bg-muted/30 rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            {balance < -0.004
                                ? 'Peshgi (advance) di hui'
                                : 'Dena baqi'}
                        </div>
                        <div
                            className={`mt-1 font-mono text-lg font-semibold tabular-nums ${balance > 0 ? 'text-amber-600 dark:text-amber-400' : balance < -0.004 ? 'text-sky-600 dark:text-sky-400' : ''}`}
                        >
                            {money(Math.abs(balance))}
                        </div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="w-28 text-left">Tareekh</th>
                                <th className="w-24 text-left">Voucher</th>
                                <th className="text-left">Tafseel</th>
                                <th className="w-32 text-right">Kamayi</th>
                                <th className="w-32 text-right">Diya</th>
                                <th className="w-36 text-right">Baqi</th>
                                <th className="w-28 text-right">
                                    <span className="sr-only">Galti?</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Abhi koi entry nahi. Kaam ho to{' '}
                                        <strong>Kaam Likhein</strong> dabayein;
                                        paisa dein to{' '}
                                        <strong>Paisa Dein</strong> dabayein.
                                    </td>
                                </tr>
                            )}
                            {rows.map((r, i) => (
                                <tr
                                    key={i}
                                    className={`[&>td]:px-4 [&>td]:py-2 ${r.reversed_by ? 'text-muted-foreground [&>td:nth-child(-n+5)]:line-through' : ''}`}
                                >
                                    <td className="tabular-nums">{r.date}</td>
                                    <td className="font-mono text-xs">
                                        {r.number ?? '—'}
                                    </td>
                                    <td>
                                        {r.detail}{' '}
                                        {r.type === 'payment' && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-1 bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
                                            >
                                                diya
                                            </Badge>
                                        )}
                                        {r.reversed_by && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-1 bg-rose-500/15 text-rose-600 no-underline dark:text-rose-400"
                                            >
                                                Wapas
                                            </Badge>
                                        )}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {r.earned ? money(r.earned) : '—'}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {r.paid ? money(r.paid) : '—'}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(r.balance)}
                                    </td>
                                    <td className="text-right">
                                        {canUndo(r) && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => undo(r)}
                                                className="text-rose-600 hover:text-rose-700"
                                                title="Galti? Wapas karein"
                                            >
                                                <Undo2 className="size-3.5" />{' '}
                                                Wapas
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-3">
                                <td colSpan={3} className="text-right">
                                    Kul
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalEarned)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalPaid)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(balance)}
                                </td>
                                <td />
                            </tr>
                        </tfoot>
                    </table>
                </div>
                {editOpen && (
                    <WorkerEditDialog
                        worker={worker}
                        onClose={() => setEditOpen(false)}
                    />
                )}
                <p className="text-muted-foreground text-xs">
                    Baqi = jo paisa abhi is mazdoor ko dena hai. Kamayi aur diya
                    hua paisa khud hi khaate mein chala jata hai.
                </p>
            </div>
        </>
    );
}

/**
 * "Badlein" for the mazdoor's own details. Mounted only while open, so it always
 * starts from the current saved values. Work already recorded keeps its rate.
 */
function WorkerEditDialog({
    worker,
    onClose,
}: {
    worker: Worker;
    onClose: () => void;
}) {
    const form = useForm({
        name: worker.name,
        phone: worker.phone ?? '',
        cnic: worker.cnic ?? '',
        rate_per_kg:
            worker.rate_per_kg != null ? String(worker.rate_per_kg) : '',
        is_active: worker.is_active,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(`/hr/wages/${worker.id}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const text = (
        key: 'name' | 'phone' | 'cnic' | 'rate_per_kg',
        label: string,
        extra: { placeholder?: string; mono?: boolean } = {},
    ) => (
        <div className="grid min-w-0 gap-1.5">
            <Label htmlFor={`edit-${key}`}>{label}</Label>
            <Input
                id={`edit-${key}`}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                placeholder={extra.placeholder}
                inputMode={extra.mono ? 'decimal' : undefined}
                className={`h-11 md:h-9 ${extra.mono ? 'text-right font-mono' : ''}`}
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
                        <DialogTitle>Mazdoor ki maloomat badlein</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 py-4">
                        {text('name', 'Naam')}
                        <div className="grid grid-cols-2 gap-3">
                            {text('phone', 'Phone', {
                                placeholder: 'Zaroori nahi',
                            })}
                            {text('cnic', 'CNIC', {
                                placeholder: 'Zaroori nahi',
                            })}
                        </div>
                        {text('rate_per_kg', 'Rate (fi KG)', {
                            placeholder: '0',
                            mono: true,
                        })}
                        <p className="text-muted-foreground -mt-2 text-xs">
                            Naya rate sirf agle kaam par lagega — pehle likha
                            hua kaam apne purane rate par hi rahega.
                        </p>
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
                                    Chalu hai — abhi kaam karta hai
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    Kaam chhor gaya ho to nishan hata dein — us
                                    ka purana hisaab wahi rahega.
                                </span>
                            </span>
                        </label>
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
