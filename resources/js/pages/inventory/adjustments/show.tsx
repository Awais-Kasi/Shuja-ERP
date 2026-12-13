import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { CancelDialog, CancelledBanner } from '@/components/cancel-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { adjustmentReasonLabel, statusLabel } from '@/lib/labels';

type Line = {
    item: string;
    warehouse: string;
    quantity: number;
    rate: number;
    description: string | null;
};

type Adjustment = {
    id: number;
    number: string | null;
    date: string;
    reason: string;
    memo: string | null;
    status: string;
    offset_account: string | null;
    journal_id: number | null;
    can_cancel?: boolean;
    cancelled_at?: string | null;
    cancel_journal_id?: number | null;
    cancel_journal?: string | null;
    lines: Line[];
};

export default function ShowAdjustment({
    adjustment,
}: {
    adjustment: Adjustment;
}) {
    const { mode } = useAppMode();
    const { can } = usePermissions();
    const simple = mode === 'simple';

    return (
        <>
            <Head title={`Stock Durusti ${adjustment.number ?? ''}`} />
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
                                href="/inventory/adjustments"
                                aria-label="Wapas"
                                title="Wapas"
                            >
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                Stock Durusti {adjustment.number}
                                <Badge variant="secondary">
                                    {statusLabel(adjustment.status)}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {adjustmentReasonLabel(adjustment.reason)} ·{' '}
                                {adjustment.date}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {!simple && adjustment.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${adjustment.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {adjustment.can_cancel &&
                            can('inventory.adjustment.create') && (
                                <CancelDialog
                                    url={`/inventory/adjustments/${adjustment.id}/cancel`}
                                    title={`Stock durusti ${adjustment.number ?? ''} cancel karein?`}
                                    body={
                                        <p>
                                            Har line ulti ho jayegi: jo maal
                                            barhaya tha woh nikal jayega, jo
                                            ghataya tha woh wapas aa jayega.
                                            Agar barhaya hua maal bik chuka hai
                                            to cancel nahi hoga.
                                        </p>
                                    }
                                />
                            )}
                    </div>
                </div>
                {adjustment.status === 'cancelled' && (
                    <CancelledBanner
                        message="Yeh stock durusti cancel ho chuki hai"
                        date={adjustment.cancelled_at}
                        voucher={adjustment.cancel_journal}
                        voucherId={adjustment.cancel_journal_id}
                        showVoucher={!simple}
                    />
                )}

                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 sm:grid-cols-3">
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Wajah
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {adjustmentReasonLabel(adjustment.reason)}
                        </dd>
                    </div>
                    {!simple && (
                        <div>
                            <dt className="text-muted-foreground text-xs uppercase">
                                Dusra Khata
                            </dt>
                            <dd className="mt-0.5 text-sm">
                                {adjustment.offset_account ?? '—'}
                            </dd>
                        </div>
                    )}
                    <div className={simple ? 'sm:col-span-2' : ''}>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Note
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {adjustment.memo ?? '—'}
                        </dd>
                    </div>
                </dl>

                {/* Phone: one card per line */}
                <div className="space-y-2 md:hidden">
                    {adjustment.lines.map((l, i) => (
                        <div
                            key={i}
                            className="bg-card rounded-xl border p-3 text-sm shadow-sm"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="font-medium">{l.item}</div>
                                    <div className="text-muted-foreground mt-0.5 text-xs">
                                        Godown: {l.warehouse} · Rate{' '}
                                        {money(l.rate)}
                                    </div>
                                    {l.description && (
                                        <div className="text-muted-foreground mt-0.5 text-xs">
                                            {l.description}
                                        </div>
                                    )}
                                </div>
                                <div
                                    className={`shrink-0 font-mono font-semibold tabular-nums ${l.quantity < 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'}`}
                                >
                                    {l.quantity > 0 ? '+' : ''}
                                    {money(l.quantity)}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                {/* Computer: the table */}
                <div className="hidden overflow-x-auto rounded-xl border md:block">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Maal</th>
                                <th className="w-36">Godown</th>
                                <th className="w-32 text-right">Tadaad</th>
                                <th className="w-32 text-right">Rate</th>
                                <th>Tafseel</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {adjustment.lines.map((l, i) => (
                                <tr key={i}>
                                    <td className="px-4 py-2.5">{l.item}</td>
                                    <td className="px-4 py-2.5">
                                        {l.warehouse}
                                    </td>
                                    <td
                                        className={`px-4 py-2.5 text-right font-mono tabular-nums ${l.quantity < 0 ? 'text-rose-600 dark:text-rose-400' : ''}`}
                                    >
                                        {money(l.quantity)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(l.rate)}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {l.description ?? '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Plus (+) tadaad se stock barha, minus (−) tadaad se stock
                    kam hua.
                </p>
            </div>
        </>
    );
}
