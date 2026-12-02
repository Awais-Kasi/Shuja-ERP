import { Head, Link } from '@inertiajs/react';
import {
    ArrowRight,
    Boxes,
    Landmark,
    Receipt,
    ShoppingCart,
    Truck,
    Users,
} from 'lucide-react';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';

type ReportLink = {
    title: string;
    desc: string;
    href: string;
    permission?: string;
    advanced?: boolean;
};
type Group = { label: string; icon: typeof Receipt; reports: ReportLink[] };

const GROUPS: Group[] = [
    {
        label: 'Bikri (Sales)',
        icon: Receipt,
        reports: [
            {
                title: 'Bikri Register',
                desc: 'Ek muddat ki saari bikri (invoices), tax aur total ke sath.',
                href: '/sales/sales-register',
                permission: 'sales.order.manage',
            },
            {
                title: 'Customer Khata (Lena)',
                desc: 'Har customer se kitna lena baqaya hai.',
                href: '/sales/customer-ledger',
                permission: 'sales.order.manage',
            },
            {
                title: 'Lena — Umar ke hisaab se',
                desc: 'Customers se lena, kitna purana hai us hisaab se.',
                href: '/reports/aged-receivables',
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Sales Tax Return',
                desc: 'Ek muddat ka output vs input tax, ledger se juRa.',
                href: '/reports/sales-tax',
                permission: 'accounting.report.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Khareed (Purchase)',
        icon: ShoppingCart,
        reports: [
            {
                title: 'Khareed Register',
                desc: 'Ek muddat ki saari khareed (bills), tax aur total ke sath.',
                href: '/purchase/purchase-register',
                permission: 'purchase.order.manage',
            },
            {
                title: 'Supplier Khata (Dena)',
                desc: 'Har supplier ko kitna dena baqaya hai.',
                href: '/purchase/supplier-ledger',
                permission: 'purchase.order.manage',
            },
            {
                title: 'Dena — Umar ke hisaab se',
                desc: 'Suppliers ko dena, kitna purana hai us hisaab se.',
                href: '/reports/aged-payables',
                permission: 'accounting.report.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Maal (Inventory)',
        icon: Boxes,
        reports: [
            {
                title: 'Maujooda Stock',
                desc: 'Har maal aur godown ka mojooda stock aur qeemat.',
                href: '/inventory/stock-balance',
                permission: 'inventory.stock.view',
            },
            {
                title: 'Stock Khata',
                desc: 'Har stock ki aamad-o-raft (in/out), wajah ke sath.',
                href: '/inventory/stock-ledger',
                permission: 'inventory.stock.view',
                advanced: true,
            },
            {
                title: 'Stock ki Qeemat',
                desc: 'Kul maal ki qeemat, har item ke hisaab se.',
                href: '/reports/inventory-valuation',
                permission: 'inventory.valuation.view',
                advanced: true,
            },
            {
                title: 'Purana Stock (Aging)',
                desc: 'Maal kitne arse se paRa hai, umar ke hisaab se.',
                href: '/reports/stock-aging',
                permission: 'inventory.valuation.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Munshi (Accounting)',
        icon: Landmark,
        reports: [
            {
                title: 'Nafa-Nuksan (Profit & Loss)',
                desc: 'Aamdani, maal ki lagat aur kharchay — kitna munafa.',
                href: '/accounting/income-statement',
                permission: 'accounting.report.view',
            },
            {
                title: 'Trial Balance',
                desc: 'Har account ka balance — saboot ke books barabar hain.',
                href: '/accounting/trial-balance',
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'General Ledger',
                desc: 'Kisi account par ek muddat ki saari postings.',
                href: '/accounting/general-ledger',
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Balance Sheet',
                desc: 'Assets, liabilities aur equity ek waqt par.',
                href: '/accounting/balance-sheet',
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Cash Flow',
                desc: 'Cash kahan se aaya aur kahan gaya.',
                href: '/accounting/cash-flow',
                permission: 'accounting.report.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Agent ka Maal',
        icon: Truck,
        reports: [
            {
                title: 'Agent ke paas Maal',
                desc: 'Har agent ke paas maal, ledger se barabar.',
                href: '/consignment/stock',
                permission: 'consignment.manage',
                advanced: true,
            },
        ],
    },
    {
        label: 'Tankhwa (Payroll)',
        icon: Users,
        reports: [
            {
                title: 'Statutory Report',
                desc: 'Tax, EOBI aur PF ke total ek payroll muddat ke.',
                href: '/hr/payroll/statutory-report',
                permission: 'hr.payroll.run',
                advanced: true,
            },
        ],
    },
];

export default function ReportsHub() {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const groups = GROUPS.map((g) => ({
        ...g,
        reports: g.reports.filter(
            (r) =>
                (!r.permission || can(r.permission)) &&
                !(simple && r.advanced),
        ),
    })).filter((g) => g.reports.length > 0);

    return (
        <>
            <Head title="Reports" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Reports (Hisaab-Kitaab)
                    </h1>
                    <p className="text-muted-foreground text-sm">
                        System ki saari reportein, module ke hisaab se. Kisi ko
                        kholne ke liye dabayein.
                        {simple && (
                            <>
                                {' '}
                                Zyada tafseeli (accountant wali) reportein dekhne
                                ke liye sidebar se <b>"Poora"</b> mode on karein.
                            </>
                        )}
                    </p>
                </div>

                {groups.length === 0 && (
                    <div className="text-muted-foreground rounded-xl border p-10 text-center">
                        Aap ko kisi report ki ijazat nahi. Admin se kahein.
                    </div>
                )}

                <div className="flex flex-col gap-8">
                    {groups.map((g) => {
                        const Icon = g.icon;
                        return (
                            <section
                                key={g.label}
                                className="flex flex-col gap-3"
                            >
                                <div className="flex items-center gap-2">
                                    <span className="bg-primary/10 text-primary flex size-7 items-center justify-center rounded-lg">
                                        <Icon className="size-4" />
                                    </span>
                                    <h2 className="text-base font-semibold tracking-tight">
                                        {g.label}
                                    </h2>
                                    <span className="bg-muted text-muted-foreground ml-1 rounded-full px-2 py-0.5 text-xs">
                                        {g.reports.length}
                                    </span>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    {g.reports.map((r) => (
                                        <Link
                                            key={r.href}
                                            href={r.href}
                                            className="group hover:border-primary/60 hover:bg-accent/40 flex flex-col gap-1 rounded-xl border p-4 transition"
                                        >
                                            <div className="flex items-center justify-between">
                                                <span className="font-medium">
                                                    {r.title}
                                                </span>
                                                <ArrowRight className="text-muted-foreground group-hover:text-primary size-4 transition-transform group-hover:translate-x-0.5" />
                                            </div>
                                            <span className="text-muted-foreground text-xs leading-relaxed">
                                                {r.desc}
                                            </span>
                                        </Link>
                                    ))}
                                </div>
                            </section>
                        );
                    })}
                </div>
            </div>
        </>
    );
}
