import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Undo2 } from 'lucide-react';
import { useConfirm } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Line = { item: string; quantity: number; rate: number; amount: number };
type R = {
    id: number;
    number: string | null;
    date: string;
    customer: string;
    warehouse: string;
    invoice: string | null;
    status: string;
    subtotal: number;
    tax_amount: number;
    total: number;
    journal_id: number | null;
    reversal_journal_id: number | null;
    reversal_journal: string | null;
    can_reverse: boolean;
    lines: Line[];
};

export default function SalesReturnShow({ salesReturn }: { salesReturn: R }) {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const confirm = useConfirm();
    const { errors } = usePage().props as { errors: Record<string, string> };

    const reverse = async () => {
        if (
            await confirm({
                title: 'Yeh wapsi cancel karein?',
                body: "Maal dobara stock se nikal jayega aur gahak ka baqaya pehle jaisa ho jayega. Record mitega nahi — 'Wapas' likha rahega.",
                confirmLabel: 'Haan, wapas karein',
                cancelLabel: 'Nahi',
                destructive: true,
            })
        ) {
            router.post(
                `/sales/returns/${salesReturn.id}/reverse`,
                {},
                { preserveScroll: true },
            );
        }
    };

    return (
        <>
            <Head title={`Gahak se Wapsi ${salesReturn.number ?? ''}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button
                            asChild
                            variant="ghost"
                            size="icon"
                            className="size-11 md:size-9"
                        >
                            <Link
                                href="/sales/returns"
                                aria-label="Wapas"
                                title="Wapas"
                            >
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                Gahak se Wapsi {salesReturn.number}
                                <Badge
                                    variant="secondary"
                                    className={
                                        salesReturn.status === 'reversed'
                                            ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400'
                                            : 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    }
                                >
                                    {statusLabel(salesReturn.status)}
                                </Badge>
                            </h1>
                            {salesReturn.invoice && (
                                <p className="text-sm font-medium">
                                    Bill {salesReturn.invoice} ki wapsi
                                </p>
                            )}
                            <p className="text-muted-foreground text-sm">
                                {salesReturn.customer} · {salesReturn.date} ·
                                Godown: {salesReturn.warehouse}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {!simple && salesReturn.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${salesReturn.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {!simple && salesReturn.reversal_journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${salesReturn.reversal_journal_id}`}
                                >
                                    <Undo2 className="size-4" /> Ulta Voucher{' '}
                                    {salesReturn.reversal_journal}
                                </Link>
                            </Button>
                        )}
                        {salesReturn.can_reverse &&
                            can('sales.return.create') && (
                                <Button
                                    type="button"
                                    onClick={reverse}
                                    variant="outline"
                                    className="h-11 text-rose-600 hover:text-rose-700 md:h-9"
                                >
                                    <Undo2 className="size-4" /> Galti? Wapas
                                    karein
                                </Button>
                            )}
                    </div>
                </div>
                {errors.reversal && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        {errors.reversal}
                    </div>
                )}

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Maal</th>
                                <th className="text-right">Tadaad</th>
                                <th className="text-right">Rate</th>
                                <th className="text-right">Raqam</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {salesReturn.lines.map((l, i) => (
                                <tr
                                    key={i}
                                    className="[&>td]:px-4 [&>td]:py-2.5"
                                >
                                    <td>{l.item}</td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(l.quantity)}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(l.rate)}
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(l.amount)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2">
                            <tr className="[&>td]:px-4 [&>td]:py-1.5">
                                <td
                                    colSpan={3}
                                    className="text-muted-foreground text-right"
                                >
                                    Raqam
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(salesReturn.subtotal)}
                                </td>
                            </tr>
                            {salesReturn.tax_amount > 0 && (
                                <tr className="[&>td]:px-4 [&>td]:py-1.5">
                                    <td
                                        colSpan={3}
                                        className="text-muted-foreground text-right"
                                    >
                                        Tax
                                    </td>
                                    <td className="text-right font-mono tabular-nums">
                                        {money(salesReturn.tax_amount)}
                                    </td>
                                </tr>
                            )}
                            <tr className="font-semibold [&>td]:px-4 [&>td]:py-2.5">
                                <td colSpan={3} className="text-right">
                                    Kul wapsi
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(salesReturn.total)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                {salesReturn.status === 'posted' && (
                    <p className="text-muted-foreground text-xs">
                        Yeh raqam gahak ke khate se kam ho gayi hai, aur maal
                        wapas stock mein aa gaya hai.
                    </p>
                )}
                {salesReturn.status === 'reversed' && (
                    <p className="text-muted-foreground text-xs">
                        Yeh wapsi cancel ho chuki hai — maal dobara stock se
                        nikal gaya aur gahak ka baqaya pehle jaisa ho gaya.
                    </p>
                )}
            </div>
        </>
    );
}
