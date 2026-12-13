import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, MessageCircle, Printer } from 'lucide-react';
import { CancelDialog, CancelledBanner } from '@/components/cancel-dialog';
import { PhoneLink } from '@/components/phone-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money, whatsappUrl } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Line = { item: string; quantity: number; rate: number; amount: number };
type Invoice = {
    id: number;
    number: string | null;
    date: string;
    due_date: string | null;
    customer: string;
    customer_name?: string;
    customer_phone?: string | null;
    company_name?: string | null;
    warehouse: string;
    status: string;
    currency?: string;
    base_currency?: string | null;
    subtotal: number;
    tax_amount: number;
    total: number;
    amount_paid?: number;
    balance?: number;
    returned?: number;
    cogs_total: number;
    journal_id: number | null;
    can_cancel?: boolean;
    cancelled_at?: string | null;
    cancel_journal_id?: number | null;
    cancel_journal?: string | null;
    open_returns?: string[];
    payments?: BillPayment[];
    lines: Line[];
};

/** Money already tied to this bill (shown on the cancel dialog). */
type BillPayment = {
    id: number;
    number: string;
    amount: number;
    only_this_bill: boolean;
};

export default function ShowInvoice({ invoice }: { invoice: Invoice }) {
    const { mode } = useAppMode();
    const { can } = usePermissions();
    const simple = mode === 'simple';
    const cancelled = invoice.status === 'cancelled';
    const payments = invoice.payments ?? [];
    const ownReceipts = payments.filter((p) => p.only_this_bill);
    const openReturns = invoice.open_returns ?? [];
    const grossProfit = invoice.subtotal - invoice.cogs_total;
    const posted = invoice.status === 'posted';
    const paid = invoice.amount_paid ?? 0;
    const returned = invoice.returned ?? 0;
    const balance =
        invoice.balance ?? Math.max(0, invoice.total - paid - returned);
    const customerName = invoice.customer_name ?? invoice.customer;

    // 'Bill {n}: Rs {total}, baqi Rs {balance} — {company}'. A bill in
    // another currency (e.g. USD) names that currency instead of "Rs".
    const cur =
        invoice.currency &&
        invoice.base_currency &&
        invoice.currency !== invoice.base_currency
            ? invoice.currency
            : 'Rs';
    const waText = `Bill ${invoice.number ?? ''}: ${cur} ${money(invoice.total)}, baqi ${cur} ${money(balance)}${invoice.company_name ? ` — ${invoice.company_name}` : ''}`;

    return (
        <>
            <Head title={`Bill ${invoice.number ?? ''}`} />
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
                                href="/sales/invoices"
                                aria-label="Wapas"
                                title="Wapas"
                            >
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                Bill {invoice.number}
                                <Badge variant="secondary">
                                    {statusLabel(invoice.status)}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {customerName} · {invoice.date}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {posted && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 border-emerald-300 text-emerald-700 hover:bg-emerald-50 hover:text-emerald-800 md:h-9 dark:border-emerald-800 dark:text-emerald-400 dark:hover:bg-emerald-950"
                            >
                                <a
                                    href={whatsappUrl(
                                        invoice.customer_phone,
                                        waText,
                                    )}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    <MessageCircle className="size-4" />{' '}
                                    WhatsApp par bhejein
                                </a>
                            </Button>
                        )}
                        <Button
                            asChild
                            variant="outline"
                            className="h-11 md:h-9"
                        >
                            <a
                                href={`/sales/invoices/${invoice.id}/print`}
                                target="_blank"
                                rel="noopener"
                            >
                                <Printer className="size-4" /> Print / PDF
                            </a>
                        </Button>
                        {!simple && invoice.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${invoice.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {invoice.can_cancel && can('sales.invoice.post') && (
                            <CancelDialog
                                url={`/sales/invoices/${invoice.id}/cancel`}
                                title={`Bill ${invoice.number ?? ''} cancel karein?`}
                                body={
                                    <>
                                        <p>
                                            Bechaa hua maal wapas godown mein aa
                                            jayega, aur bikri, munafa aur gahak
                                            ka udhaar — sab pehle jaisa ho
                                            jayega.
                                        </p>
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
                                                aa chuka hai (
                                                {payments
                                                    .map((p) => p.number)
                                                    .join(', ')}
                                                ). Woh gahak ke khate mein
                                                advance ban kar rahega — ya
                                                neeche chunein.
                                            </p>
                                        )}
                                    </>
                                }
                                blocker={
                                    openReturns.length > 0
                                        ? `Is bill ki wapsi (${openReturns.join(', ')}) pehle cancel karein — phir bill cancel hoga.`
                                        : undefined
                                }
                                options={
                                    ownReceipts.length > 0
                                        ? [
                                              {
                                                  key: 'undo_receipts',
                                                  label: `Raseed ${ownReceipts.map((p) => p.number).join(', ')} bhi wapas karein`,
                                                  hint: 'Jab paisa gahak ko wapas de diya ho, ya galti se likha gaya ho — Cash/Bank se bhi nikal jayega.',
                                                  defaultChecked: true,
                                              },
                                          ]
                                        : []
                                }
                            />
                        )}
                    </div>
                </div>
                {cancelled && (
                    <CancelledBanner
                        message="Yeh bill cancel ho chuka hai"
                        date={invoice.cancelled_at}
                        voucher={invoice.cancel_journal}
                        voucherId={invoice.cancel_journal_id}
                        showVoucher={!simple}
                    />
                )}
                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 sm:grid-cols-4">
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Gahak ka Phone
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            <PhoneLink
                                phone={invoice.customer_phone}
                                message={waText}
                            />
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Godown
                        </dt>
                        <dd className="mt-0.5 text-sm">{invoice.warehouse}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Paisa Dene ki Tareekh
                        </dt>
                        <dd className="mt-0.5 text-sm">
                            {invoice.due_date ?? '—'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs uppercase">
                            Munafa
                        </dt>
                        <dd
                            className={`mt-0.5 font-mono text-sm font-semibold tabular-nums ${grossProfit >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}
                        >
                            {money(grossProfit)}
                            <span className="text-muted-foreground block text-xs font-normal">
                                Laagat {money(invoice.cogs_total)}
                            </span>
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
                            {invoice.lines.map((l, i) => (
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
                    </table>
                </div>
                <div className="flex flex-col items-end gap-1.5 text-sm">
                    <div className="flex w-full max-w-64 justify-between">
                        <span className="text-muted-foreground">Raqam</span>
                        <span className="font-mono tabular-nums">
                            {money(invoice.subtotal)}
                        </span>
                    </div>
                    {invoice.tax_amount > 0 && (
                        <div className="flex w-full max-w-64 justify-between">
                            <span className="text-muted-foreground">Tax</span>
                            <span className="font-mono tabular-nums">
                                {money(invoice.tax_amount)}
                            </span>
                        </div>
                    )}
                    <div className="flex w-full max-w-64 justify-between border-t pt-1.5 text-base font-semibold">
                        <span>Kul</span>
                        <span className="font-mono tabular-nums">
                            {money(invoice.total)}
                        </span>
                    </div>
                    {posted && invoice.amount_paid !== undefined && (
                        <>
                            <div className="flex w-full max-w-64 justify-between">
                                <span className="text-muted-foreground">
                                    Wusool
                                </span>
                                <span className="font-mono text-emerald-600 tabular-nums dark:text-emerald-400">
                                    {money(paid)}
                                </span>
                            </div>
                            {returned > 0.005 && (
                                <div className="flex w-full max-w-64 justify-between">
                                    <span className="text-muted-foreground">
                                        Wapsi (maal wapas aaya)
                                    </span>
                                    <span className="font-mono tabular-nums">
                                        {money(returned)}
                                    </span>
                                </div>
                            )}
                            <div className="flex w-full max-w-64 justify-between font-semibold">
                                <span>Baqi (Lena hai)</span>
                                <span
                                    className={`font-mono tabular-nums ${balance > 0.005 ? 'text-rose-600 dark:text-rose-400' : ''}`}
                                >
                                    {money(balance)}
                                </span>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </>
    );
}
