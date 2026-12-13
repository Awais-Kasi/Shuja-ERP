import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, MessageCircle, Undo2 } from 'lucide-react';
import { useConfirm } from '@/components/confirm-dialog';
import { PhoneLink } from '@/components/phone-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money, whatsappUrl } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Alloc = { document_id: number; document: string | null; amount: number };
type Payment = {
    id: number;
    number: string | null;
    date: string;
    party: string | null;
    party_id: number | null;
    party_name: string | null;
    party_phone: string | null;
    party_balance: number | null;
    account: string;
    account_name: string;
    account_type: string | null;
    amount: number;
    currency: string | null;
    unapplied: number;
    reference: string | null;
    memo: string | null;
    status: string;
    journal_id: number | null;
    reversal_journal_id: number | null;
    reversal_journal: string | null;
    can_reverse: boolean;
    allocations: Alloc[];
};

export default function PaymentShow({
    direction,
    payment,
}: {
    direction: string;
    payment: Payment;
}) {
    const { can } = usePermissions();
    const confirm = useConfirm();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const receipt = direction === 'receive';
    const base = receipt ? '/sales/receipts' : '/purchase/payments';
    const perm = receipt ? 'sales.receipt.manage' : 'purchase.payment.manage';
    const page = usePage().props as {
        errors: Record<string, string>;
        tenant?: { current?: { name?: string; base_currency?: string } };
    };
    const errors = page.errors;
    const company = page.tenant?.current?.name ?? '';
    const baseCurrency = page.tenant?.current?.base_currency ?? 'PKR';
    const sym =
        !payment.currency || payment.currency === baseCurrency
            ? 'Rs'
            : payment.currency;
    const posted = payment.status === 'posted';
    const reversed = payment.status === 'reversed';
    const applied = payment.amount - payment.unapplied;
    const docLink = (id: number) =>
        receipt ? `/sales/invoices/${id}` : `/purchase/bills/${id}`;
    const canOpenDocs = can(
        receipt ? 'sales.invoice.post' : 'purchase.bill.post',
    );
    const khataLink =
        payment.party_id &&
        (receipt
            ? `/sales/customer-ledger/${payment.party_id}`
            : `/purchase/supplier-ledger/${payment.party_id}`);
    const canOpenKhata = can(
        receipt ? 'sales.order.manage' : 'purchase.order.manage',
    );

    const balance = payment.party_balance ?? 0;
    const balanceLine = receipt
        ? balance > 0.005
            ? `Ab aap ke zimma baqaya Rs ${money(balance)} hai.`
            : balance < -0.005
              ? `Aap ka advance Rs ${money(-balance)} humare paas jama hai.`
              : 'Ab aap ke zimma koi baqaya nahi.'
        : balance > 0.005
          ? `Ab humare zimma aap ka baqaya Rs ${money(balance)} hai.`
          : balance < -0.005
            ? `Aap ke paas humara advance Rs ${money(-balance)} jama hai.`
            : 'Ab humare zimma aap ka koi baqaya nahi.';
    const waText = [
        `Assalam o Alaikum ${payment.party_name ?? ''},`,
        receipt
            ? `Aap se ${sym} ${money(payment.amount)} wusool ho gaye — raseed ${payment.number ?? ''}, tareekh ${payment.date}.`
            : `Aap ko ${sym} ${money(payment.amount)} ada kar diye — voucher ${payment.number ?? ''}, tareekh ${payment.date}.`,
        payment.party_balance === null ? '' : balanceLine,
        `Shukriya.${company ? ` — ${company}` : ''}`,
    ]
        .filter(Boolean)
        .join('\n');

    const reverse = async () => {
        if (
            await confirm({
                title: 'Yeh entry wapas karein?',
                body: receipt
                    ? 'Yeh paisa aaya hi nahi samjha jayega: Cash/Bank se nikal jayega, gahak ka baqaya wapas barh jayega aur jo bill is se chuke the woh dobara khul jayenge.'
                    : 'Yeh paisa diya hi nahi samjha jayega: Cash/Bank mein wapas aa jayega, supplier ka baqaya wapas barh jayega aur jo bill is se chuke the woh dobara khul jayenge.',
                confirmLabel: 'Haan, wapas karein',
                cancelLabel: 'Nahi',
                destructive: true,
            })
        ) {
            router.post(
                `${base}/${payment.id}/reverse`,
                {},
                { preserveScroll: true },
            );
        }
    };

    const tiles = [
        { label: 'Raqam', value: `${sym} ${money(payment.amount)}` },
        { label: 'Billon mein laga', value: money(applied) },
        { label: 'Advance (peshgi)', value: money(payment.unapplied) },
        {
            label: 'Cash / Bank',
            value: simple ? payment.account_name : payment.account,
        },
    ];

    return (
        <>
            <Head
                title={`${receipt ? 'Paisa Aaya' : 'Paisa Diya'} ${payment.number ?? ''}`}
            />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button
                            variant="ghost"
                            size="icon"
                            className="size-11 md:size-9"
                            onClick={() => router.visit(base)}
                            aria-label="Wapas"
                            title="Wapas"
                        >
                            <ArrowLeft className="size-4" />
                        </Button>
                        <div>
                            <div className="text-muted-foreground text-xs font-medium">
                                {receipt
                                    ? 'Gahak se Paisa Aaya'
                                    : 'Supplier ko Paisa Diya'}
                            </div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                {payment.number}
                                <Badge
                                    variant="secondary"
                                    className={
                                        reversed
                                            ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400'
                                            : 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    }
                                >
                                    {statusLabel(payment.status)}
                                </Badge>
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {(simple
                                    ? payment.party_name
                                    : payment.party) ?? '—'}{' '}
                                · {payment.date}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {posted && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 border-emerald-300 text-emerald-700 hover:text-emerald-800 md:h-9 dark:text-emerald-400"
                            >
                                <a
                                    href={whatsappUrl(
                                        payment.party_phone,
                                        waText,
                                    )}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <MessageCircle className="size-4" />{' '}
                                    WhatsApp par raseed bhejein
                                </a>
                            </Button>
                        )}
                        {!simple && payment.journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${payment.journal_id}`}
                                >
                                    Voucher Dekhein
                                </Link>
                            </Button>
                        )}
                        {!simple && payment.reversal_journal_id && (
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link
                                    href={`/accounting/journals/${payment.reversal_journal_id}`}
                                >
                                    <Undo2 className="size-4" />{' '}
                                    {payment.reversal_journal}
                                </Link>
                            </Button>
                        )}
                        {payment.can_reverse && can(perm) && (
                            <Button
                                onClick={reverse}
                                variant="outline"
                                className="h-11 text-rose-600 hover:text-rose-700 md:h-9"
                            >
                                <Undo2 className="size-4" /> Galti? Wapas karein
                            </Button>
                        )}
                    </div>
                </div>
                {errors.reversal && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        {errors.reversal}
                    </div>
                )}
                {reversed && (
                    <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
                        Yeh entry wapas ho chuki hai — is ka paisa hisaab mein
                        shamil nahi.
                    </div>
                )}

                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-4">
                    {tiles.map((t) => (
                        <div
                            key={t.label}
                            className="bg-card rounded-xl border p-4"
                        >
                            <div className="text-muted-foreground text-xs font-medium">
                                {t.label}
                            </div>
                            <div className="mt-1 font-mono text-lg font-semibold break-words tabular-nums">
                                {t.value}
                            </div>
                        </div>
                    ))}
                </div>

                <div className="text-muted-foreground flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                    <span className="inline-flex items-center gap-1.5">
                        Phone:{' '}
                        <PhoneLink
                            phone={payment.party_phone}
                            showWhatsapp={false}
                        />
                    </span>
                    {payment.reference && (
                        <span>
                            Cheque / Parchi:{' '}
                            <span className="text-foreground font-medium">
                                {payment.reference}
                            </span>
                        </span>
                    )}
                    {payment.memo && (
                        <span>
                            Note:{' '}
                            <span className="text-foreground font-medium">
                                {payment.memo}
                            </span>
                        </span>
                    )}
                    {khataLink && canOpenKhata && (
                        <Link
                            href={khataLink}
                            className="text-primary underline-offset-2 hover:underline"
                        >
                            {payment.party_name ?? ''} ka Khata dekhein
                        </Link>
                    )}
                </div>

                {/* A reversed entry paid no bill any more — nothing to list. */}
                {!reversed && (
                    <div>
                        <h2 className="text-muted-foreground mb-2 text-sm font-semibold">
                            Kin billon mein laga
                        </h2>
                        {payment.allocations.length === 0 ? (
                            <p className="text-muted-foreground rounded-xl border border-dashed px-4 py-6 text-center text-sm">
                                Poori raqam advance (peshgi) mein rakhi hai —
                                kisi bill mein nahi lagi.
                            </p>
                        ) : (
                            <div className="overflow-hidden rounded-xl border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/50 text-muted-foreground">
                                        <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                            <th className="text-left">
                                                Bill No.
                                            </th>
                                            <th className="text-right">
                                                Raqam
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {payment.allocations.map((a, i) => (
                                            <tr
                                                key={i}
                                                className="[&>td]:px-4 [&>td]:py-2.5"
                                            >
                                                <td className="font-mono text-xs">
                                                    {a.document &&
                                                    canOpenDocs ? (
                                                        <Link
                                                            href={docLink(
                                                                a.document_id,
                                                            )}
                                                            className="text-primary inline-flex min-h-9 items-center underline-offset-2 hover:underline"
                                                        >
                                                            {a.document}
                                                        </Link>
                                                    ) : (
                                                        (a.document ?? '—')
                                                    )}
                                                </td>
                                                <td className="text-right font-mono tabular-nums">
                                                    {money(a.amount)}
                                                </td>
                                            </tr>
                                        ))}
                                        {payment.unapplied > 0.0001 && (
                                            <tr className="text-muted-foreground [&>td]:px-4 [&>td]:py-2.5">
                                                <td>
                                                    Baqi raqam advance mein
                                                    rakhi hai.
                                                </td>
                                                <td className="text-right font-mono tabular-nums">
                                                    {money(payment.unapplied)}
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}
