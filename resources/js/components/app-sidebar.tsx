import {
    ArrowLeftRight,
    Banknote,
    BarChart3,
    BookOpen,
    BookOpenText,
    BookUser,
    Boxes,
    Building2,
    CalendarCheck,
    CalendarClock,
    CalendarRange,
    ClipboardList,
    Coins,
    Contact,
    Factory,
    FileText,
    HandCoins,
    LayoutGrid,
    Landmark,
    ListTree,
    Package,
    PackageCheck,
    Receipt,
    ReceiptText,
    Repeat,
    Route,
    Ruler,
    Scale,
    ScrollText,
    ShieldCheck,
    ShoppingCart,
    Target,
    TrendingDown,
    TrendingUp,
    Undo2,
    Truck,
    Users,
    Wallet,
    Warehouse,
    Zap,
} from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { ModeToggle } from '@/components/mode-toggle';
import { CompanySwitcher } from '@/components/company-switcher';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
} from '@/components/ui/sidebar';
import { usePermissions } from '@/hooks/use-permissions';
import { useAppMode } from '@/hooks/use-app-mode';
import type { NavItem } from '@/types';

type NavItemX = NavItem & { advanced?: boolean };
type NavGroupX = { label: string; advanced?: boolean; items: NavItemX[] };

const navGroups: NavGroupX[] = [
    {
        label: 'Home',
        items: [
            {
                title: 'Ghar (Dashboard)',
                href: '/dashboard',
                icon: LayoutGrid,
                permission: 'dashboard.view',
            },
            {
                title: 'Nai Bikri',
                href: '/sales/quick',
                icon: Zap,
                permission: 'sales.invoice.post',
            },
            {
                title: 'Nai Khareed',
                href: '/purchase/quick',
                icon: ShoppingCart,
                permission: 'purchase.bill.post',
            },
            {
                title: 'Nai Kharcha',
                href: '/expense',
                icon: Wallet,
                permission: 'purchase.payment.manage',
            },
            {
                title: 'Udhaar (Lena / Dena)',
                href: '/udhaar',
                icon: HandCoins,
                permission: 'sales.order.manage',
            },
            {
                title: 'Aaj ka Hisaab',
                href: '/day-book',
                icon: CalendarRange,
                permission: 'accounting.report.view',
            },
            {
                title: 'Saare Reports',
                href: '/reports',
                icon: BarChart3,
                permission: 'dashboard.view',
            },
        ],
    },
    {
        label: 'Maal (Stock)',
        items: [
            {
                title: 'Items',
                href: '/inventory/items',
                icon: Package,
                permission: 'inventory.item.view',
            },
            {
                title: 'Units',
                href: '/inventory/uoms',
                icon: Ruler,
                permission: 'inventory.item.view',
                advanced: true,
            },
            {
                title: 'Godowns',
                href: '/inventory/warehouses',
                icon: Warehouse,
                permission: 'inventory.item.view',
                advanced: true,
            },
            {
                title: 'Stock on Hand',
                href: '/inventory/stock-balance',
                icon: Boxes,
                permission: 'inventory.stock.view',
            },
            {
                title: 'Stock Khata',
                href: '/inventory/stock-ledger',
                icon: ScrollText,
                permission: 'inventory.stock.view',
                advanced: true,
            },
            {
                title: 'Stock Value',
                href: '/reports/inventory-valuation',
                icon: Scale,
                permission: 'inventory.valuation.view',
                advanced: true,
            },
            {
                title: 'Stock Aging',
                href: '/reports/stock-aging',
                icon: CalendarClock,
                permission: 'inventory.valuation.view',
                advanced: true,
            },
            {
                title: 'Stock Adjustment',
                href: '/inventory/adjustments',
                icon: ClipboardList,
                permission: 'inventory.stock.view',
            },
            {
                title: 'Godown Transfer',
                href: '/inventory/transfers',
                icon: ArrowLeftRight,
                permission: 'inventory.stock.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Khareed (Buy)',
        items: [
            {
                title: 'Suppliers',
                href: '/purchase/suppliers',
                icon: Building2,
                permission: 'purchase.supplier.manage',
            },
            {
                title: 'Purchase Orders',
                href: '/purchase/orders',
                icon: ShoppingCart,
                permission: 'purchase.order.manage',
                advanced: true,
            },
            {
                title: 'Goods Received (GRN)',
                href: '/purchase/receipts',
                icon: PackageCheck,
                permission: 'purchase.grn.create',
                advanced: true,
            },
            {
                title: 'Purchase Bills',
                href: '/purchase/bills',
                icon: ReceiptText,
                permission: 'purchase.bill.post',
                advanced: true,
            },
            {
                title: 'Paisa Diya (Supplier)',
                href: '/purchase/payments',
                icon: Banknote,
                permission: 'purchase.payment.manage',
            },
            {
                title: 'Maal Wapsi (Supplier)',
                href: '/purchase/returns',
                icon: Undo2,
                permission: 'purchase.return.create',
            },
            {
                title: 'Supplier Khata',
                href: '/purchase/supplier-ledger',
                icon: BookUser,
                permission: 'purchase.order.manage',
                advanced: true,
            },
            {
                title: 'Purchase Register',
                href: '/purchase/purchase-register',
                icon: ClipboardList,
                permission: 'purchase.order.manage',
                advanced: true,
            },
        ],
    },
    {
        label: 'Bikri (Sell)',
        items: [
            {
                title: 'Customers',
                href: '/sales/customers',
                icon: Contact,
                permission: 'sales.customer.manage',
            },
            {
                title: 'Sales Orders',
                href: '/sales/orders',
                icon: FileText,
                permission: 'sales.order.manage',
                advanced: true,
            },
            {
                title: 'Sales Invoices',
                href: '/sales/invoices',
                icon: Receipt,
                permission: 'sales.invoice.post',
            },
            {
                title: 'Paisa Aaya (Customer)',
                href: '/sales/receipts',
                icon: HandCoins,
                permission: 'sales.receipt.manage',
            },
            {
                title: 'Maal Wapsi (Customer)',
                href: '/sales/returns',
                icon: Undo2,
                permission: 'sales.return.create',
            },
            {
                title: 'Customer Khata',
                href: '/sales/customer-ledger',
                icon: BookOpen,
                permission: 'sales.order.manage',
                advanced: true,
            },
            {
                title: 'Sales Register',
                href: '/sales/sales-register',
                icon: ClipboardList,
                permission: 'sales.order.manage',
                advanced: true,
            },
        ],
    },
    {
        label: 'Banana (Production)',
        advanced: true,
        items: [
            {
                title: 'Recipe (BOM)',
                href: '/manufacturing/boms',
                icon: ListTree,
                permission: 'manufacturing.bom.manage',
            },
            {
                title: 'Work Orders',
                href: '/manufacturing/work-orders',
                icon: Factory,
                permission: 'manufacturing.workorder.manage',
            },
        ],
    },
    {
        label: 'Agent ka Maal',
        advanced: true,
        items: [
            {
                title: 'Trips (Landed Cost)',
                href: '/consignment/trips',
                icon: Route,
                permission: 'consignment.manage',
            },
            {
                title: 'Agent Dispatch',
                href: '/consignment/dispatches',
                icon: Truck,
                permission: 'consignment.manage',
            },
            {
                title: 'Agent Settlement',
                href: '/consignment/settlements',
                icon: HandCoins,
                permission: 'consignment.settle',
            },
            {
                title: 'Agent Stock',
                href: '/consignment/stock',
                icon: Boxes,
                permission: 'consignment.manage',
            },
        ],
    },
    {
        label: 'Hisaab-Kitaab (Reports)',
        items: [
            {
                title: 'Profit & Loss',
                href: '/accounting/income-statement',
                icon: TrendingUp,
                permission: 'accounting.report.view',
            },
            {
                title: 'Balance Sheet',
                href: '/accounting/balance-sheet',
                icon: BookOpen,
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Cash Flow',
                href: '/accounting/cash-flow',
                icon: ArrowLeftRight,
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Trial Balance',
                href: '/accounting/trial-balance',
                icon: Scale,
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Receivables Aging',
                href: '/reports/aged-receivables',
                icon: BookUser,
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Payables Aging',
                href: '/reports/aged-payables',
                icon: BookUser,
                permission: 'accounting.report.view',
                advanced: true,
            },
            {
                title: 'Sales Tax',
                href: '/reports/sales-tax',
                icon: ReceiptText,
                permission: 'accounting.report.view',
                advanced: true,
            },
        ],
    },
    {
        label: 'Mulazim (Staff)',
        items: [
            {
                title: 'Tankhwa Dein',
                href: '/hr/tankhwa',
                icon: HandCoins,
                permission: 'hr.payroll.pay',
            },
            {
                title: 'Employees',
                href: '/hr/employees',
                icon: Users,
                permission: 'hr.employee.view',
            },
            {
                title: 'Attendance',
                href: '/hr/attendance',
                icon: CalendarCheck,
                permission: 'hr.attendance.manage',
            },
            {
                title: 'Payroll',
                href: '/hr/payroll',
                icon: Wallet,
                permission: 'hr.payroll.run',
                advanced: true,
            },
            {
                title: 'Daily Wages',
                href: '/hr/wages',
                icon: Coins,
                permission: 'hr.payroll.run',
            },
        ],
    },
    {
        label: 'Munshi (Accountant)',
        advanced: true,
        items: [
            {
                title: 'Account Heads',
                href: '/accounting/accounts',
                icon: Landmark,
                permission: 'accounting.account.view',
            },
            {
                title: 'Vouchers',
                href: '/accounting/journals',
                icon: BookOpenText,
                permission: 'accounting.journal.view',
            },
            {
                title: 'Recurring Vouchers',
                href: '/accounting/recurring',
                icon: Repeat,
                permission: 'accounting.recurring.view',
            },
            {
                title: 'FX Revaluation',
                href: '/accounting/fx-revaluation',
                icon: Coins,
                permission: 'accounting.fx.view',
            },
            {
                title: 'Bank Reconciliation',
                href: '/banking/reconciliations',
                icon: Landmark,
                permission: 'banking.view',
            },
            {
                title: 'Period Close',
                href: '/accounting/periods',
                icon: CalendarClock,
                permission: 'accounting.period.lock',
            },
            {
                title: 'Budgets',
                href: '/budgeting/budgets',
                icon: Target,
                permission: 'budget.view',
            },
            {
                title: 'Fixed Assets',
                href: '/assets',
                icon: Building2,
                permission: 'fixedasset.view',
            },
            {
                title: 'Depreciation',
                href: '/assets/depreciation',
                icon: TrendingDown,
                permission: 'fixedasset.depreciate',
            },
        ],
    },
    {
        label: 'Settings',
        items: [
            {
                title: 'Users',
                href: '/admin/users',
                icon: Users,
                permission: 'user.manage',
            },
            {
                title: 'Roles & Permissions',
                href: '/admin/roles',
                icon: ShieldCheck,
                permission: 'role.manage',
                advanced: true,
            },
            {
                title: 'Companies',
                href: '/admin/companies',
                icon: Building2,
                permission: 'company.manage',
            },
            {
                title: 'Audit Log',
                href: '/admin/audit',
                icon: ScrollText,
                permission: 'audit.view',
                advanced: true,
            },
        ],
    },
];

export function AppSidebar() {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const version = (usePage().props as { version?: string }).version;
    const simple = mode === 'simple';

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <CompanySwitcher />
                <ModeToggle />
            </SidebarHeader>

            <SidebarContent>
                {navGroups.map((group) => {
                    // In Simple mode, hide whole "advanced" groups and advanced items.
                    if (simple && group.advanced) {
                        return null;
                    }
                    const items = group.items.filter(
                        (item) =>
                            (!item.permission || can(item.permission)) &&
                            !(simple && item.advanced),
                    );
                    if (items.length === 0) {
                        return null;
                    }

                    return (
                        <NavMain
                            key={group.label}
                            label={group.label}
                            items={items}
                        />
                    );
                })}
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
                {version && (
                    <a
                        href="/version"
                        target="_blank"
                        rel="noopener"
                        className="text-muted-foreground/70 hover:text-muted-foreground px-2 pb-1 text-center text-[10px] tracking-wide group-data-[collapsible=icon]:hidden"
                    >
                        Shuja ERP v{version}
                    </a>
                )}
            </SidebarFooter>
        </Sidebar>
    );
}
