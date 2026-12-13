import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Banknote,
    BookOpen,
    HandCoins,
    MessageCircle,
} from 'lucide-react';
import { useState } from 'react';
import { PhoneLink } from '@/components/phone-link';
import { ScreenHelp } from '@/components/screen-help';
import { usePermissions } from '@/hooks/use-permissions';
import { money, rupees, whatsappUrl } from '@/lib/format';

type Party = {
    id: number;
    code: string;
    name: string;
    phone: string | null;
    balance: number;
    last_date: string | null;
};

type Props = {
    receivables: Party[];
    payables: Party[];
    /** False for a login without purchase rights: no "Dena hai" card at all. */
    showPayables?: boolean;
};

type Tab = 'lena' | 'dena';

export default function Udhaar({
    receivables,
    payables,
    showPayables = true,
}: Props) {
    const [tab, setTab] = useState<Tab>('lena');
    const { can } = usePermissions();
    const company =
        (usePage().props as { tenant?: { current?: { name?: string } } }).tenant
            ?.current?.name ?? '';

    const lenaTotal = receivables.reduce((s, p) => s + p.balance, 0);
    const denaTotal = payables.reduce((s, p) => s + p.balance, 0);

    const rows = tab === 'lena' ? receivables : payables;
    const isLena = tab === 'lena';
    const canPay = can(
        isLena ? 'sales.receipt.manage' : 'purchase.payment.manage',
    );
    const canKhata = can(
        isLena ? 'sales.order.manage' : 'purchase.order.manage',
    );

    const payHref = (p: Party) =>
        isLena
            ? `/sales/receipts/create?party=${p.id}`
            : `/purchase/payments/create?party=${p.id}`;
    const khataHref = (p: Party) =>
        isLena
            ? `/sales/customer-ledger/${p.id}`
            : `/purchase/supplier-ledger/${p.id}`;
    const reminder = (p: Party) =>
        `Assalam o Alaikum ${p.name}, aap ke zimma humara baqaya Rs ${money(p.balance)} hai. Baraye meharbani ada karne ki zehmat karein. Shukriya.${company ? ` — ${company}` : ''}`;

    // The row actions, shared by the phone card and the computer table.
    const actions = (p: Party, big: boolean) => {
        const size = big ? 'h-11 px-3 text-sm' : 'px-2.5 py-1.5 text-xs';
        return (
            <>
                {canPay && (
                    <Link
                        href={payHref(p)}
                        title={
                            isLena
                                ? 'Is gahak se paisa aaya — likhein'
                                : 'Is supplier ko paisa diya — likhein'
                        }
                        className={`inline-flex items-center gap-1 rounded-lg font-semibold text-white ${size} ${isLena ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700'}`}
                    >
                        {isLena ? (
                            <HandCoins className="size-3.5" />
                        ) : (
                            <Banknote className="size-3.5" />
                        )}{' '}
                        {isLena ? 'Paisa Aaya' : 'Paisa Diya'}
                    </Link>
                )}
                {isLena && (
                    <a
                        href={whatsappUrl(p.phone, reminder(p))}
                        target="_blank"
                        rel="noopener noreferrer"
                        title="WhatsApp par yaad-dehani bhejein"
                        className={`inline-flex items-center gap-1 rounded-lg bg-emerald-500/10 font-medium text-emerald-700 hover:bg-emerald-500/20 dark:text-emerald-400 ${size}`}
                    >
                        <MessageCircle className="size-3.5" /> WhatsApp
                    </a>
                )}
                {canKhata && (
                    <Link
                        href={khataHref(p)}
                        className={`hover:bg-muted inline-flex items-center gap-1 rounded-lg border font-medium ${size}`}
                    >
                        <BookOpen className="size-3.5" /> Khata
                    </Link>
                )}
            </>
        );
    };

    const amountClass = isLena
        ? 'text-emerald-700 dark:text-emerald-300'
        : 'text-rose-700 dark:text-rose-300';
    const emptyText = isLena
        ? 'Kisi gahak ka baqaya nahi. 🎉'
        : 'Kisi supplier ka baqaya nahi. 🎉';

    return (
        <>
            <Head title="Udhaar (Lena / Dena)" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight">
                        Udhaar (Lena / Dena)
                    </h1>
                </div>

                <ScreenHelp>
                    Yahan aik nazar mein dekhein: <b>Lena hai</b> (jin gahak ne
                    aap ko paisa dena hai) aur <b>Dena hai</b> (jin supplier ko
                    aap ne paisa dena hai). Sab se bara baqaya upar. Phone
                    number dabayein to call lag jayegi, aur <b>WhatsApp</b>{' '}
                    button se gahak ko yaad-dehani bhej sakte hain.
                </ScreenHelp>

                {/* Totals */}
                <div className="grid gap-4 sm:grid-cols-2">
                    <button
                        type="button"
                        onClick={() => setTab('lena')}
                        aria-pressed={isLena}
                        className={`rounded-2xl border p-5 text-left shadow-sm transition-all ${isLena ? 'ring-2 ring-emerald-500' : 'hover:-translate-y-0.5 hover:shadow-md'}`}
                    >
                        <div className="flex items-center gap-2 text-sm font-medium text-emerald-600 dark:text-emerald-400">
                            <ArrowDownLeft className="size-4" /> Lena hai
                            (Gahak)
                        </div>
                        <div className="mt-2 font-mono text-2xl font-bold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {rupees(lenaTotal)}
                        </div>
                        <div className="text-muted-foreground mt-1 text-xs">
                            {receivables.length} gahak
                        </div>
                    </button>
                    {showPayables && (
                        <button
                            type="button"
                            onClick={() => setTab('dena')}
                            aria-pressed={!isLena}
                            className={`rounded-2xl border p-5 text-left shadow-sm transition-all ${!isLena ? 'ring-2 ring-rose-500' : 'hover:-translate-y-0.5 hover:shadow-md'}`}
                        >
                            <div className="flex items-center gap-2 text-sm font-medium text-rose-600 dark:text-rose-400">
                                <ArrowUpRight className="size-4" /> Dena hai
                                (Supplier)
                            </div>
                            <div className="mt-2 font-mono text-2xl font-bold text-rose-700 tabular-nums dark:text-rose-300">
                                {rupees(denaTotal)}
                            </div>
                            <div className="text-muted-foreground mt-1 text-xs">
                                {payables.length} supplier
                            </div>
                        </button>
                    )}
                </div>

                {/* Phone: one card per party */}
                <div className="space-y-2 md:hidden print:hidden">
                    {rows.length === 0 && (
                        <div className="text-muted-foreground rounded-2xl border px-4 py-10 text-center text-sm">
                            {emptyText}
                        </div>
                    )}
                    {rows.map((p) => (
                        <div
                            key={p.id}
                            className="bg-card rounded-2xl border p-3 shadow-sm"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="truncate font-medium">
                                        {p.name}
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        Aakhri lain-dain: {p.last_date ?? '—'}
                                    </div>
                                </div>
                                <div
                                    className={`font-mono text-lg font-bold tabular-nums ${amountClass}`}
                                >
                                    {money(p.balance)}
                                </div>
                            </div>
                            <div className="mt-1 text-sm">
                                <PhoneLink
                                    phone={p.phone}
                                    showWhatsapp={!isLena}
                                />
                            </div>
                            <div className="mt-2 flex flex-wrap gap-2">
                                {actions(p, true)}
                            </div>
                        </div>
                    ))}
                    {rows.length > 0 && (
                        <div className="bg-muted/40 flex justify-between rounded-2xl border px-4 py-3 font-semibold">
                            <span>Kul</span>
                            <span className="font-mono tabular-nums">
                                {money(isLena ? lenaTotal : denaTotal)}
                            </span>
                        </div>
                    )}
                </div>

                {/* Computer: table */}
                <div className="bg-card hidden overflow-hidden rounded-2xl border shadow-sm md:block print:block">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-left text-xs tracking-wide uppercase">
                                <tr>
                                    <th className="px-4 py-3 font-medium">
                                        Naam
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Phone
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Aakhri lain-dain
                                    </th>
                                    <th className="px-4 py-3 text-right font-medium">
                                        {isLena ? 'Lena hai' : 'Dena hai'}
                                    </th>
                                    <th className="px-4 py-3 text-right font-medium">
                                        Khata
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="text-muted-foreground px-4 py-10 text-center"
                                        >
                                            {emptyText}
                                        </td>
                                    </tr>
                                )}
                                {rows.map((p) => (
                                    <tr
                                        key={p.id}
                                        className="hover:bg-muted/40"
                                    >
                                        <td className="px-4 py-3">
                                            <div className="font-medium">
                                                {p.name}
                                            </div>
                                            <div className="text-muted-foreground font-mono text-xs">
                                                {p.code}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <PhoneLink
                                                phone={p.phone}
                                                showWhatsapp={!isLena}
                                            />
                                        </td>
                                        <td className="text-muted-foreground px-4 py-3 tabular-nums">
                                            {p.last_date ?? '—'}
                                        </td>
                                        <td
                                            className={`px-4 py-3 text-right font-mono font-semibold tabular-nums ${amountClass}`}
                                        >
                                            {money(p.balance)}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex items-center justify-end gap-2">
                                                {actions(p, false)}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            {rows.length > 0 && (
                                <tfoot className="bg-muted/40 font-semibold">
                                    <tr>
                                        <td className="px-4 py-3" colSpan={3}>
                                            Kul
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono tabular-nums">
                                            {money(
                                                isLena ? lenaTotal : denaTotal,
                                            )}
                                        </td>
                                        <td className="px-4 py-3" />
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </div>
                </div>
            </div>
        </>
    );
}
