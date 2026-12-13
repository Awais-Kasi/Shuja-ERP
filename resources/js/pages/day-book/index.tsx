import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    ChevronLeft,
    ChevronRight,
    PackageMinus,
    Receipt,
    TrendingDown,
    Wallet,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { ScreenHelp } from '@/components/screen-help';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money, rupees } from '@/lib/format';
import { journalTypeLabel, urduWeekday } from '@/lib/labels';

type Summary = {
    /** Sales revenue only (Bikri). */
    sales: number;
    /** Cost of the goods sold that day (Maal ki laagat) — not Kharcha. */
    cogs: number;
    /** Running expenses (rent, bijli, tankhwa ...). */
    expenses: number;
    /** Income other than sales (a sold machine, interest ...). */
    other_income: number;
    cash_in: number;
    cash_out: number;
    net: number;
};

type Voucher = {
    id: number;
    number: string | null;
    /** Raw journal type code, e.g. 'sales_invoice' — shown via journalTypeLabel. */
    type: string;
    memo: string | null;
    amount: number;
    /** The bill / raseed / khata this entry opens, when the user may see it. */
    url: string | null;
};

type Props = {
    date: string;
    prevDate: string;
    nextDate: string;
    isToday: boolean;
    summary: Summary;
    vouchers: Voucher[];
};

const navBtn =
    'flex size-11 items-center justify-center rounded-lg border md:size-9';

export default function DayBook({
    date,
    prevDate,
    nextDate,
    isToday,
    summary,
    vouchers,
}: Props) {
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const { can } = usePermissions();

    const go = (d: string) =>
        router.get(
            '/day-book',
            { date: d },
            { preserveScroll: true, preserveState: true },
        );

    // "Budh, 9 December 2026" — parsed as a local date (no timezone shift).
    const day = new Date(`${date}T00:00:00`);
    const dayLabel = Number.isNaN(day.getTime())
        ? date
        : `${urduWeekday(day)}, ${day.toLocaleDateString('en-GB', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          })}`;

    /** A row opens its bill / raseed; with none, only Poora mode opens the voucher. */
    const hrefFor = (v: Voucher): string | null =>
        v.url ??
        (!simple && can('accounting.journal.view')
            ? `/accounting/journals/${v.id}`
            : null);

    const dayWord = isToday ? 'Aaj' : 'Is din';
    const cards = [
        {
            label: `${dayWord} ki Bikri`,
            value: summary.sales,
            icon: Receipt,
            from: '#10b981',
            to: '#0f766e',
        },
        {
            label: 'Maal ki Laagat',
            value: summary.cogs,
            icon: PackageMinus,
            from: '#a855f7',
            to: '#7e22ce',
        },
        {
            label: `${dayWord} ka Kharcha`,
            value: summary.expenses,
            icon: TrendingDown,
            from: '#f43f5e',
            to: '#be185d',
        },
        {
            label: 'Paisa Aaya (Cash / Bank)',
            value: summary.cash_in,
            icon: ArrowDownToLine,
            from: '#0ea5e9',
            to: '#2563eb',
        },
        {
            label: 'Paisa Gaya (Cash / Bank)',
            value: summary.cash_out,
            icon: ArrowUpFromLine,
            from: '#f59e0b',
            to: '#c2410c',
        },
    ];

    return (
        <>
            <Head title="Aaj ka Hisaab" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">
                            Aaj ka Hisaab
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {isToday ? 'Aaj · ' : ''}
                            {dayLabel}
                        </p>
                    </div>
                    <div className="no-print flex flex-wrap items-center gap-2">
                        <Link
                            href={`/day-book?date=${prevDate}`}
                            className={`${navBtn} hover:bg-muted`}
                            title="Pichla din"
                            aria-label="Pichla din"
                        >
                            <ChevronLeft className="size-5 md:size-4" />
                        </Link>
                        <input
                            type="date"
                            value={date}
                            onChange={(e) =>
                                e.target.value && go(e.target.value)
                            }
                            aria-label="Tareekh"
                            className="border-input bg-background h-11 rounded-lg border px-3 text-sm shadow-sm md:h-9"
                        />
                        {isToday ? (
                            <span
                                className={`${navBtn} opacity-40`}
                                aria-hidden
                            >
                                <ChevronRight className="size-5 md:size-4" />
                            </span>
                        ) : (
                            <Link
                                href={`/day-book?date=${nextDate}`}
                                className={`${navBtn} hover:bg-muted`}
                                title="Agla din"
                                aria-label="Agla din"
                            >
                                <ChevronRight className="size-5 md:size-4" />
                            </Link>
                        )}
                        {!isToday && (
                            <Link
                                href="/day-book"
                                className="hover:bg-muted flex h-11 items-center rounded-lg border px-4 text-sm font-medium md:h-9"
                            >
                                Aaj
                            </Link>
                        )}
                    </div>
                </div>

                <ScreenHelp>
                    Yeh poore din ka khulasa hai — kitni bikri hui, kitna
                    kharcha hua, kitna paisa aaya aur gaya, aur din ki saari
                    entries. Kisi entry ko dabayein to us ka bill ya raseed khul
                    jayegi. Upar se din badal kar pichla hisaab dekhein; upar{' '}
                    <b>Print / PDF</b> se is din ka hisaab chaap sakte hain.
                </ScreenHelp>

                {/* Summary cards — 2 per row on a phone */}
                <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-5">
                    {cards.map((c, i) => (
                        <div
                            key={c.label}
                            // Five cards: on a phone the last one spans its row.
                            className={`relative overflow-hidden rounded-2xl p-3 text-white shadow-md sm:p-4 ${cards.length % 2 === 1 && i === cards.length - 1 ? 'col-span-2 lg:col-span-1' : ''}`}
                            style={{
                                backgroundImage: `linear-gradient(135deg, ${c.from} 0%, ${c.to} 100%)`,
                            }}
                        >
                            <c.icon className="absolute -right-3 -bottom-3 size-20 opacity-20" />
                            <div className="relative">
                                <div className="text-xs font-medium tracking-wide text-white/80 uppercase">
                                    {c.label}
                                </div>
                                <div className="mt-2 font-mono text-lg font-bold tabular-nums sm:text-2xl">
                                    {money(c.value)}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                {/* Din ka nafa / nuksan */}
                <div className="bg-card flex flex-wrap items-center justify-between gap-2 rounded-2xl border p-4 shadow-sm sm:p-5">
                    <span className="flex items-center gap-2 text-sm font-semibold">
                        <Wallet className="size-4 text-indigo-500" />
                        {summary.net >= 0
                            ? 'Din ka Nafa'
                            : 'Din ka Nuksan'}{' '}
                        <span className="text-muted-foreground font-normal">
                            (Bikri − Maal ki laagat − Kharcha
                            {summary.other_income !== 0 &&
                                ` + doosri aamdani ${money(summary.other_income)}`}
                            )
                        </span>
                    </span>
                    <span
                        className={`font-mono text-2xl font-bold tabular-nums ${summary.net >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}
                    >
                        {rupees(summary.net)}
                    </span>
                </div>

                {/* Roznamcha — every entry of the day */}
                <div className="bg-card overflow-hidden rounded-2xl border shadow-sm">
                    <div className="border-b px-4 py-3 text-sm font-semibold">
                        Din ki saari entries ({vouchers.length})
                    </div>

                    {vouchers.length === 0 && (
                        <p className="text-muted-foreground px-4 py-10 text-center text-sm">
                            Is din koi entry nahi hui.
                        </p>
                    )}

                    {/* Phone: one card per entry */}
                    {vouchers.length > 0 && (
                        <div className="divide-y md:hidden print:hidden">
                            {vouchers.map((v) => (
                                <EntryCard
                                    key={v.id}
                                    voucher={v}
                                    href={hrefFor(v)}
                                />
                            ))}
                        </div>
                    )}

                    {/* Computer / print: table */}
                    {vouchers.length > 0 && (
                        <div className="hidden overflow-x-auto md:block print:block">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground text-left text-xs tracking-wide uppercase">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">
                                            Voucher No.
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Kya hua
                                        </th>
                                        <th className="px-4 py-3 font-medium">
                                            Tafseel
                                        </th>
                                        <th className="px-4 py-3 text-right font-medium">
                                            Raqam
                                        </th>
                                        <th className="no-print w-10 px-2 py-3" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {vouchers.map((v) => {
                                        const href = hrefFor(v);
                                        return (
                                            <tr
                                                key={v.id}
                                                onClick={
                                                    href
                                                        ? () =>
                                                              router.visit(href)
                                                        : undefined
                                                }
                                                className={
                                                    href
                                                        ? 'hover:bg-muted/40 cursor-pointer'
                                                        : ''
                                                }
                                            >
                                                <td className="px-4 py-3 font-mono text-xs font-medium">
                                                    {href ? (
                                                        <Link
                                                            href={href}
                                                            onClick={(e) =>
                                                                e.stopPropagation()
                                                            }
                                                            className="text-indigo-600 hover:underline dark:text-indigo-400"
                                                        >
                                                            {v.number ?? '—'}
                                                        </Link>
                                                    ) : (
                                                        (v.number ?? '—')
                                                    )}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <TypeBadge type={v.type} />
                                                </td>
                                                <td className="text-muted-foreground px-4 py-3">
                                                    {v.memo ?? '—'}
                                                </td>
                                                <td className="px-4 py-3 text-right font-mono font-semibold tabular-nums">
                                                    {money(v.amount)}
                                                </td>
                                                <td className="no-print px-2 py-3">
                                                    {href && (
                                                        <ChevronRight className="text-muted-foreground size-4" />
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}

function TypeBadge({ type }: { type: string }) {
    return (
        <span className="inline-block rounded-full bg-indigo-500/10 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-indigo-600 dark:text-indigo-400">
            {journalTypeLabel(type)}
        </span>
    );
}

/** Phone layout: what happened, how much, the detail, and a tap to open it. */
function EntryCard({
    voucher: v,
    href,
}: {
    voucher: Voucher;
    href: string | null;
}) {
    const body: ReactNode = (
        <>
            <div className="flex items-start justify-between gap-3">
                <TypeBadge type={v.type} />
                <span className="font-mono text-base font-semibold tabular-nums">
                    {money(v.amount)}
                </span>
            </div>
            <p className="mt-1.5 text-sm break-words">{v.memo ?? '—'}</p>
            <div className="text-muted-foreground mt-1 flex items-center justify-between gap-2 text-xs">
                <span className="font-mono">{v.number ?? '—'}</span>
                {href && (
                    <span className="inline-flex items-center gap-0.5 font-medium text-indigo-600 dark:text-indigo-400">
                        Kholein <ChevronRight className="size-3.5" />
                    </span>
                )}
            </div>
        </>
    );

    return href ? (
        <Link href={href} className="hover:bg-muted/40 block px-4 py-3">
            {body}
        </Link>
    ) : (
        <div className="px-4 py-3">{body}</div>
    );
}
