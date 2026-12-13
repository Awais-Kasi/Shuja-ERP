import { Head, Link, router } from '@inertiajs/react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

type Row = {
    id: number;
    number: string;
    supplier_invoice_no: string | null;
    date: string;
    supplier: string;
    currency: string;
    subtotal: number;
    tax: number;
    total: number;
    base_total: number;
};

export default function PurchaseRegister({
    from,
    to,
    rows,
    total,
    count,
}: {
    from: string;
    to: string;
    rows: Row[];
    total: number;
    count: number;
}) {
    const setRange = (k: 'from' | 'to', v: string) =>
        router.get(
            window.location.pathname,
            { from: k === 'from' ? v : from, to: k === 'to' ? v : to },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    // Only a business that buys in more than one currency needs to see it.
    const showCurrency =
        new Set(rows.map((r) => r.currency)).size > 1 ||
        rows.some((r) => Math.abs(r.base_total - r.total) > 0.005);

    return (
        <>
            <Head title="Khareed ka Register" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Khareed ka Register
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {count} pakke bill · {from} se {to} tak
                        </p>
                    </div>
                    <div className="flex gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="pr-from" className="text-xs">
                                Se
                            </Label>
                            <Input
                                id="pr-from"
                                type="date"
                                value={from}
                                onChange={(e) =>
                                    setRange('from', e.target.value)
                                }
                                className="h-11 w-40 md:h-9"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="pr-to" className="text-xs">
                                Tak
                            </Label>
                            <Input
                                id="pr-to"
                                type="date"
                                value={to}
                                onChange={(e) => setRange('to', e.target.value)}
                                className="h-11 w-40 md:h-9"
                            />
                        </div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="text-left">Bill</th>
                                <th className="text-left">
                                    Supplier ki Parchi
                                </th>
                                <th className="text-left">Tareekh</th>
                                <th className="text-left">Supplier</th>
                                <th className="text-right">Raqam</th>
                                <th className="text-right">Tax</th>
                                <th className="text-right">Kul</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        In tareekhon mein koi khareed nahi.
                                    </td>
                                </tr>
                            )}
                            {rows.map((r, i) => (
                                <tr
                                    key={i}
                                    className="hover:bg-muted/40 [&>td]:px-4 [&>td]:py-2.5"
                                >
                                    <td className="font-mono text-xs">
                                        <Link
                                            href={`/purchase/bills/${r.id}`}
                                            className="text-primary inline-flex min-h-9 items-center underline-offset-2 hover:underline"
                                        >
                                            {r.number}
                                        </Link>
                                    </td>
                                    <td className="text-muted-foreground font-mono text-xs">
                                        {r.supplier_invoice_no ?? '—'}
                                    </td>
                                    <td className="font-mono text-xs">
                                        {r.date}
                                    </td>
                                    <td>{r.supplier}</td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(r.subtotal)}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(r.tax)}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(r.total)}
                                        {showCurrency && (
                                            <span className="text-muted-foreground ml-1 text-xs">
                                                {r.currency}
                                            </span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-3">
                                <td colSpan={6}>
                                    {showCurrency
                                        ? 'Kul (bunyadi currency mein)'
                                        : 'Kul'}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(total)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </>
    );
}
