import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDownLeft,
    ArrowDownToLine,
    ArrowUpFromLine,
    ArrowUpRight,
    BarChart3,
    BookUser,
    Boxes,
    Building2,
    CalendarRange,
    ChevronRight,
    Clock,
    Contact,
    Factory,
    FileText,
    HandCoins,
    Landmark,
    type LucideIcon,
    Package,
    Percent,
    Receipt,
    ShieldAlert,
    ShieldCheck,
    ShoppingCart,
    Sparkles,
    Trophy,
    Truck,
    Users,
    Wallet,
    Zap,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money, rupees } from '@/lib/format';
import { journalTypeLabel, statusLabel, urduWeekday } from '@/lib/labels';

type Trend = { month: string; revenue: number; expense: number };
type RecentRow = {
    id: number;
    number: string | null;
    date: string;
    /** Raw journal type code, e.g. 'sales_invoice' — shown via journalTypeLabel. */
    type: string;
    memo: string | null;
    amount: number;
    /** The bill / raseed this entry opens, when the user may see it. */
    url: string | null;
};
type TopItem = { code: string; name: string; value: number };
type LowStock = {
    code: string;
    name: string;
    on_hand: number;
    reorder: number;
};
type Party = { name: string; balance: number };
type Payroll = {
    number: string | null;
    period: string | null;
    status: string | null;
    employees: number;
    gross: number;
    net: number;
} | null;
/** This month's "Tankhwa Dein" salary payments. */
type Tankhwa = { total: number; count: number };

type DashboardProps = {
    kpis: {
        cash: number;
        bank: number;
        receivables: number;
        payables: number;
        inventory: number;
        input_tax: number;
    } | null;
    stats: {
        members: number;
        currencies: number;
        periods: number;
        openPeriods: number;
    };
    counts: {
        customers: number;
        suppliers: number;
        items: number;
        employees: number;
    };
    /** Money figures: null when the user may not open the reports. */
    today: {
        sales: number;
        cogs: number;
        cash_in: number;
        expenses: number;
    } | null;
    trend: Trend[];
    recent: RecentRow[];
    topItems: TopItem[];
    lowStock: LowStock[];
    receivables: Party[];
    payables: Party[];
    payroll: Payroll;
    tankhwa: Tankhwa | null;
    fiscalYear: {
        name: string;
        starts_on: string;
        ends_on: string;
        status: string;
    } | null;
    role: string | null;
    /** Admins only (user.manage); null hides the badge. */
    backup: Backup | null;
};

type Backup = { last_at: string | null; days: number | null; count: number };

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

/**
 * Current time, refreshed once a minute (on the minute) — the banner shows only
 * hh:mm, so there is no reason to re-render every second.
 */
function useMinuteClock() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        let interval: number | undefined;
        const tick = () => setNow(new Date());
        const timeout = window.setTimeout(
            () => {
                tick();
                interval = window.setInterval(tick, 60_000);
            },
            60_000 - (Date.now() % 60_000),
        );
        return () => {
            window.clearTimeout(timeout);
            if (interval !== undefined) window.clearInterval(interval);
        };
    }, []);
    return now;
}

/** Banner clock: "03:45 PM" and "Budh, 9 December 2026". Only this re-renders each minute. */
function BannerClock() {
    const now = useMinuteClock();
    return (
        <div className="text-right">
            <div className="flex items-center justify-end gap-2 font-mono text-2xl font-bold tabular-nums sm:text-3xl">
                <Clock className="size-6 text-indigo-300" />
                {now.toLocaleTimeString('en-US', {
                    hour: '2-digit',
                    minute: '2-digit',
                })}
            </div>
            <div className="mt-1 text-sm text-indigo-100/80">
                {urduWeekday(now)},{' '}
                {now.toLocaleDateString('en-GB', {
                    day: 'numeric',
                    month: 'long',
                    year: 'numeric',
                })}
            </div>
        </div>
    );
}

/** Ease-out count-up for KPI figures. */
function useCountUp(target: number, duration = 900) {
    const [value, setValue] = useState(0);
    const ref = useRef(0);
    useEffect(() => {
        let raf = 0;
        const from = ref.current;
        const start = performance.now();
        const tick = (t: number) => {
            const p = Math.min(1, (t - start) / duration);
            const eased = 1 - Math.pow(1 - p, 3);
            const v = from + (target - from) * eased;
            ref.current = v;
            setValue(v);
            if (p < 1) raf = requestAnimationFrame(tick);
        };
        raf = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(raf);
    }, [target, duration]);
    return value;
}

type Tile = {
    label: string;
    value: number;
    icon: LucideIcon;
    from: string;
    to: string;
    /** Left out in Aasaan (simple) mode. */
    poora?: boolean;
};
type Module = {
    title: string;
    desc: string;
    href: string;
    icon: LucideIcon;
    from: string;
    to: string;
    permission?: string;
};

type QuickAction = {
    title: string;
    sub: string;
    href: string;
    icon: LucideIcon;
    from: string;
    to: string;
    permission?: string;
};

type Chip = {
    label: string;
    value: number;
    icon: LucideIcon;
    color: string;
    href: string;
    permission: string;
};

/**
 * "Jaldi Kaam" — the owner's real menu: the eight daily tasks as big tiles, in
 * the order of his day. Names match the menu and each screen's own title.
 */
const QUICK_ACTIONS: QuickAction[] = [
    {
        title: 'Nai Bikri',
        sub: 'Naqd parchi',
        href: '/sales/quick',
        icon: Zap,
        from: '#10b981',
        to: '#0f766e',
        permission: 'sales.invoice.post',
    },
    {
        title: 'Nai Khareed',
        sub: 'Maal khareedein',
        href: '/purchase/quick',
        icon: ShoppingCart,
        from: '#0ea5e9',
        to: '#2563eb',
        permission: 'purchase.bill.post',
    },
    {
        title: 'Paisa Aaya',
        sub: 'Gahak se wusooli',
        href: '/sales/receipts/create',
        icon: ArrowDownToLine,
        from: '#8b5cf6',
        to: '#6d28d9',
        permission: 'sales.receipt.manage',
    },
    {
        title: 'Paisa Diya',
        sub: 'Supplier ko adaigi',
        href: '/purchase/payments/create',
        icon: ArrowUpFromLine,
        from: '#f43f5e',
        to: '#be185d',
        permission: 'purchase.payment.manage',
    },
    {
        title: 'Nai Kharcha',
        sub: 'Kiraya, bijli waghera',
        href: '/expense',
        icon: Wallet,
        from: '#ef4444',
        to: '#991b1b',
        permission: 'purchase.payment.manage',
    },
    {
        title: 'Tankhwa Dein',
        sub: 'Mulazim ko tankhwa',
        href: '/hr/tankhwa',
        icon: HandCoins,
        from: '#d946ef',
        to: '#6b21a8',
        permission: 'hr.payroll.pay',
    },
    {
        title: 'Udhaar',
        sub: 'Lena / Dena',
        href: '/udhaar',
        icon: BookUser,
        from: '#6366f1',
        to: '#1e3a8a',
        permission: 'sales.order.manage',
    },
    {
        title: 'Aaj ka Hisaab',
        sub: 'Roznamcha',
        href: '/day-book',
        icon: CalendarRange,
        from: '#f59e0b',
        to: '#c2410c',
        permission: 'accounting.report.view',
    },
];

export default function Dashboard({
    kpis,
    stats,
    counts,
    today,
    trend,
    recent,
    topItems,
    lowStock,
    receivables,
    payables,
    payroll,
    tankhwa,
    fiscalYear,
    role,
    backup,
}: DashboardProps) {
    const { auth, tenant } = usePage().props;
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const currency = tenant?.current?.base_currency ?? 'PKR';
    const company = tenant?.current;
    const firstName = auth.user.name.split(' ')[0];

    const quickActions = QUICK_ACTIONS.filter(
        (a) => !a.permission || can(a.permission),
    );

    /** Where a "Haal hi ke Kaam" row opens: its bill/raseed, else (Poora mode only) the voucher. */
    const recentHref = (r: RecentRow): string | null =>
        r.url ??
        (!simple && can('accounting.journal.view')
            ? `/accounting/journals/${r.id}`
            : null);

    // The Tankhwa card replaces the payroll-run card in Aasaan mode (Tankhwa Dein
    // never creates a payroll run), and also whenever no payroll run exists yet.
    const showTankhwa = tankhwa !== null && (simple || !payroll);
    const seeMoney = can('accounting.report.view');

    const tiles: Tile[] = !kpis
        ? []
        : [
              {
                  label: 'Naqdi (Cash)',
                  value: kpis.cash,
                  icon: Wallet,
                  from: '#10b981',
                  to: '#0f766e',
              },
              {
                  label: 'Bank Mein',
                  value: kpis.bank,
                  icon: Landmark,
                  from: '#0ea5e9',
                  to: '#2563eb',
              },
              {
                  label: 'Lena Hai',
                  value: kpis.receivables,
                  icon: ArrowDownLeft,
                  from: '#8b5cf6',
                  to: '#6d28d9',
              },
              {
                  label: 'Dena Hai',
                  value: kpis.payables,
                  icon: ArrowUpRight,
                  from: '#f43f5e',
                  to: '#be185d',
              },
              {
                  label: 'Maal (Stock)',
                  value: kpis.inventory,
                  icon: Boxes,
                  from: '#f59e0b',
                  to: '#c2410c',
              },
              {
                  // Input tax less output tax: plus = tax wapas lena, minus = tax dena hai.
                  label:
                      kpis.input_tax >= 0
                          ? 'Tax wapas lena (Net Tax)'
                          : 'Tax dena hai (Net Tax)',
                  value: Math.abs(kpis.input_tax),
                  icon: Percent,
                  from: '#06b6d4',
                  to: '#0d9488',
                  poora: true,
              },
          ];
    const shownTiles = tiles.filter((t) => !(simple && t.poora));

    const chips: Chip[] = [
        {
            label: 'Gahak',
            value: counts.customers,
            icon: Contact,
            color: '#7c3aed',
            href: '/sales/customers',
            permission: 'sales.customer.manage',
        },
        {
            label: 'Supplier',
            value: counts.suppliers,
            icon: Building2,
            color: '#2563eb',
            href: '/purchase/suppliers',
            permission: 'purchase.supplier.manage',
        },
        {
            label: 'Maal',
            value: counts.items,
            icon: Package,
            color: '#ea580c',
            href: '/inventory/items',
            permission: 'inventory.item.view',
        },
        {
            label: 'Mulazim',
            value: counts.employees,
            icon: Users,
            color: '#0d9488',
            href: '/hr/employees',
            permission: 'hr.employee.view',
        },
    ];

    const modules: Module[] = [
        {
            title: 'Accounts',
            desc: 'Ledger, journals & trial balance',
            href: '/accounting/journals',
            icon: Landmark,
            from: '#10b981',
            to: '#0f766e',
            permission: 'accounting.journal.view',
        },
        {
            title: 'Inventory',
            desc: 'Items, warehouses & stock',
            href: '/inventory/items',
            icon: Boxes,
            from: '#0ea5e9',
            to: '#1d4ed8',
            permission: 'inventory.item.view',
        },
        {
            title: 'Purchase',
            desc: 'Orders, receipts & bills',
            href: '/purchase/orders',
            icon: ShoppingCart,
            from: '#8b5cf6',
            to: '#6d28d9',
            permission: 'purchase.order.manage',
        },
        {
            title: 'Sales',
            desc: 'Orders, invoices & AR',
            href: '/sales/orders',
            icon: Receipt,
            from: '#f43f5e',
            to: '#be185d',
            permission: 'sales.order.manage',
        },
        {
            title: 'Manufacturing',
            desc: 'BOMs & work orders',
            href: '/manufacturing/work-orders',
            icon: Factory,
            from: '#06b6d4',
            to: '#0f766e',
            permission: 'manufacturing.workorder.manage',
        },
        {
            title: 'Consignment',
            desc: 'Dispatch, landed cost & settle',
            href: '/consignment/dispatches',
            icon: Truck,
            from: '#6366f1',
            to: '#1e3a8a',
            permission: 'consignment.manage',
        },
        {
            title: 'HR & Payroll',
            desc: 'Employees, attendance & payroll',
            href: '/hr/employees',
            icon: Users,
            from: '#d946ef',
            to: '#6b21a8',
            permission: 'hr.employee.view',
        },
        {
            title: 'Reports',
            desc: 'Trial balance & ledgers',
            href: '/accounting/trial-balance',
            icon: BarChart3,
            from: '#f59e0b',
            to: '#c2410c',
            permission: 'accounting.report.view',
        },
    ];

    return (
        <>
            <Head title="Ghar" />
            <style>{`
                @keyframes dashRise { from{opacity:0;transform:translateY(14px)} to{opacity:1;transform:translateY(0)} }
                @media (prefers-reduced-motion: reduce){ .dash-anim{animation:none!important} }
            `}</style>
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Banner */}
                <div
                    className="dash-anim relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={{
                        ...gradient('#312e81', '#6d28d9'),
                        animation: 'dashRise .5s ease-out both',
                    }}
                >
                    <div
                        className="pointer-events-none absolute inset-0 opacity-[0.12]"
                        style={{
                            backgroundImage:
                                'radial-gradient(circle at 1px 1px, white 1px, transparent 0)',
                            backgroundSize: '22px 22px',
                        }}
                    />
                    <div className="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div className="flex items-center gap-2 text-xs font-medium tracking-widest text-indigo-200 uppercase">
                                <Sparkles className="size-4" />{' '}
                                {company?.name ?? 'Shuja ERP'}
                            </div>
                            <h1 className="mt-1 text-3xl font-bold tracking-tight">
                                Khush aamdeed, {firstName}
                            </h1>
                            {simple ? (
                                <p className="mt-1 text-sm text-indigo-100/80">
                                    Rozana ka kaam neeche bade buttons se
                                    karein.
                                </p>
                            ) : (
                                <p className="mt-1 text-sm text-indigo-100/80">
                                    {role ? (
                                        <>
                                            Aap ka role:{' '}
                                            <span className="font-semibold text-white">
                                                {role}
                                            </span>
                                        </>
                                    ) : (
                                        'Karobar ki ek nazar'
                                    )}
                                    {stats.currencies > 1 && (
                                        <>
                                            {' · '}Base currency{' '}
                                            <span className="font-mono font-semibold text-white">
                                                {currency}
                                            </span>
                                        </>
                                    )}
                                </p>
                            )}
                        </div>
                        <BannerClock />
                    </div>
                </div>

                {backup && <BackupBadge backup={backup} />}

                {/* Jaldi Kaam — big tiles for the daily work: 2 per row, 4 once the
                    box itself is wide enough (it is narrower beside the open menu). */}
                {quickActions.length > 0 && (
                    <div
                        className="dash-anim @container"
                        style={{ animation: 'dashRise .5s ease-out .08s both' }}
                        data-tour="quick-actions"
                    >
                        <h2 className="text-muted-foreground mb-3 flex items-center gap-2 text-sm font-semibold tracking-wide uppercase">
                            <Zap className="size-4 text-amber-500" /> Jaldi Kaam
                        </h2>
                        <div className="grid grid-cols-2 gap-3 @xl:grid-cols-4">
                            {quickActions.map((a, i) => (
                                <Link
                                    key={a.href}
                                    href={a.href}
                                    style={gradient(a.from, a.to)}
                                    // An odd last tile (fewer permissions) spans the row, so none sits alone.
                                    className={`group relative flex h-24 flex-col items-start justify-between overflow-hidden rounded-2xl p-3 text-left text-white shadow-md transition-all hover:-translate-y-1 hover:shadow-xl focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none sm:h-28 ${quickActions.length % 2 === 1 && i === quickActions.length - 1 ? 'col-span-2' : ''}`}
                                >
                                    <a.icon className="absolute -right-3 -bottom-3 size-16 opacity-20 transition-transform group-hover:scale-110" />
                                    <div className="flex size-9 items-center justify-center rounded-lg bg-white/20 backdrop-blur">
                                        <a.icon className="size-5" />
                                    </div>
                                    <div className="relative">
                                        <div className="text-base leading-tight font-bold">
                                            {a.title}
                                        </div>
                                        <div className="text-xs text-white/80">
                                            {a.sub}
                                        </div>
                                    </div>
                                </Link>
                            ))}
                        </div>
                    </div>
                )}

                {/* Aaj — today's headline figures (the owner's main daily question).
                    One row each until there is room for three wide boxes, so a full
                    figure like 3,45,000.00 always fits (phone, or beside the menu). */}
                {today && (
                    <div
                        className="dash-anim grid gap-2 lg:grid-cols-2 lg:gap-3 2xl:grid-cols-4"
                        style={{ animation: 'dashRise .5s ease-out .09s both' }}
                    >
                        {[
                            {
                                label: 'Aaj ki Bikri',
                                value: today.sales,
                                color: '#10b981',
                            },
                            {
                                // Cost of the goods sold today — not Kharcha.
                                label: 'Maal ki Laagat',
                                value: today.cogs,
                                color: '#a855f7',
                            },
                            {
                                label: 'Aaj Paisa Aaya',
                                value: today.cash_in,
                                color: '#0ea5e9',
                            },
                            {
                                label: 'Aaj Kharcha',
                                value: today.expenses,
                                color: '#f43f5e',
                            },
                        ].map((t) => (
                            <div
                                key={t.label}
                                className="bg-card flex items-center justify-between gap-3 rounded-2xl border px-4 py-3 shadow-sm lg:block lg:p-4"
                            >
                                <div className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                                    {t.label}
                                </div>
                                <div
                                    className="font-mono text-lg font-bold tabular-nums sm:text-xl lg:mt-1 lg:text-2xl"
                                    style={{ color: t.color }}
                                >
                                    {money(t.value)}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                {/* Low-stock alert — "ye maal khatam ho raha hai" */}
                {lowStock.length > 0 && (
                    <div
                        className="dash-anim rounded-2xl border border-amber-300 bg-amber-50 p-4 shadow-sm dark:border-amber-900/50 dark:bg-amber-950/30"
                        style={{ animation: 'dashRise .5s ease-out .1s both' }}
                    >
                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2 text-sm font-semibold text-amber-800 dark:text-amber-300">
                                <AlertTriangle className="size-4" /> Maal khatam
                                ho raha hai ({lowStock.length})
                            </div>
                            {can('inventory.stock.view') && (
                                <Link
                                    href="/inventory/stock-balance"
                                    className="inline-flex items-center gap-0.5 text-xs font-medium text-amber-800 hover:underline dark:text-amber-300"
                                >
                                    Maujooda Stock dekhein
                                    <ChevronRight className="size-3.5" />
                                </Link>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {lowStock.map((it) => (
                                <span
                                    key={it.code}
                                    className="inline-flex items-center gap-1.5 rounded-full border border-amber-300 bg-white px-2.5 py-1 text-xs dark:border-amber-900/60 dark:bg-amber-950/40"
                                    title={`Kam se kam hadd: ${it.reorder}`}
                                >
                                    <span className="font-medium">
                                        {it.name}
                                    </span>
                                    <span className="font-mono text-amber-700 tabular-nums dark:text-amber-300">
                                        {it.on_hand}
                                    </span>
                                </span>
                            ))}
                        </div>
                    </div>
                )}

                {/* KPI tiles — at most 3 across: six across beside the menu left
                    a laptop too little room and cut off lakh figures like 4,50,000.00. */}
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {shownTiles.map((t, i) => (
                        <KpiTile
                            key={t.label}
                            tile={t}
                            currency={currency}
                            index={i}
                            // Aasaan shows 5: the last one fills its row (2 or 3 across).
                            wide={
                                shownTiles.length % 2 === 1 &&
                                i === shownTiles.length - 1
                            }
                        />
                    ))}
                </div>

                {/* Quick counts — each opens its list when the user may see it */}
                <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                    {chips.map((c, i) => {
                        const inner = (
                            <>
                                <div
                                    className="flex size-11 shrink-0 items-center justify-center rounded-xl"
                                    style={{
                                        backgroundColor: `${c.color}1a`,
                                        color: c.color,
                                    }}
                                >
                                    <c.icon className="size-5" />
                                </div>
                                <div className="min-w-0">
                                    <div className="text-2xl leading-none font-bold tabular-nums">
                                        {c.value}
                                    </div>
                                    <div className="text-muted-foreground mt-1 text-xs tracking-wide uppercase">
                                        {c.label}
                                    </div>
                                </div>
                            </>
                        );
                        const chipClass =
                            'dash-anim bg-card flex items-center gap-3 rounded-2xl border p-3 shadow-sm transition-all sm:gap-4 sm:p-4';
                        const style = {
                            animation: `dashRise .5s ease-out ${0.15 + i * 0.05}s both`,
                        };
                        return can(c.permission) ? (
                            <Link
                                key={c.label}
                                href={c.href}
                                className={`${chipClass} hover:-translate-y-0.5 hover:shadow-md`}
                                style={style}
                            >
                                {inner}
                            </Link>
                        ) : (
                            <div
                                key={c.label}
                                className={chipClass}
                                style={style}
                            >
                                {inner}
                            </div>
                        );
                    })}
                </div>

                {/* Chart + net position — Poora mode only, for whoever sees the money */}
                {!simple && kpis && (
                    <div className="grid gap-4 lg:grid-cols-3">
                        <div
                            className="dash-anim lg:col-span-2"
                            style={{
                                animation: 'dashRise .5s ease-out .25s both',
                            }}
                        >
                            <TrendChart data={trend} currency={currency} />
                        </div>
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .3s both',
                            }}
                        >
                            <div className="mb-4 flex items-center gap-2 text-sm font-semibold">
                                <BarChart3 className="size-4 text-indigo-500" />{' '}
                                Net Position
                            </div>
                            <dl className="space-y-3 text-sm">
                                <PositionRow
                                    label="Liquid (cash + bank)"
                                    value={kpis.cash + kpis.bank}
                                    currency={currency}
                                    accent="#10b981"
                                />
                                <PositionRow
                                    label="Inventory on hand"
                                    value={kpis.inventory}
                                    currency={currency}
                                    accent="#f59e0b"
                                />
                                <PositionRow
                                    label="Owed by customers"
                                    value={kpis.receivables}
                                    currency={currency}
                                    accent="#8b5cf6"
                                />
                                <PositionRow
                                    label="Owed to suppliers"
                                    value={kpis.payables}
                                    currency={currency}
                                    accent="#f43f5e"
                                    negative
                                />
                            </dl>
                            <div className="mt-4 flex items-center justify-between border-t pt-3">
                                <span className="text-muted-foreground text-sm">
                                    Working capital
                                </span>
                                <span className="font-mono text-lg font-bold tabular-nums">
                                    {money(
                                        kpis.cash +
                                            kpis.bank +
                                            kpis.inventory +
                                            kpis.receivables -
                                            kpis.payables,
                                    )}
                                </span>
                            </div>
                        </div>
                    </div>
                )}

                {/* Recent activity + top items — each for whoever may see the amounts */}
                <div className="grid gap-4 lg:grid-cols-2">
                    {(seeMoney || can('accounting.journal.view')) && (
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .35s both',
                            }}
                        >
                            <div className="mb-4 flex items-center justify-between">
                                <div className="flex items-center gap-2 text-sm font-semibold">
                                    <FileText className="size-4 text-indigo-500" />{' '}
                                    Haal hi ke Kaam
                                </div>
                                {can('accounting.report.view') && (
                                    <CardLink href="/day-book">
                                        Sab dekhein
                                    </CardLink>
                                )}
                            </div>
                            <div className="divide-y">
                                {recent.length === 0 && (
                                    <p className="text-muted-foreground py-6 text-center text-sm">
                                        Abhi koi entry nahi hui.
                                    </p>
                                )}
                                {recent.map((r) => {
                                    const href = recentHref(r);
                                    const inner = (
                                        <>
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="rounded-full bg-indigo-500/10 px-2 py-0.5 text-xs font-medium text-indigo-600 dark:text-indigo-400">
                                                        {journalTypeLabel(
                                                            r.type,
                                                        )}
                                                    </span>
                                                    <span className="text-muted-foreground font-mono text-xs">
                                                        {r.number ?? '—'}
                                                    </span>
                                                </div>
                                                <div className="text-muted-foreground mt-0.5 truncate text-xs">
                                                    {r.memo ?? '—'} · {r.date}
                                                </div>
                                            </div>
                                            <span className="ml-3 flex shrink-0 items-center gap-1 font-mono text-sm font-semibold tabular-nums">
                                                {money(r.amount)}
                                                {href && (
                                                    <ChevronRight className="text-muted-foreground size-4" />
                                                )}
                                            </span>
                                        </>
                                    );
                                    return href ? (
                                        <Link
                                            key={r.id}
                                            href={href}
                                            className="hover:bg-muted/50 -mx-2 flex items-center justify-between rounded-lg px-2 py-2.5"
                                        >
                                            {inner}
                                        </Link>
                                    ) : (
                                        <div
                                            key={r.id}
                                            className="flex items-center justify-between py-2.5"
                                        >
                                            {inner}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {(seeMoney || can('inventory.valuation.view')) && (
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .4s both',
                            }}
                        >
                            <div className="mb-4 flex items-center gap-2 text-sm font-semibold">
                                <Trophy className="size-4 text-amber-500" /> Sab
                                se qeemti Maal
                            </div>
                            <TopItems items={topItems} />
                        </div>
                    )}
                </div>

                {/* Lena / Dena / Tankhwa */}
                <div className="grid gap-4 lg:grid-cols-3">
                    {(seeMoney || can('sales.order.manage')) && (
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .42s both',
                            }}
                        >
                            <div className="mb-3 flex items-center justify-between">
                                <div className="flex items-center gap-2 text-sm font-semibold">
                                    <ArrowDownLeft className="size-4 text-violet-500" />{' '}
                                    Gahak se Lena
                                </div>
                                {can('sales.order.manage') && (
                                    <CardLink href="/udhaar">
                                        Udhaar dekhein
                                    </CardLink>
                                )}
                            </div>
                            <PartyList
                                rows={receivables}
                                accent="#8b5cf6"
                                emptyLabel="Kisi gahak se kuch lena baqi nahi."
                            />
                        </div>
                    )}
                    {(seeMoney || can('purchase.order.manage')) && (
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .46s both',
                            }}
                        >
                            <div className="mb-3 flex items-center justify-between">
                                <div className="flex items-center gap-2 text-sm font-semibold">
                                    <ArrowUpRight className="size-4 text-rose-500" />{' '}
                                    Supplier ko Dena
                                </div>
                                {can('sales.order.manage') && (
                                    <CardLink href="/udhaar">
                                        Udhaar dekhein
                                    </CardLink>
                                )}
                            </div>
                            <PartyList
                                rows={payables}
                                accent="#f43f5e"
                                emptyLabel="Kisi supplier ko kuch dena baqi nahi."
                            />
                        </div>
                    )}
                    {showTankhwa && tankhwa ? (
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .5s both',
                            }}
                        >
                            <div className="mb-3 flex items-center justify-between">
                                <div className="flex items-center gap-2 text-sm font-semibold">
                                    <HandCoins className="size-4 text-fuchsia-500" />{' '}
                                    Is Mahine ki Tankhwa
                                </div>
                                {can('hr.payroll.pay') && (
                                    <CardLink href="/hr/tankhwa">
                                        Tankhwa Dein
                                    </CardLink>
                                )}
                            </div>
                            {tankhwa.count > 0 ? (
                                <div className="py-2">
                                    <div className="font-mono text-2xl font-bold tabular-nums">
                                        {rupees(tankhwa.total)}
                                    </div>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        Is mahine {tankhwa.count} dafa tankhwa
                                        di.
                                    </p>
                                </div>
                            ) : (
                                <p className="text-muted-foreground py-6 text-center text-sm">
                                    Is mahine abhi tankhwa nahi di.
                                </p>
                            )}
                        </div>
                    ) : (
                        payroll && (
                            <div
                                className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                                style={{
                                    animation: 'dashRise .5s ease-out .5s both',
                                }}
                            >
                                <div className="mb-3 flex items-center justify-between">
                                    <div className="flex items-center gap-2 text-sm font-semibold">
                                        <Wallet className="size-4 text-indigo-500" />{' '}
                                        Aakhri Payroll
                                    </div>
                                    {can('hr.payroll.run') && (
                                        <CardLink href="/hr/payroll/statutory-report">
                                            Report
                                        </CardLink>
                                    )}
                                </div>
                                <div className="space-y-2 text-sm">
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">
                                            Mahina
                                        </span>
                                        <span className="font-medium">
                                            {payroll.period}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">
                                            Mulazim
                                        </span>
                                        <span className="font-medium tabular-nums">
                                            {payroll.employees}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">
                                            Kul Tankhwa
                                        </span>
                                        <span className="font-mono tabular-nums">
                                            {money(payroll.gross)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between border-t pt-2">
                                        <span className="text-muted-foreground">
                                            Haath mein
                                        </span>
                                        <span className="font-mono text-base font-bold tabular-nums">
                                            {money(payroll.net)}
                                        </span>
                                    </div>
                                    <div className="pt-1">
                                        <span className="rounded-full bg-emerald-500/10 px-2 py-0.5 text-xs font-medium text-emerald-600 dark:text-emerald-400">
                                            {statusLabel(payroll.status)}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        )
                    )}
                </div>

                {/* Modules — Poora mode only */}
                {!simple && (
                    <div>
                        <h2 className="text-muted-foreground mb-3 text-sm font-semibold tracking-wide uppercase">
                            Modules
                        </h2>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {modules.map((m, i) => {
                                const allowed =
                                    !m.permission || can(m.permission);
                                const cardClass = `dash-anim group relative flex h-32 w-full flex-col justify-between overflow-hidden rounded-2xl p-4 text-left text-white shadow-md transition-all ${allowed ? 'cursor-pointer hover:-translate-y-1 hover:shadow-xl' : 'opacity-60'}`;
                                const style = {
                                    ...gradient(m.from, m.to),
                                    animation: `dashRise .5s ease-out ${0.4 + i * 0.05}s both`,
                                };
                                const inner = (
                                    <>
                                        <m.icon className="absolute -right-4 -bottom-4 size-24 opacity-20 transition-transform group-hover:scale-110" />
                                        <div className="relative flex items-start justify-between">
                                            <div className="flex size-11 items-center justify-center rounded-xl bg-white/20 backdrop-blur">
                                                <m.icon className="size-6" />
                                            </div>
                                        </div>
                                        <div className="relative">
                                            <div className="text-lg font-bold">
                                                {m.title}
                                            </div>
                                            <div className="text-xs text-white/80">
                                                {m.desc}
                                            </div>
                                        </div>
                                    </>
                                );
                                return allowed ? (
                                    <button
                                        key={m.title}
                                        type="button"
                                        onClick={() => router.visit(m.href)}
                                        style={style}
                                        className={cardClass}
                                    >
                                        {inner}
                                    </button>
                                ) : (
                                    <div
                                        key={m.title}
                                        style={style}
                                        className={cardClass}
                                    >
                                        {inner}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                {/* Fiscal + workspace — Poora mode only */}
                {!simple && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .5s both',
                            }}
                        >
                            <div className="mb-3 flex items-center gap-2 text-sm font-semibold">
                                <CalendarRange className="size-4 text-indigo-500" />{' '}
                                Fiscal Year
                            </div>
                            {fiscalYear ? (
                                <div className="space-y-2 text-sm">
                                    <div className="text-xl font-bold">
                                        {fiscalYear.name}
                                    </div>
                                    <div className="text-muted-foreground tabular-nums">
                                        {fiscalYear.starts_on} →{' '}
                                        {fiscalYear.ends_on}
                                    </div>
                                    <div className="flex gap-4 pt-1">
                                        <span>
                                            <span className="text-muted-foreground">
                                                Status{' '}
                                            </span>
                                            <span className="font-medium capitalize">
                                                {fiscalYear.status}
                                            </span>
                                        </span>
                                        <span>
                                            <span className="text-muted-foreground">
                                                Open periods{' '}
                                            </span>
                                            <span className="font-medium tabular-nums">
                                                {stats.openPeriods}/
                                                {stats.periods}
                                            </span>
                                        </span>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-muted-foreground text-sm">
                                    No fiscal year configured.
                                </p>
                            )}
                        </div>

                        <div
                            className="dash-anim bg-card rounded-2xl border p-5 shadow-sm"
                            style={{
                                animation: 'dashRise .5s ease-out .55s both',
                            }}
                        >
                            <div className="mb-3 flex items-center gap-2 text-sm font-semibold">
                                <Building2 className="size-4 text-emerald-500" />{' '}
                                Workspace
                            </div>
                            <dl className="grid grid-cols-2 gap-3 text-sm">
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        Company
                                    </dt>
                                    <dd className="font-medium">
                                        {company?.name ?? '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        Your role
                                    </dt>
                                    <dd className="font-medium">
                                        {role ?? '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        Team members
                                    </dt>
                                    <dd className="font-medium tabular-nums">
                                        {stats.members}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        Currencies
                                    </dt>
                                    <dd className="font-medium tabular-nums">
                                        {stats.currencies}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

function KpiTile({
    tile,
    currency,
    index,
    wide = false,
}: {
    tile: Tile;
    currency: string;
    index: number;
    /** Span two columns (an odd last tile), so no tile sits alone on its row. */
    wide?: boolean;
}) {
    const v = useCountUp(tile.value);
    return (
        <div
            className={`dash-anim relative overflow-hidden rounded-2xl p-4 text-white shadow-md transition-transform hover:-translate-y-1 ${wide ? 'sm:col-span-2' : ''}`}
            style={{
                ...gradient(tile.from, tile.to),
                animation: `dashRise .5s ease-out ${0.05 + index * 0.05}s both`,
            }}
        >
            <tile.icon className="absolute -right-3 -bottom-3 size-20 opacity-20" />
            <div className="relative">
                <div className="text-xs font-medium tracking-wide text-white/80 uppercase">
                    {tile.label}
                </div>
                <div className="mt-2 font-mono text-2xl font-bold tabular-nums">
                    {money(v)}
                </div>
                <div className="text-xs font-medium text-white/70">
                    {currency}
                </div>
            </div>
        </div>
    );
}

/** Small "Sab dekhein →" style link in a card header. */
function CardLink({ href, children }: { href: string; children: ReactNode }) {
    return (
        <Link
            href={href}
            className="inline-flex shrink-0 items-center gap-0.5 py-1 text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400"
        >
            {children}
            <ChevronRight className="size-3.5" />
        </Link>
    );
}

function PositionRow({
    label,
    value,
    currency,
    accent,
    negative,
}: {
    label: string;
    value: number;
    currency: string;
    accent: string;
    negative?: boolean;
}) {
    return (
        <div className="flex items-center justify-between">
            <span className="text-muted-foreground flex items-center gap-2">
                <span
                    className="size-2 rounded-full"
                    style={{ backgroundColor: accent }}
                />
                {label}
            </span>
            <span
                className={`font-mono font-medium tabular-nums ${negative ? 'text-rose-600 dark:text-rose-400' : ''}`}
            >
                {money(value)}{' '}
                <span className="text-muted-foreground text-xs">
                    {currency}
                </span>
            </span>
        </div>
    );
}

function TrendChart({ data, currency }: { data: Trend[]; currency: string }) {
    const [grown, setGrown] = useState(false);
    useEffect(() => {
        const t = setTimeout(() => setGrown(true), 80);
        return () => clearTimeout(t);
    }, []);
    const max = Math.max(1, ...data.flatMap((d) => [d.revenue, d.expense]));

    return (
        <div className="bg-card h-full rounded-2xl border p-5 shadow-sm">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2 text-sm font-semibold">
                    <BarChart3 className="size-4 text-indigo-500" /> Revenue vs
                    Expense
                </div>
                <div className="flex items-center gap-4 text-xs">
                    <span className="flex items-center gap-1.5">
                        <span
                            className="size-2.5 rounded-sm"
                            style={gradient('#6366f1', '#4338ca')}
                        />{' '}
                        Revenue
                    </span>
                    <span className="flex items-center gap-1.5">
                        <span
                            className="size-2.5 rounded-sm"
                            style={gradient('#f43f5e', '#be185d')}
                        />{' '}
                        Expense
                    </span>
                </div>
            </div>
            <div className="flex h-48 items-end gap-3 sm:gap-6">
                {data.map((d) => (
                    <div
                        key={d.month}
                        className="flex flex-1 flex-col items-center gap-2"
                    >
                        <div className="flex h-40 w-full items-end justify-center gap-1.5">
                            <div
                                title={`Revenue: ${money(d.revenue)} ${currency}`}
                                className="w-4 rounded-t-md transition-[height] duration-700 ease-out sm:w-5"
                                style={{
                                    ...gradient('#6366f1', '#4338ca'),
                                    height: grown
                                        ? `${Math.max(2, (d.revenue / max) * 100)}%`
                                        : '0%',
                                }}
                            />
                            <div
                                title={`Expense: ${money(d.expense)} ${currency}`}
                                className="w-4 rounded-t-md transition-[height] duration-700 ease-out sm:w-5"
                                style={{
                                    ...gradient('#f43f5e', '#be185d'),
                                    height: grown
                                        ? `${Math.max(2, (d.expense / max) * 100)}%`
                                        : '0%',
                                }}
                            />
                        </div>
                        <span className="text-muted-foreground text-xs">
                            {d.month}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function PartyList({
    rows,
    accent,
    emptyLabel,
}: {
    rows: Party[];
    accent: string;
    emptyLabel: string;
}) {
    if (rows.length === 0) {
        return (
            <p className="text-muted-foreground py-6 text-center text-sm">
                {emptyLabel}
            </p>
        );
    }
    const max = Math.max(1, ...rows.map((r) => r.balance));
    return (
        <div className="space-y-3">
            {rows.map((r) => (
                <div key={r.name}>
                    <div className="mb-1 flex items-center justify-between text-sm">
                        <span className="truncate">{r.name}</span>
                        <span className="ml-2 shrink-0 font-mono text-xs font-semibold tabular-nums">
                            {money(r.balance)}
                        </span>
                    </div>
                    <div className="bg-muted h-1.5 overflow-hidden rounded-full">
                        <div
                            className="h-full rounded-full transition-all duration-700 ease-out"
                            style={{
                                backgroundColor: accent,
                                width: `${(r.balance / max) * 100}%`,
                            }}
                        />
                    </div>
                </div>
            ))}
        </div>
    );
}

function TopItems({ items }: { items: TopItem[] }) {
    if (items.length === 0) {
        return (
            <p className="text-muted-foreground py-6 text-center text-sm">
                Godown mein abhi koi maal nahi.
            </p>
        );
    }
    const max = Math.max(1, ...items.map((i) => i.value));
    return (
        <div className="space-y-3">
            {items.map((it) => (
                <div key={it.code}>
                    <div className="mb-1 flex items-center justify-between text-sm">
                        <span className="truncate">
                            <span className="text-muted-foreground font-mono text-xs">
                                {it.code}
                            </span>{' '}
                            {it.name}
                        </span>
                        <span className="ml-2 shrink-0 font-mono text-xs font-semibold tabular-nums">
                            {money(it.value)}
                        </span>
                    </div>
                    <div className="bg-muted h-2 overflow-hidden rounded-full">
                        <div
                            className="h-full rounded-full transition-all duration-700 ease-out"
                            style={{
                                ...gradient('#f59e0b', '#c2410c'),
                                width: `${(it.value / max) * 100}%`,
                            }}
                        />
                    </div>
                </div>
            ))}
        </div>
    );
}

/**
 * Is the record safe? The server writes a database backup every night at 02:00;
 * this shows the owner (admins only) when the last one was made. A missing or
 * old backup is shown in amber — it usually means the server's scheduler is
 * not running, which only the person who runs the server can fix.
 */
function BackupBadge({ backup }: { backup: Backup }) {
    const fresh = backup.days !== null && backup.days <= 1;

    if (fresh) {
        return (
            <div className="flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-700 dark:text-emerald-300">
                <ShieldCheck className="size-4 shrink-0" />
                <span>
                    Record mehfooz hai — aakhri backup:{' '}
                    <span className="font-medium">{backup.last_at}</span>
                </span>
            </div>
        );
    }

    return (
        <div className="flex items-start gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-3 py-2.5 text-sm text-amber-800 dark:text-amber-300">
            <ShieldAlert className="mt-0.5 size-4 shrink-0" />
            <div>
                <div className="font-semibold">
                    {backup.last_at
                        ? `Backup ${backup.days} din purana hai (aakhri: ${backup.last_at})`
                        : 'Abhi tak koi backup nahi bana'}
                </div>
                <div className="text-xs opacity-90">
                    Record ki hifazat ke liye server par roz ka backup chalu
                    karwayein — jo shakhs server chalata hai us se kahein.
                </div>
            </div>
        </div>
    );
}
