import { Head, Link, router, usePage } from '@inertiajs/react';
import { Banknote, HandCoins, Plus } from 'lucide-react';
import { type Paginated, Pagination } from '@/components/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Row = {
    id: number;
    number: string | null;
    date: string;
    party: string | null;
    account: string;
    account_code: string;
    amount: number;
    currency: string | null;
    status: string;
    allocations: number;
    documents: string[];
};

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

const badgeClass = (status: string) =>
    status === 'reversed'
        ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400'
        : 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400';

export default function PaymentsIndex({
    direction,
    payments,
}: {
    direction: string;
    payments: Paginated<Row>;
}) {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const baseCurrency =
        (usePage().props as { tenant?: { current?: { base_currency?: string } } })
            .tenant?.current?.base_currency ?? 'PKR';
    const receipt = direction === 'receive';
    const base = receipt ? '/sales/receipts' : '/purchase/payments';
    const cfg = receipt
        ? {
              kicker: 'Bikri',
              title: 'Paisa Aaya ki List',
              sub: 'Jab gahak paisa de, yahan likhein — us ka baqaya khud kam ho jayega.',
              party: 'Gahak',
              from: '#0f766e',
              to: '#0891b2',
              Icon: HandCoins,
              perm: 'sales.receipt.manage',
              add: 'Naya Paisa Aaya',
          }
        : {
              kicker: 'Khareed',
              title: 'Paisa Diya ki List',
              sub: 'Jab aap supplier ko paisa dein, yahan likhein — us ka dena khud kam ho jayega.',
              party: 'Supplier',
              from: '#b45309',
              to: '#c2410c',
              Icon: Banknote,
              perm: 'purchase.payment.manage',
              add: 'Naya Paisa Diya',
          };

    const amountText = (p: Row) =>
        `${p.currency && p.currency !== baseCurrency ? `${p.currency} ` : ''}${money(p.amount)}`;
    const accountText = (p: Row) =>
        simple ? p.account : `${p.account_code} — ${p.account}`;
    const billsText = (p: Row) =>
        p.documents.length > 0
            ? p.documents.join(', ')
            : 'Advance (peshgi)';

    return (
        <>
            <Head title={cfg.title} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div
                    className="relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={gradient(cfg.from, cfg.to)}
                >
                    <cfg.Icon className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div className="text-xs font-medium tracking-widest text-white/70 uppercase">
                                {cfg.kicker}
                            </div>
                            <h1 className="mt-1 text-3xl font-bold tracking-tight">
                                {cfg.title}
                            </h1>
                            <p className="mt-1 text-sm text-white/80">
                                {cfg.sub}
                            </p>
                        </div>
                        {can(cfg.perm) && (
                            <Button
                                className="h-11 bg-white text-slate-800 hover:bg-white/90 md:h-9"
                                onClick={() => router.visit(`${base}/create`)}
                            >
                                <Plus className="size-4" /> {cfg.add}
                            </Button>
                        )}
                    </div>
                </div>

                {payments.data.length === 0 && (
                    <div className="text-muted-foreground rounded-xl border px-4 py-10 text-center text-sm">
                        Abhi koi entry nahi.
                    </div>
                )}

                {/* Phone: one card per entry */}
                {payments.data.length > 0 && (
                    <div className="space-y-2 md:hidden print:hidden">
                        {payments.data.map((p) => (
                            <Link
                                key={p.id}
                                href={`${base}/${p.id}`}
                                className="bg-card hover:bg-muted/40 block rounded-xl border p-3 shadow-sm"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <div className="truncate font-medium">
                                            {p.party ?? '—'}
                                        </div>
                                        <div className="text-muted-foreground text-xs tabular-nums">
                                            {p.date} · {p.number}
                                        </div>
                                    </div>
                                    <div className="text-right">
                                        <div className="font-mono font-semibold tabular-nums">
                                            {amountText(p)}
                                        </div>
                                        <Badge
                                            variant="secondary"
                                            className={badgeClass(p.status)}
                                        >
                                            {statusLabel(p.status)}
                                        </Badge>
                                    </div>
                                </div>
                                <div className="text-muted-foreground mt-2 flex flex-wrap justify-between gap-x-3 gap-y-1 text-xs">
                                    <span>{accountText(p)}</span>
                                    <span className="truncate">
                                        Kin billon ka: {billsText(p)}
                                    </span>
                                </div>
                            </Link>
                        ))}
                    </div>
                )}

                {/* Computer: table */}
                {payments.data.length > 0 && (
                    <div className="hidden overflow-x-auto rounded-xl border md:block print:block">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                    <th className="text-left">No.</th>
                                    <th className="text-left">Tareekh</th>
                                    <th className="text-left">{cfg.party}</th>
                                    <th className="text-left">Cash / Bank</th>
                                    <th className="text-right">Raqam</th>
                                    <th className="text-left">Kin billon ka</th>
                                    <th className="text-left">Halat</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {payments.data.map((p) => (
                                    <tr
                                        key={p.id}
                                        onClick={() =>
                                            router.visit(`${base}/${p.id}`)
                                        }
                                        className="hover:bg-muted/40 cursor-pointer [&>td]:px-4 [&>td]:py-2.5"
                                    >
                                        <td className="font-mono text-xs">
                                            {p.number}
                                        </td>
                                        <td className="text-xs whitespace-nowrap tabular-nums">
                                            {p.date}
                                        </td>
                                        <td className="font-medium">
                                            {p.party ?? '—'}
                                        </td>
                                        <td className="text-xs">
                                            {accountText(p)}
                                        </td>
                                        <td className="text-right font-mono whitespace-nowrap tabular-nums">
                                            {amountText(p)}
                                        </td>
                                        <td
                                            className={`max-w-56 truncate text-xs ${p.documents.length ? 'font-mono' : 'text-muted-foreground'}`}
                                            title={billsText(p)}
                                        >
                                            {billsText(p)}
                                        </td>
                                        <td>
                                            <Badge
                                                variant="secondary"
                                                className={badgeClass(p.status)}
                                            >
                                                {statusLabel(p.status)}
                                            </Badge>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <Pagination page={payments} />
            </div>
        </>
    );
}
