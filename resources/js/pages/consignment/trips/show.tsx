import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    HandCoins,
    PlayCircle,
    Plus,
    Route,
    Trash2,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';

type Option = { id: number; code: string; name: string };
type AccountOption = Option & { control_type: string | null; type: string };
type Step = {
    sequence: number;
    type: string;
    label: string | null;
    location: string | null;
    vehicle_no: string | null;
    basis: string;
    rate: number;
    amount: number;
    status: string;
};
type Trip = {
    id: number;
    number: string | null;
    date: string;
    vehicle_no: string | null;
    source: string;
    item: string | null;
    warehouse: string | null;
    supplier: string | null;
    customer: string | null;
    origin: string | null;
    destination: string | null;
    quantity: number;
    packages: number;
    goods_rate: number;
    goods_cost: number;
    logistics_cost: number;
    total_cost: number;
    cost_per_unit: number;
    sale_amount: number | null;
    cogs_total: number | null;
    profit: number | null;
    status: string;
    memo: string | null;
    journal_id: number | null;
    settlement_journal_id: number | null;
    can_post: boolean;
    can_settle: boolean;
    steps: Step[];
    sales: {
        customer: string;
        quantity: number;
        amount: number;
        cost: number;
        profit: number;
    }[];
};
type SaleLine = { customer_id: string; quantity: string; amount: string };
const emptySaleLine = (): SaleLine => ({
    customer_id: '',
    quantity: '',
    amount: '',
});

const basisLabel: Record<string, string> = {
    per_bag: 'per bori',
    per_kg: 'per kg/unit',
    flat: 'flat',
};
const statusStyle: Record<string, string> = {
    draft: 'bg-muted text-muted-foreground',
    posted: 'bg-sky-500/15 text-sky-600 dark:text-sky-400',
    settled: 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400',
};

export default function ShowTrip({
    trip,
    customers,
}: {
    trip: Trip;
    customers: Option[];
    accounts: AccountOption[];
}) {
    const { can } = usePermissions();
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [settleOpen, setSettleOpen] = useState(false);

    const settleForm = useForm<{ settlement_date: string; lines: SaleLine[] }>({
        settlement_date: trip.date,
        lines: [
            { customer_id: '', quantity: String(trip.quantity), amount: '' },
        ],
    });
    // Every settle problem at once (lines.0.customer_id, lines.1.quantity, settlement …).
    const settleErrors = [
        ...new Set(
            Object.values(settleForm.errors).filter(Boolean) as string[],
        ),
    ];
    const sLines = settleForm.data.lines;
    const setSLines = (n: SaleLine[]) => settleForm.setData('lines', n);
    const updS = (i: number, f: keyof SaleLine, v: string) =>
        setSLines(sLines.map((l, idx) => (idx === i ? { ...l, [f]: v } : l)));

    const confirm = useConfirm();
    const post = async () => {
        if (
            await confirm({
                title: 'Is safar ka hisaab pakka karein?',
                body: 'Saara raaste ka kharcha maal ki lagat mein jama ho jayega.',
                confirmLabel: 'Haan, pakka karein',
            })
        ) {
            router.post(
                `/consignment/trips/${trip.id}/post`,
                {},
                { preserveScroll: true },
            );
        }
    };
    const submitSettle = (e: FormEvent) => {
        e.preventDefault();
        settleForm.post(`/consignment/trips/${trip.id}/settle`, {
            onSuccess: () => setSettleOpen(false),
        });
    };

    const soldQty = sLines.reduce(
        (s, l) => s + (parseFloat(l.quantity) || 0),
        0,
    );
    const totalSale = sLines.reduce(
        (s, l) => s + (parseFloat(l.amount) || 0),
        0,
    );
    const projectedProfit = totalSale - trip.cost_per_unit * soldQty;
    const overSold = soldQty > trip.quantity + 0.0001;

    return (
        <>
            <Head title={`Trip ${trip.number ?? ''}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button asChild variant="ghost" size="icon">
                            <Link href="/consignment/trips">
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                                <Route className="size-5" />
                                {trip.number}
                                <Badge
                                    variant="secondary"
                                    className={`capitalize ${statusStyle[trip.status] ?? ''}`}
                                >
                                    {trip.status === 'draft'
                                        ? 'Draft'
                                        : trip.status === 'posted'
                                          ? 'Pakka'
                                          : 'Bik gaya'}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {trip.item}
                                {trip.origin || trip.destination
                                    ? ` · ${trip.origin ?? ''}${trip.destination ? ' → ' + trip.destination : ''}`
                                    : ''}
                                {trip.vehicle_no
                                    ? ` · 🚚 ${trip.vehicle_no}`
                                    : ''}{' '}
                                ·{' '}
                                {trip.source === 'purchase'
                                    ? 'Kharidi'
                                    : 'Banai'}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {trip.journal_id && (
                            <Button asChild variant="outline">
                                <Link
                                    href={`/accounting/journals/${trip.journal_id}`}
                                >
                                    Pakka Voucher
                                </Link>
                            </Button>
                        )}
                        {trip.settlement_journal_id && (
                            <Button asChild variant="outline">
                                <Link
                                    href={`/accounting/journals/${trip.settlement_journal_id}`}
                                >
                                    Bikri Voucher
                                </Link>
                            </Button>
                        )}
                        {trip.can_post && can('consignment.manage') && (
                            <Button onClick={post}>
                                <PlayCircle className="size-4" /> Trip Pakka
                                Karein
                            </Button>
                        )}
                        {trip.can_settle && can('consignment.settle') && (
                            <Dialog
                                open={settleOpen}
                                onOpenChange={setSettleOpen}
                            >
                                <DialogTrigger asChild>
                                    <Button>
                                        <HandCoins className="size-4" /> Settle
                                        (bech dein)
                                    </Button>
                                </DialogTrigger>
                                <DialogContent className="sm:max-w-2xl">
                                    <form onSubmit={submitSettle}>
                                        <DialogHeader>
                                            <DialogTitle>
                                                Trip {trip.number} settle —
                                                gaahkon ko bechein
                                            </DialogTitle>
                                        </DialogHeader>
                                        <div className="grid gap-4 py-4">
                                            <div className="grid w-44 gap-1.5">
                                                <Label htmlFor="sdate">
                                                    Bikri ki tareekh
                                                </Label>
                                                <Input
                                                    id="sdate"
                                                    type="date"
                                                    value={
                                                        settleForm.data
                                                            .settlement_date
                                                    }
                                                    onChange={(e) =>
                                                        settleForm.setData(
                                                            'settlement_date',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                Jis jis gaahk ko bech rahe hain
                                                use shaamil karein — uski tadaad
                                                aur bikri raqam. Har gaahk ke
                                                khate mein udhaar khud chadh
                                                jaata hai.
                                            </p>
                                            <div className="overflow-x-auto rounded-lg border">
                                                <table className="w-full min-w-[460px] text-sm">
                                                    <thead className="bg-muted/50 text-muted-foreground">
                                                        <tr className="[&>th]:px-2.5 [&>th]:py-2 [&>th]:text-left [&>th]:font-medium">
                                                            <th>Gahak</th>
                                                            <th className="w-24 text-right">
                                                                Tadaad
                                                            </th>
                                                            <th className="w-32 text-right">
                                                                Bikri raqam
                                                            </th>
                                                            <th className="w-8"></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y">
                                                        {sLines.map((l, i) => (
                                                            <tr
                                                                key={i}
                                                                className="align-top [&>td]:px-2.5 [&>td]:py-1.5"
                                                            >
                                                                <td>
                                                                    <Select
                                                                        value={
                                                                            l.customer_id
                                                                        }
                                                                        onValueChange={(
                                                                            v,
                                                                        ) =>
                                                                            updS(
                                                                                i,
                                                                                'customer_id',
                                                                                v,
                                                                            )
                                                                        }
                                                                    >
                                                                        <SelectTrigger className="w-full">
                                                                            <SelectValue placeholder="Gahak chunein" />
                                                                        </SelectTrigger>
                                                                        <SelectContent>
                                                                            {customers.map(
                                                                                (
                                                                                    c,
                                                                                ) => (
                                                                                    <SelectItem
                                                                                        key={
                                                                                            c.id
                                                                                        }
                                                                                        value={String(
                                                                                            c.id,
                                                                                        )}
                                                                                    >
                                                                                        {
                                                                                            c.code
                                                                                        }{' '}
                                                                                        —{' '}
                                                                                        {
                                                                                            c.name
                                                                                        }
                                                                                    </SelectItem>
                                                                                ),
                                                                            )}
                                                                        </SelectContent>
                                                                    </Select>
                                                                </td>
                                                                <td>
                                                                    <Input
                                                                        inputMode="decimal"
                                                                        className="text-right font-mono"
                                                                        value={
                                                                            l.quantity
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updS(
                                                                                i,
                                                                                'quantity',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        placeholder="0"
                                                                    />
                                                                </td>
                                                                <td>
                                                                    <Input
                                                                        inputMode="decimal"
                                                                        className="text-right font-mono"
                                                                        value={
                                                                            l.amount
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updS(
                                                                                i,
                                                                                'amount',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        placeholder="0"
                                                                    />
                                                                </td>
                                                                <td className="text-center">
                                                                    {sLines.length >
                                                                        1 && (
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            onClick={() =>
                                                                                setSLines(
                                                                                    sLines.filter(
                                                                                        (
                                                                                            _,
                                                                                            idx,
                                                                                        ) =>
                                                                                            idx !==
                                                                                            i,
                                                                                    ),
                                                                                )
                                                                            }
                                                                        >
                                                                            <Trash2 className="text-muted-foreground size-4" />
                                                                        </Button>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="w-fit"
                                                onClick={() =>
                                                    setSLines([
                                                        ...sLines,
                                                        emptySaleLine(),
                                                    ])
                                                }
                                            >
                                                <Plus className="size-4" />{' '}
                                                Gahak barhayein
                                            </Button>

                                            <div className="bg-muted/40 grid gap-1 rounded-lg px-3 py-2 text-sm">
                                                <div className="flex justify-between">
                                                    <span className="text-muted-foreground">
                                                        Bika maal
                                                    </span>
                                                    <span
                                                        className={`font-mono tabular-nums ${overSold ? 'text-rose-600 dark:text-rose-400' : ''}`}
                                                    >
                                                        {money(soldQty)} /{' '}
                                                        {money(trip.quantity)}
                                                    </span>
                                                </div>
                                                <div className="flex justify-between">
                                                    <span className="text-muted-foreground">
                                                        Kul bikri
                                                    </span>
                                                    <span className="font-mono tabular-nums">
                                                        {money(totalSale)}
                                                    </span>
                                                </div>
                                                <div className="flex justify-between font-semibold">
                                                    <span>
                                                        Andaazan{' '}
                                                        {projectedProfit >= 0
                                                            ? 'nafa'
                                                            : 'nuqsaan'}
                                                    </span>
                                                    <span
                                                        className={`font-mono tabular-nums ${projectedProfit >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}
                                                    >
                                                        {money(projectedProfit)}
                                                    </span>
                                                </div>
                                            </div>
                                            {overSold && (
                                                <p className="text-destructive text-xs">
                                                    Aap trip mein maujood maal (
                                                    {money(trip.quantity)}) se
                                                    zyada bech rahe hain. Tadaad
                                                    kam karein.
                                                </p>
                                            )}
                                        </div>
                                        {settleErrors.length > 0 && (
                                            <div className="border-destructive/40 bg-destructive/10 text-destructive mb-2 rounded-md border px-3 py-2 text-sm">
                                                <ul className="list-inside list-disc space-y-0.5">
                                                    {settleErrors.map(
                                                        (msg, i) => (
                                                            <li key={i}>
                                                                {msg}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            </div>
                                        )}
                                        <DialogFooter>
                                            <Button
                                                type="submit"
                                                disabled={
                                                    settleForm.processing ||
                                                    overSold
                                                }
                                            >
                                                Bikri aur Nafa Darj Karein
                                            </Button>
                                        </DialogFooter>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        )}
                    </div>
                </div>

                {errors.posting && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        {errors.posting}
                    </div>
                )}
                {trip.status === 'draft' && (
                    <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-400">
                        Yeh trip abhi draft hai. Neeche safar dekhein, phir{' '}
                        <strong>Trip Pakka Karein</strong> taake kharche maal ki
                        lagat mein jama ho jayein.
                    </div>
                )}

                {/* P&L panel (settled) */}
                {trip.status === 'settled' && trip.profit !== null && (
                    <div
                        className={`flex flex-wrap items-center justify-between gap-4 rounded-xl border p-5 ${trip.profit >= 0 ? 'border-emerald-200 bg-emerald-50 dark:border-emerald-900 dark:bg-emerald-950/30' : 'border-rose-200 bg-rose-50 dark:border-rose-900 dark:bg-rose-950/30'}`}
                    >
                        <div className="flex items-center gap-3">
                            {trip.profit >= 0 ? (
                                <TrendingUp className="size-8 text-emerald-600 dark:text-emerald-400" />
                            ) : (
                                <TrendingDown className="size-8 text-rose-600 dark:text-rose-400" />
                            )}
                            <div>
                                <div className="text-muted-foreground text-xs tracking-wide uppercase">
                                    Batch{' '}
                                    {trip.profit >= 0 ? 'Nafa' : 'Nuqsaan'}
                                </div>
                                <div
                                    className={`font-mono text-3xl font-bold tabular-nums ${trip.profit >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}
                                >
                                    {money(trip.profit)}
                                </div>
                            </div>
                        </div>
                        <div className="flex gap-6 text-sm">
                            <div>
                                <div className="text-muted-foreground text-xs uppercase">
                                    Bikri
                                </div>
                                <div className="font-mono tabular-nums">
                                    {money(trip.sale_amount ?? 0)}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground text-xs uppercase">
                                    Landed cost (COGS)
                                </div>
                                <div className="font-mono tabular-nums">
                                    {money(trip.cogs_total ?? 0)}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground text-xs uppercase">
                                    Margin
                                </div>
                                <div className="font-mono tabular-nums">
                                    {trip.sale_amount
                                        ? (
                                              (trip.profit / trip.sale_amount) *
                                              100
                                          ).toFixed(1)
                                        : '0.0'}
                                    %
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {/* Sold-to breakdown (per customer) */}
                {trip.status === 'settled' && trip.sales.length > 0 && (
                    <div>
                        <h2 className="text-muted-foreground mb-2 text-sm font-semibold tracking-wide uppercase">
                            Bika in ko ({trip.sales.length}{' '}
                            {trip.sales.length === 1 ? 'gaahk' : 'gaahk'})
                        </h2>
                        <div className="overflow-x-auto rounded-xl border">
                            <table className="w-full min-w-[520px] text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                        <th className="text-left">Gahak</th>
                                        <th className="w-24 text-right">
                                            Tadaad
                                        </th>
                                        <th className="w-32 text-right">
                                            Bikri
                                        </th>
                                        <th className="w-32 text-right">
                                            Lagat
                                        </th>
                                        <th className="w-32 text-right">
                                            Nafa/Nuqsaan
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {trip.sales.map((s, i) => (
                                        <tr
                                            key={i}
                                            className="[&>td]:px-4 [&>td]:py-2"
                                        >
                                            <td>{s.customer}</td>
                                            <td className="text-right font-mono tabular-nums">
                                                {money(s.quantity)}
                                            </td>
                                            <td className="text-right font-mono tabular-nums">
                                                {money(s.amount)}
                                            </td>
                                            <td className="text-right font-mono tabular-nums">
                                                {money(s.cost)}
                                            </td>
                                            <td
                                                className={`text-right font-mono tabular-nums ${s.profit >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}
                                            >
                                                {money(s.profit)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <p className="text-muted-foreground mt-2 text-xs">
                            Har gaahk ki bikri uske udhaar mein chadh jaati hai
                            — dekhne ke liye uska{' '}
                            <strong>Customer Khata</strong> kholein.
                        </p>
                    </div>
                )}

                {/* Cost summary */}
                <div className="grid gap-3 sm:grid-cols-4">
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Maal ki lagat
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(trip.goods_cost)}
                        </div>
                        <div className="text-muted-foreground text-xs">
                            {money(trip.quantity)} × {money(trip.goods_rate)}
                        </div>
                    </div>
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Logistics
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(trip.logistics_cost)}
                        </div>
                        <div className="text-muted-foreground text-xs">
                            {trip.steps.length} legs
                        </div>
                    </div>
                    <div className="bg-muted/30 rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Kul landed cost
                        </div>
                        <div className="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {money(trip.total_cost)}
                        </div>
                    </div>
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs uppercase">
                            Lagat / unit
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(trip.cost_per_unit)}
                        </div>
                        <div className="text-muted-foreground text-xs">
                            {money(trip.quantity)} unit · {trip.packages}{' '}
                            boriyan
                        </div>
                    </div>
                </div>

                {/* Journey */}
                <div>
                    <h2 className="text-muted-foreground mb-2 text-sm font-semibold tracking-wide uppercase">
                        Safar — {trip.packages} boriyan · {money(trip.quantity)}{' '}
                        unit
                    </h2>
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full min-w-[760px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                    <th className="w-10">#</th>
                                    <th className="w-28">Qism</th>
                                    <th>Tafseel</th>
                                    <th className="w-28">Jagah</th>
                                    <th className="w-28">Truck</th>
                                    <th className="w-32 text-right">
                                        Basis / rate
                                    </th>
                                    <th className="w-28 text-right">Raqam</th>
                                    <th className="w-24">Halat</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {/* Goods as the first row of the journey */}
                                <tr className="bg-muted/20 [&>td]:px-3 [&>td]:py-2">
                                    <td className="text-muted-foreground">1</td>
                                    <td className="capitalize">
                                        {trip.source}
                                    </td>
                                    <td>
                                        {trip.source === 'purchase'
                                            ? 'Maal ki kharidari'
                                            : 'Production ka maal'}
                                        {trip.supplier
                                            ? ` · ${trip.supplier}`
                                            : ''}
                                    </td>
                                    <td>{trip.origin ?? '—'}</td>
                                    <td className="font-mono text-xs">
                                        {trip.vehicle_no ?? '—'}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(trip.goods_rate)}/unit
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(trip.goods_cost)}
                                    </td>
                                    <td>
                                        <Badge
                                            variant="secondary"
                                            className={
                                                statusStyle[
                                                    trip.status === 'draft'
                                                        ? 'draft'
                                                        : 'posted'
                                                ]
                                            }
                                        >
                                            {trip.status === 'draft'
                                                ? 'baaki'
                                                : 'ho gaya'}
                                        </Badge>
                                    </td>
                                </tr>
                                {trip.steps.map((s) => (
                                    <tr
                                        key={s.sequence}
                                        className="[&>td]:px-3 [&>td]:py-2"
                                    >
                                        <td className="text-muted-foreground">
                                            {s.sequence + 1}
                                        </td>
                                        <td className="capitalize">
                                            {s.type.replace('_', ' ')}
                                        </td>
                                        <td>{s.label ?? '—'}</td>
                                        <td>{s.location ?? '—'}</td>
                                        <td className="font-mono text-xs">
                                            {s.vehicle_no ?? '—'}
                                        </td>
                                        <td className="text-right font-mono text-xs tabular-nums">
                                            {money(s.rate)}{' '}
                                            <span className="text-muted-foreground">
                                                {basisLabel[s.basis] ?? s.basis}
                                            </span>
                                        </td>
                                        <td className="text-right font-mono tabular-nums">
                                            {money(s.amount)}
                                        </td>
                                        <td>
                                            <Badge
                                                variant="secondary"
                                                className={
                                                    s.status === 'done'
                                                        ? statusStyle.posted
                                                        : statusStyle.draft
                                                }
                                            >
                                                {s.status === 'done'
                                                    ? 'ho gaya'
                                                    : 'baaki'}
                                            </Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot className="border-t font-medium">
                                <tr className="[&>td]:px-3 [&>td]:py-2.5">
                                    <td
                                        colSpan={6}
                                        className="text-muted-foreground text-right"
                                    >
                                        Kul landed cost
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(trip.total_cost)}
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
                {trip.memo && (
                    <p className="text-muted-foreground text-sm">
                        Note: {trip.memo}
                    </p>
                )}
            </div>
        </>
    );
}
