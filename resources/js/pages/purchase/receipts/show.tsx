import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, ReceiptText } from 'lucide-react';
import { CancelDialog, CancelledBanner } from '@/components/cancel-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Line = { item: string; quantity: number; rate: number; amount: number };
type Receipt = {
    id: number;
    number: string | null;
    date: string;
    supplier: string;
    warehouse: string;
    status: string;
    billed: boolean;
    memo: string | null;
    journal_id: number | null;
    total_value: number;
    can_cancel?: boolean;
    bill?: { id: number; number: string } | null;
    cancelled_at?: string | null;
    cancel_journal_id?: number | null;
    cancel_journal?: string | null;
    lines: Line[];
};

export default function ShowReceipt({ receipt }: { receipt: Receipt }) {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const posted = receipt.status === 'posted';
    return (
        <>
            <Head title={`Maal ki Rasid ${receipt.number ?? ''}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button
                            asChild
                            variant="ghost"
                            size="icon"
                            aria-label="Wapas — saari rasidein"
                            title="Wapas — saari rasidein"
                        >
                            <Link href="/purchase/receipts">
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                                {receipt.number}
                                <Badge variant="secondary">
                                    {statusLabel(receipt.status)}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                Maal ki Rasid · {receipt.supplier} ·{' '}
                                {receipt.date}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {!simple && receipt.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${receipt.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {posted && receipt.bill && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/purchase/bills/${receipt.bill.id}`}
                                >
                                    <ReceiptText className="size-4" /> Bill{' '}
                                    {receipt.bill.number}
                                </Link>
                            </Button>
                        )}
                        {posted &&
                            can('purchase.grn.create') &&
                            (receipt.can_cancel || receipt.bill) && (
                                <CancelDialog
                                    url={`/purchase/receipts/${receipt.id}/cancel`}
                                    title={`Maal-aamad ${receipt.number ?? ''} cancel karein?`}
                                    body={
                                        <p>
                                            Yeh maal godown se nikal jayega
                                            (jaise supplier ko wapas chala
                                            gaya). Agar maal bik chuka ya
                                            istemal ho chuka hai to cancel nahi
                                            hoga.
                                        </p>
                                    }
                                    blocker={
                                        receipt.bill
                                            ? `Is maal ka bill ${receipt.bill.number} bana hua hai — pehle woh bill cancel karein (wahan "maal bhi wapas" chun sakte hain).`
                                            : undefined
                                    }
                                />
                            )}
                        {posted &&
                            !receipt.billed &&
                            can('purchase.bill.post') && (
                                <Button asChild className="h-11 md:h-9">
                                    <Link
                                        href={`/purchase/bills/create?goods_receipt_id=${receipt.id}`}
                                    >
                                        <ReceiptText className="size-4" /> Is ka
                                        Bill Banayein
                                    </Link>
                                </Button>
                            )}
                    </div>
                </div>
                {receipt.status === 'cancelled' && (
                    <CancelledBanner
                        message="Yeh maal-aamad cancel ho chuki hai"
                        date={receipt.cancelled_at}
                        voucher={receipt.cancel_journal}
                        voucherId={receipt.cancel_journal_id}
                        showVoucher={!simple}
                    />
                )}
                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 sm:grid-cols-4">
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Godown
                        </dt>
                        <dd className="mt-0.5 text-sm">{receipt.warehouse}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Bill bana?
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {receipt.billed ? 'Haan' : 'Abhi nahi'}
                        </dd>
                    </div>
                    <div className="sm:col-span-2">
                        <dt className="text-muted-foreground text-xs uppercase">
                            Note
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {receipt.memo ?? '—'}
                        </dd>
                    </div>
                </dl>
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Maal</th>
                                <th className="w-32 text-right">Tadaad</th>
                                <th className="w-32 text-right">Rate</th>
                                <th className="w-36 text-right">Raqam</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {receipt.lines.map((l, i) => (
                                <tr key={i}>
                                    <td className="px-4 py-2.5">{l.item}</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(l.quantity)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(l.rate)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(l.amount)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-2.5">
                                <td colSpan={3} className="text-right">
                                    Kul qeemat
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(receipt.total_value)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </>
    );
}
