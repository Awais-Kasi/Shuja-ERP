import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { CancelDialog, CancelledBanner } from '@/components/cancel-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Line = { label: string; quantity: number; rate: number; amount: number };
type Bill = {
    id: number;
    number: string | null;
    supplier_invoice_no: string | null;
    date: string;
    due_date: string | null;
    supplier: string;
    status: string;
    subtotal: number;
    tax_amount: number;
    total: number;
    supplier_id?: number;
    amount_paid?: number;
    balance?: number;
    journal_id: number | null;
    can_cancel?: boolean;
    cancelled_at?: string | null;
    cancel_journal_id?: number | null;
    cancel_journal?: string | null;
    open_returns?: string[];
    payments?: {
        id: number;
        number: string;
        amount: number;
        only_this_bill: boolean;
    }[];
    receipt?: {
        id: number;
        number: string;
        status: string;
        goods_in_stock?: boolean;
    } | null;
    lines: Line[];
};

export default function ShowBill({ bill }: { bill: Bill }) {
    const { mode } = useAppMode();
    const { can } = usePermissions();
    const simple = mode === 'simple';
    const cancelled = bill.status === 'cancelled';
    const payments = bill.payments ?? [];
    const ownPayments = payments.filter((p) => p.only_this_bill);
    const openReturns = bill.open_returns ?? [];
    const receipt = bill.receipt?.status === 'posted' ? bill.receipt : null;

    const cancelOptions = [
        ...(receipt
            ? [
                  {
                      key: 'cancel_receipt',
                      label: `Maal-aamad ${receipt.number} bhi cancel karein (maal wapas)`,
                      hint: receipt.goods_in_stock
                          ? 'Jab maal supplier ko wapas chala gaya ho, ya khareed hi galti thi. Maal stock se nikal jayega.'
                          : 'Is maal mein se kuch istemal ya farokht ho chuka hai — yeh nishan lagaya to cancel nahi hoga. Sirf bill cancel karne ke liye khaali chhorein.',
                      // Only ticked when all of it is still in the godown.
                      defaultChecked: receipt.goods_in_stock ?? false,
                  },
              ]
            : []),
        ...(ownPayments.length > 0
            ? [
                  {
                      key: 'undo_payments',
                      label: `Adaigi ${ownPayments.map((p) => p.number).join(', ')} bhi wapas karein`,
                      hint: 'Jab supplier ne paisa wapas kar diya ho, ya galti se likha gaya ho — Cash/Bank mein wapas aa jayega.',
                      defaultChecked: true,
                  },
              ]
            : []),
    ];

    return (
        <>
            <Head title={`Khareed Bill ${bill.number ?? ''}`} />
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
                                href="/purchase/bills"
                                aria-label="Wapas"
                                title="Wapas"
                            >
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                Khareed Bill {bill.number}
                                <Badge variant="secondary">
                                    {statusLabel(bill.status)}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {bill.supplier} · {bill.date}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {!simple && bill.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${bill.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {bill.can_cancel && can('purchase.bill.post') && (
                            <CancelDialog
                                url={`/purchase/bills/${bill.id}/cancel`}
                                title={`Khareed bill ${bill.number ?? ''} cancel karein?`}
                                body={
                                    <>
                                        <p>
                                            Supplier ka udhaar (Dena hai) is
                                            bill jitna kam ho jayega aur bill
                                            "Cancel" ho jayega.
                                        </p>
                                        {receipt && (
                                            <p>
                                                Neeche wala nishan hata dein to
                                                maal godown mein hi rahega — us
                                                ka naya bill ban sakta hai.
                                            </p>
                                        )}
                                        {payments.length > 0 && (
                                            <p>
                                                Is bill par{' '}
                                                <b>
                                                    Rs{' '}
                                                    {money(
                                                        payments.reduce(
                                                            (t, p) =>
                                                                t + p.amount,
                                                            0,
                                                        ),
                                                    )}
                                                </b>{' '}
                                                diya ja chuka hai — woh supplier
                                                ke paas advance ban kar rahega,
                                                ya neeche chunein.
                                            </p>
                                        )}
                                    </>
                                }
                                blocker={
                                    openReturns.length > 0
                                        ? `Is bill ki wapsi (${openReturns.join(', ')}) pehle cancel karein — phir bill cancel hoga.`
                                        : undefined
                                }
                                options={cancelOptions}
                            />
                        )}
                    </div>
                </div>
                {cancelled && (
                    <CancelledBanner
                        message="Yeh khareed bill cancel ho chuka hai"
                        date={bill.cancelled_at}
                        voucher={bill.cancel_journal}
                        voucherId={bill.cancel_journal_id}
                        showVoucher={!simple}
                    />
                )}
                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 sm:grid-cols-4">
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Supplier ki Parchi No.
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {bill.supplier_invoice_no ?? '—'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Paisa Dene ki Tareekh
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {bill.due_date ?? '—'}
                        </dd>
                    </div>
                </dl>
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Maal / Khata</th>
                                <th className="w-32 text-right">Tadaad</th>
                                <th className="w-32 text-right">Rate</th>
                                <th className="w-36 text-right">Raqam</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {bill.lines.map((l, i) => (
                                <tr key={i}>
                                    <td className="px-4 py-2.5">{l.label}</td>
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
                    </table>
                </div>
                {bill.status === 'posted' && (
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <div className="rounded-xl border p-3">
                            <div className="text-muted-foreground text-xs">
                                Kul bill
                            </div>
                            <div className="font-mono text-lg font-semibold tabular-nums">
                                Rs {money(bill.total)}
                            </div>
                        </div>
                        <div className="rounded-xl border p-3">
                            <div className="text-muted-foreground text-xs">
                                Diya ja chuka
                            </div>
                            <div className="font-mono text-lg font-semibold text-emerald-600 tabular-nums">
                                Rs {money(bill.amount_paid ?? 0)}
                            </div>
                        </div>
                        <div className="col-span-2 rounded-xl border p-3 sm:col-span-1">
                            <div className="text-muted-foreground text-xs">
                                Baqi (dena hai)
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="font-mono text-lg font-semibold text-rose-600 tabular-nums">
                                    Rs {money(bill.balance ?? 0)}
                                </span>
                                {(bill.balance ?? 0) > 0.005 &&
                                    bill.supplier_id &&
                                    can('purchase.payment.manage') && (
                                        <Button
                                            asChild
                                            size="sm"
                                            className="h-11 md:h-8"
                                        >
                                            <Link
                                                href={`/purchase/payments/create?party=${bill.supplier_id}`}
                                            >
                                                Paisa Dein
                                            </Link>
                                        </Button>
                                    )}
                            </div>
                        </div>
                    </div>
                )}
                <div className="flex flex-col items-end gap-1.5 text-sm">
                    <div className="flex w-full max-w-64 justify-between">
                        <span className="text-muted-foreground">Raqam</span>
                        <span className="font-mono tabular-nums">
                            {money(bill.subtotal)}
                        </span>
                    </div>
                    {bill.tax_amount > 0 && (
                        <div className="flex w-full max-w-64 justify-between">
                            <span className="text-muted-foreground">Tax</span>
                            <span className="font-mono tabular-nums">
                                {money(bill.tax_amount)}
                            </span>
                        </div>
                    )}
                    <div className="flex w-full max-w-64 justify-between border-t pt-1.5 text-base font-semibold">
                        <span>Kul</span>
                        <span className="font-mono tabular-nums">
                            {money(bill.total)}
                        </span>
                    </div>
                </div>
            </div>
        </>
    );
}
