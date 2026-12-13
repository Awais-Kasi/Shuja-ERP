import { Head, router } from '@inertiajs/react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

type Row = {
    number: string;
    date: string;
    customer: string;
    currency: string;
    subtotal: number;
    tax: number;
    total: number;
    base_total: number;
    /** A minus row: the bill was cancelled on this date. */
    cancel?: boolean;
};

export default function SalesRegister({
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

    // Only a business that bills in more than one currency needs to see it.
    const showCurrency =
        new Set(rows.map((r) => r.currency)).size > 1 ||
        rows.some((r) => Math.abs(r.base_total - r.total) > 0.005);

    return (
        <>
            <Head title="Bikri ka Register" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Bikri ka Register
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {count} bill · {from} se {to} tak · baad mein cancel
                            hua bill minus mein dikhta hai
                        </p>
                    </div>
                    <div className="flex gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="sr-from" className="text-xs">
                                Se
                            </Label>
                            <Input
                                id="sr-from"
                                type="date"
                                value={from}
                                onChange={(e) =>
                                    setRange('from', e.target.value)
                                }
                                className="h-11 w-40 md:h-9"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="sr-to" className="text-xs">
                                Tak
                            </Label>
                            <Input
                                id="sr-to"
                                type="date"
                                value={to}
                                onChange={(e) => setRange('to', e.target.value)}
                                className="h-11 w-40 md:h-9"
                            />
                        </div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[720px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="text-left">Bill</th>
                                <th className="text-left">Tareekh</th>
                                <th className="text-left">Gahak</th>
                                <th className="text-right">Raqam</th>
                                <th className="text-right">Tax</th>
                                <th className="text-right">Kul</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        In tareekhon mein koi bikri nahi.
                                    </td>
                                </tr>
                            )}
                            {rows.map((r, i) => (
                                <tr
                                    key={i}
                                    className={`hover:bg-muted/40 [&>td]:px-4 [&>td]:py-2.5 ${r.cancel ? 'text-rose-600 dark:text-rose-400' : ''}`}
                                >
                                    <td className="font-mono text-xs">
                                        {r.number}
                                        {r.cancel && (
                                            <span className="ml-1 font-sans">
                                                (cancel)
                                            </span>
                                        )}
                                    </td>
                                    <td className="font-mono text-xs">
                                        {r.date}
                                    </td>
                                    <td>{r.customer}</td>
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
                                <td colSpan={5}>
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
