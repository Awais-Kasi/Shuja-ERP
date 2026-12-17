import {
    Activity,
    ArrowDownToLine,
    ArrowLeftRight,
    ArrowRightLeft,
    ArrowUpFromLine,
    Banknote,
    BookOpen,
    BookText,
    BookUser,
    Boxes,
    BriefcaseBusiness,
    Building,
    Calculator,
    CalendarCheck,
    CalendarClock,
    CalendarRange,
    ChartColumn,
    CircleDollarSign,
    ClipboardList,
    ClipboardPenLine,
    Coins,
    Contact,
    Factory,
    FileDown,
    FileSpreadsheet,
    FileText,
    FileUp,
    HandCoins,
    Handshake,
    History,
    Hourglass,
    House,
    KeyRound,
    Landmark,
    Layers,
    ListChecks,
    ListTree,
    LockKeyhole,
    MoveDownLeft,
    MoveUpRight,
    NotebookPen,
    NotebookTabs,
    Package,
    PackageCheck,
    PackageOpen,
    Percent,
    PiggyBank,
    Receipt,
    ReceiptText,
    Redo2,
    Repeat,
    Route,
    Ruler,
    Scale,
    ScrollText,
    ShieldCheck,
    ShoppingCart,
    Store,
    SunMoon,
    Table2,
    Target,
    TrendingDown,
    TrendingUp,
    Truck,
    Undo2,
    UserCog,
    UserRound,
    Users,
    Wallet,
    WalletCards,
    Warehouse,
    Zap,
    type LucideIcon,
} from 'lucide-react';

/**
 * ONE source of truth for the app's navigation: the sidebar, the phone tab bar,
 * the "Dhoondo" screen results (and anything else that needs a screen's name,
 * icon or link) read from here, so every place says the same thing.
 *
 * Every label is the screen's canonical name (same as its page title/heading).
 * Every icon is used once, so the icon-only sidebar and slow readers can tell
 * screens apart by picture.
 */

/** Where an item shows in Aasaan (Simple) mode. */
export type NavSimple =
    /** Always visible (Ghar, "Kaam Karein", "Hisaab Dekhein"). */
    | 'show'
    /** Tucked inside the collapsible "Aur" group. */
    | 'more'
    /** Only in Poora (Full) mode. */
    | 'hide';

export type NavEntry = {
    key: string;
    /** Canonical Roman-Urdu screen name. */
    label: string;
    /** Tiny English helper — tooltip, search keyword, Full-mode suffix. */
    hint?: string;
    href: string;
    /** Ability needed to see the item; omit for everyone. */
    perm?: string;
    icon: LucideIcon;
    simple: NavSimple;
    /** Extra URL prefixes this item owns for the "you are here" highlight. */
    activeMatch?: string[];
    /**
     * Weak prefixes: used only when NO visible item matches the URL at all
     * (e.g. Udhaar's "Khata" buttons open a customer statement that has no
     * menu row of its own in Aasaan mode). A prefix ending in "/" matches the
     * pages below it only, not the bare path.
     */
    fallbackMatch?: string[];
    /** Extra words for the Dhoondo search (Urdu + English). */
    keywords?: string[];
};

export type NavGroupDef = {
    key: string;
    /** Heading; empty for the top block (Ghar) which has no heading. */
    label: string;
    hint?: string;
    /** Collapsible groups start closed; the rest are always open. */
    collapsible: boolean;
    items: NavEntry[];
};

/* ------------------------------------------------------------------ */
/* Top + the two everyday groups (both modes, always open)            */
/* ------------------------------------------------------------------ */

const GHAR: NavEntry = {
    key: 'ghar',
    label: 'Ghar',
    hint: 'Dashboard',
    href: '/dashboard',
    perm: 'dashboard.view',
    icon: House,
    simple: 'show',
    keywords: ['home', 'shuru'],
};

const KAAM: NavEntry[] = [
    {
        key: 'bikri.nai',
        label: 'Nai Bikri',
        hint: 'Sale / cash memo',
        href: '/sales/quick',
        perm: 'sales.invoice.post',
        icon: Zap,
        simple: 'show',
        keywords: ['sell', 'bechna', 'becha', 'invoice', 'cash memo'],
    },
    {
        key: 'khareed.nai',
        label: 'Nai Khareed',
        hint: 'Purchase',
        href: '/purchase/quick',
        perm: 'purchase.bill.post',
        icon: ShoppingCart,
        simple: 'show',
        // After a quick purchase the app opens the bill / maal ki rasid page.
        fallbackMatch: ['/purchase/bills/', '/purchase/receipts/'],
        keywords: ['buy', 'kharidari', 'khareedna', 'maal liya'],
    },
    {
        key: 'paisa.aaya',
        label: 'Paisa Aaya',
        hint: 'Receipt, gahak se',
        href: '/sales/receipts/create',
        perm: 'sales.receipt.manage',
        icon: ArrowDownToLine,
        simple: 'show',
        activeMatch: ['/sales/receipts'],
        keywords: ['receive', 'wusool', 'customer payment', 'jama'],
    },
    {
        key: 'paisa.diya',
        label: 'Paisa Diya',
        hint: 'Payment, supplier ko',
        href: '/purchase/payments/create',
        perm: 'purchase.payment.manage',
        icon: ArrowUpFromLine,
        simple: 'show',
        activeMatch: ['/purchase/payments'],
        keywords: ['pay', 'adaigi', 'supplier payment'],
    },
    {
        key: 'kharcha',
        label: 'Nai Kharcha',
        hint: 'Expense: kiraya, bijli',
        href: '/expense',
        perm: 'purchase.payment.manage',
        icon: Wallet,
        simple: 'show',
        keywords: ['kharch', 'kiraya', 'bijli', 'gas', 'petrol'],
    },
    {
        key: 'paisa.transfer',
        label: 'Cash ↔ Bank',
        hint: 'Paisa ek khate se doosre mein',
        href: '/transfer',
        perm: 'purchase.payment.manage',
        icon: ArrowRightLeft,
        simple: 'show',
        activeMatch: ['/transfers'],
        keywords: [
            'jama',
            'deposit',
            'nikala',
            'withdraw',
            'atm',
            'cheque',
            'transfer',
            'bank se cash',
        ],
    },
    {
        key: 'hazri',
        label: 'Hazri',
        hint: 'Attendance',
        href: '/hr/attendance',
        perm: 'hr.attendance.manage',
        icon: CalendarCheck,
        simple: 'show',
        keywords: ['haziri', 'chutti', 'ghair hazir'],
    },
    {
        key: 'dihari',
        label: 'Dihari',
        hint: 'Daily wages',
        href: '/hr/wages',
        perm: 'hr.payroll.run',
        icon: Coins,
        simple: 'show',
        keywords: ['dehari', 'mazdoor', 'mazdoori', 'kg'],
    },
    {
        key: 'tankhwa.dein',
        label: 'Tankhwa Dein',
        hint: 'Pay salary',
        href: '/hr/tankhwa',
        perm: 'hr.payroll.pay',
        icon: HandCoins,
        simple: 'show',
        keywords: ['tankhwah', 'tankha', 'salary'],
    },
];

const DEKHEIN: NavEntry[] = [
    {
        key: 'aaj',
        label: 'Aaj ka Hisaab',
        hint: 'Day book / Roznamcha',
        href: '/day-book',
        perm: 'accounting.report.view',
        icon: CalendarRange,
        simple: 'show',
        keywords: ['today', 'roznamcha', 'daybook', 'cash'],
    },
    {
        key: 'udhaar',
        label: 'Udhaar (Lena / Dena)',
        hint: 'Receivable / payable',
        href: '/udhaar',
        perm: 'sales.order.manage',
        icon: BookUser,
        simple: 'show',
        // Its "Khata" buttons open these statements.
        fallbackMatch: [
            '/sales/customer-ledger/',
            '/purchase/supplier-ledger/',
        ],
        keywords: ['udhar', 'credit', 'baqaya', 'baqi', 'khata'],
    },
    {
        key: 'bank-accounts',
        label: 'Bank aur Cash',
        hint: 'Bank accounts, cash balance',
        href: '/bank-accounts',
        perm: 'accounting.account.view',
        icon: PiggyBank,
        simple: 'show',
        keywords: [
            'bank',
            'hbl',
            'meezan',
            'account',
            'cash',
            'naqdi',
            'balance',
        ],
    },
    {
        key: 'stock',
        label: 'Maujooda Stock',
        hint: 'Stock on hand',
        href: '/inventory/stock-balance',
        perm: 'inventory.stock.view',
        icon: Boxes,
        simple: 'show',
        keywords: ['inventory', 'maal kitna', 'godown'],
    },
    {
        key: 'reports',
        label: 'Saare Reports',
        hint: 'Nafa-Nuksan, Khata, Register',
        href: '/reports',
        perm: 'dashboard.view',
        icon: ChartColumn,
        simple: 'show',
        // Reports opened from the hub that have no menu row in Aasaan mode.
        fallbackMatch: [
            '/accounting/income-statement',
            '/accounting/trial-balance',
            '/accounting/general-ledger',
            '/accounting/balance-sheet',
            '/accounting/cash-flow',
            '/sales/sales-register',
            '/sales/customer-ledger',
            '/purchase/purchase-register',
            '/purchase/supplier-ledger',
            '/inventory/stock-ledger',
            '/consignment/stock',
            '/hr/payroll/statutory-report',
        ],
        keywords: ['report', 'reportein', 'hisaab kitaab', 'munafa'],
    },
];

/* ------------------------------------------------------------------ */
/* Module groups (Poora mode; 'more' items also live under "Aur")      */
/* ------------------------------------------------------------------ */

const BIKRI: NavEntry[] = [
    {
        key: 'bikri.fehrist',
        label: 'Bikri ke Bill',
        hint: 'Sales invoices / purane bill',
        href: '/sales/invoices',
        perm: 'sales.invoice.post',
        icon: Receipt,
        simple: 'more',
        keywords: ['invoice', 'bikri ki list'],
    },
    {
        key: 'bikri.wapsi',
        label: 'Gahak se Wapsi',
        hint: 'Sales return',
        href: '/sales/returns',
        perm: 'sales.return.create',
        icon: Undo2,
        simple: 'more',
        keywords: ['return', 'maal wapas', 'bikri wapsi'],
    },
    {
        key: 'gahak',
        label: 'Gahak',
        hint: 'Customers',
        href: '/sales/customers',
        perm: 'sales.customer.manage',
        icon: Contact,
        simple: 'more',
        keywords: ['customer', 'grahak'],
    },
    {
        key: 'paisa.aaya.fehrist',
        label: 'Paisa Aaya ki List',
        hint: 'Receipts list',
        href: '/sales/receipts',
        perm: 'sales.receipt.manage',
        icon: FileDown,
        simple: 'hide',
    },
    {
        key: 'bikri.order',
        label: 'Bikri Order',
        hint: 'Sales orders',
        href: '/sales/orders',
        perm: 'sales.order.manage',
        icon: FileText,
        simple: 'hide',
    },
    {
        key: 'customer.khata',
        label: 'Customer Khata',
        hint: 'Customer ledger',
        href: '/sales/customer-ledger',
        perm: 'sales.order.manage',
        icon: BookOpen,
        simple: 'hide',
        keywords: ['gahak khata', 'lena'],
    },
    {
        key: 'bikri.register',
        label: 'Bikri Register',
        hint: 'Sales register',
        href: '/sales/sales-register',
        perm: 'sales.order.manage',
        icon: FileSpreadsheet,
        simple: 'hide',
    },
];

const KHAREED: NavEntry[] = [
    {
        key: 'khareed.bill',
        label: 'Khareed ke Bill',
        hint: 'Purchase bills',
        href: '/purchase/bills',
        perm: 'purchase.bill.post',
        icon: ReceiptText,
        simple: 'hide',
        keywords: ['kharidari', 'bill'],
    },
    {
        key: 'khareed.wapsi',
        label: 'Supplier ko Wapsi',
        hint: 'Purchase return',
        href: '/purchase/returns',
        perm: 'purchase.return.create',
        icon: Redo2,
        simple: 'more',
        keywords: ['return', 'maal wapas', 'khareed wapsi'],
    },
    {
        key: 'supplier',
        label: 'Supplier',
        hint: 'Suppliers',
        href: '/purchase/suppliers',
        perm: 'purchase.supplier.manage',
        icon: Store,
        simple: 'more',
        keywords: ['vendor', 'maal wale'],
    },
    {
        key: 'kharcha.fehrist',
        label: 'Saare Kharchay',
        hint: 'Expenses list, edit + undo',
        href: '/expenses',
        perm: 'purchase.payment.manage',
        icon: Banknote,
        simple: 'more',
        keywords: [
            'kharche',
            'expense list',
            'galti',
            'wapas',
            'badlein',
            'edit',
            'theek',
        ],
    },
    {
        key: 'paisa.diya.fehrist',
        label: 'Paisa Diya ki List',
        hint: 'Payments list',
        href: '/purchase/payments',
        perm: 'purchase.payment.manage',
        icon: FileUp,
        simple: 'hide',
    },
    {
        key: 'khareed.order',
        label: 'Khareed Order',
        hint: 'Purchase orders',
        href: '/purchase/orders',
        perm: 'purchase.order.manage',
        icon: ClipboardList,
        simple: 'hide',
    },
    {
        key: 'maal.rasid',
        label: 'Maal ki Rasid',
        hint: 'GRN / goods received',
        href: '/purchase/receipts',
        perm: 'purchase.grn.create',
        icon: PackageCheck,
        simple: 'hide',
    },
    {
        key: 'supplier.khata',
        label: 'Supplier Khata',
        hint: 'Supplier ledger',
        href: '/purchase/supplier-ledger',
        perm: 'purchase.order.manage',
        icon: NotebookTabs,
        simple: 'hide',
        keywords: ['dena'],
    },
    {
        key: 'khareed.register',
        label: 'Khareed Register',
        hint: 'Purchase register',
        href: '/purchase/purchase-register',
        perm: 'purchase.order.manage',
        icon: Table2,
        simple: 'hide',
    },
];

const MAAL: NavEntry[] = [
    {
        key: 'maal.fehrist',
        label: 'Maal',
        hint: 'Items, rates, reorder',
        href: '/inventory/items',
        perm: 'inventory.item.view',
        icon: Package,
        simple: 'more',
        keywords: ['item', 'product', 'cheez'],
    },
    {
        key: 'stock.durusti',
        label: 'Stock Durusti',
        hint: 'Stock adjustment',
        href: '/inventory/adjustments',
        perm: 'inventory.stock.view',
        icon: ClipboardPenLine,
        simple: 'more',
        keywords: ['adjustment', 'nuqsaan', 'ginti', 'shuruaati stock'],
    },
    {
        key: 'maal.transfer',
        label: 'Maal Transfer',
        hint: 'Godown transfer',
        href: '/inventory/transfers',
        perm: 'inventory.stock.view',
        icon: ArrowLeftRight,
        simple: 'hide',
    },
    {
        key: 'stock.ledger',
        label: 'Maal ki Aamad-o-Raft',
        hint: 'Stock ledger',
        href: '/inventory/stock-ledger',
        perm: 'inventory.stock.view',
        icon: ScrollText,
        simple: 'hide',
        keywords: ['stock khata'],
    },
    {
        key: 'stock.qeemat',
        label: 'Stock ki Qeemat',
        hint: 'Inventory valuation',
        href: '/reports/inventory-valuation',
        perm: 'inventory.valuation.view',
        icon: Scale,
        simple: 'hide',
    },
    {
        key: 'stock.purana',
        label: 'Purana Stock',
        hint: 'Stock aging',
        href: '/reports/stock-aging',
        perm: 'inventory.valuation.view',
        icon: Hourglass,
        simple: 'hide',
    },
    {
        key: 'godown',
        label: 'Godown',
        hint: 'Warehouses',
        href: '/inventory/warehouses',
        perm: 'inventory.item.view',
        icon: Warehouse,
        simple: 'hide',
    },
    {
        key: 'units',
        label: 'Units (Napna)',
        hint: 'UoM / ikai',
        href: '/inventory/uoms',
        perm: 'inventory.item.view',
        icon: Ruler,
        simple: 'hide',
    },
];

const MULAZIM: NavEntry[] = [
    {
        key: 'mulazim.fehrist',
        label: 'Mulazim',
        hint: 'Employees',
        href: '/hr/employees',
        perm: 'hr.employee.view',
        icon: Users,
        simple: 'more',
        keywords: ['staff', 'worker', 'karigar'],
    },
    {
        key: 'tankhwa.fehrist',
        label: 'Di gayi Tankhwa',
        hint: 'Salaries paid + undo',
        href: '/hr/tankhwa/list',
        perm: 'hr.payroll.pay',
        icon: WalletCards,
        simple: 'more',
        keywords: ['tankhwa list', 'salary paid', 'galti', 'wapas'],
    },
    {
        key: 'payroll',
        label: 'Mahana Tankhwa',
        hint: 'Payroll run',
        href: '/hr/payroll',
        perm: 'hr.payroll.run',
        icon: CalendarClock,
        simple: 'hide',
    },
];

const KARKHANA: NavEntry[] = [
    {
        key: 'bom',
        label: 'Maal ka Nuskha',
        hint: 'BOM / recipe',
        href: '/manufacturing/boms',
        perm: 'manufacturing.bom.manage',
        icon: ListTree,
        simple: 'hide',
    },
    {
        key: 'work.order',
        label: 'Banane ke Order',
        hint: 'Work orders',
        href: '/manufacturing/work-orders',
        perm: 'manufacturing.workorder.manage',
        icon: Factory,
        simple: 'hide',
        keywords: ['production'],
    },
];

const AGENT: NavEntry[] = [
    {
        key: 'trips',
        label: 'Chakkar',
        hint: 'Trips / landed cost',
        href: '/consignment/trips',
        perm: 'consignment.manage',
        icon: Route,
        simple: 'hide',
    },
    {
        key: 'dispatch',
        label: 'Maal Rawangi',
        hint: 'Dispatch',
        href: '/consignment/dispatches',
        perm: 'consignment.manage',
        icon: Truck,
        simple: 'hide',
    },
    {
        key: 'settlement',
        label: 'Agent ka Hisaab',
        hint: 'Settlement',
        href: '/consignment/settlements',
        perm: 'consignment.settle',
        icon: Handshake,
        simple: 'hide',
    },
    {
        key: 'agent.stock',
        label: 'Agent ke paas Maal',
        hint: 'Consignment stock',
        href: '/consignment/stock',
        perm: 'consignment.manage',
        icon: PackageOpen,
        simple: 'hide',
    },
];

const MUNSHI_REPORTS: NavEntry[] = [
    {
        key: 'pnl',
        label: 'Nafa-Nuksan',
        hint: 'Profit & Loss',
        href: '/accounting/income-statement',
        perm: 'accounting.report.view',
        icon: TrendingUp,
        simple: 'hide',
        keywords: ['income statement', 'munafa'],
    },
    {
        key: 'bs',
        label: 'Balance Sheet',
        href: '/accounting/balance-sheet',
        perm: 'accounting.report.view',
        icon: Layers,
        simple: 'hide',
    },
    {
        key: 'cf',
        label: 'Cash Flow',
        href: '/accounting/cash-flow',
        perm: 'accounting.report.view',
        icon: Activity,
        simple: 'hide',
    },
    {
        key: 'tb',
        label: 'Trial Balance',
        href: '/accounting/trial-balance',
        perm: 'accounting.report.view',
        icon: Calculator,
        simple: 'hide',
    },
    {
        key: 'gl',
        label: 'General Ledger',
        href: '/accounting/general-ledger',
        perm: 'accounting.report.view',
        icon: BookText,
        simple: 'hide',
    },
    {
        key: 'aging.lena',
        label: 'Lena — Umar ke hisaab se',
        hint: 'Receivables aging',
        href: '/reports/aged-receivables',
        perm: 'accounting.report.view',
        icon: MoveDownLeft,
        simple: 'hide',
    },
    {
        key: 'aging.dena',
        label: 'Dena — Umar ke hisaab se',
        hint: 'Payables aging',
        href: '/reports/aged-payables',
        perm: 'accounting.report.view',
        icon: MoveUpRight,
        simple: 'hide',
    },
    {
        key: 'sales.tax',
        label: 'Sales Tax Return',
        href: '/reports/sales-tax',
        perm: 'accounting.report.view',
        icon: Percent,
        simple: 'hide',
    },
];

const MUNSHI_KAAM: NavEntry[] = [
    {
        key: 'coa',
        label: 'Khaton ki Fehrist',
        hint: 'Chart of accounts',
        href: '/accounting/accounts',
        perm: 'accounting.account.view',
        icon: Landmark,
        simple: 'hide',
    },
    {
        key: 'voucher',
        label: 'Voucher',
        hint: 'Journal entries',
        href: '/accounting/journals',
        perm: 'accounting.journal.view',
        icon: NotebookPen,
        simple: 'hide',
    },
    {
        key: 'recurring',
        label: 'Baar-baar Voucher',
        hint: 'Recurring journals',
        href: '/accounting/recurring',
        perm: 'accounting.recurring.view',
        icon: Repeat,
        simple: 'hide',
    },
    {
        key: 'bank',
        label: 'Bank Milaan',
        hint: 'Bank reconciliation',
        href: '/banking/reconciliations',
        perm: 'banking.view',
        icon: ListChecks,
        simple: 'hide',
    },
    {
        key: 'periods',
        label: 'Band-bandi',
        hint: 'Period close',
        href: '/accounting/periods',
        perm: 'accounting.period.lock',
        icon: LockKeyhole,
        simple: 'hide',
    },
    {
        key: 'budget',
        label: 'Budget',
        href: '/budgeting/budgets',
        perm: 'budget.view',
        icon: Target,
        simple: 'hide',
    },
    {
        key: 'assets',
        label: 'Jaidaad',
        hint: 'Fixed assets',
        href: '/assets',
        perm: 'fixedasset.view',
        icon: Building,
        simple: 'hide',
    },
    {
        key: 'depreciation',
        label: 'Depreciation',
        hint: 'Jaidaad ki ghisaai',
        href: '/assets/depreciation',
        perm: 'fixedasset.depreciate',
        icon: TrendingDown,
        simple: 'hide',
    },
    {
        key: 'fx',
        label: 'FX Revaluation',
        hint: 'Foreign currency',
        href: '/accounting/fx-revaluation',
        perm: 'accounting.fx.view',
        icon: CircleDollarSign,
        simple: 'hide',
    },
];

const INTEZAM: NavEntry[] = [
    {
        key: 'users',
        label: 'Login wale (Users)',
        hint: 'Kaun login kar sakta hai',
        href: '/admin/users',
        perm: 'user.manage',
        icon: UserCog,
        simple: 'hide',
    },
    {
        key: 'roles',
        label: 'Roles & Permissions',
        hint: 'Kaun kya kar sakta hai',
        href: '/admin/roles',
        perm: 'role.manage',
        icon: ShieldCheck,
        simple: 'hide',
    },
    {
        key: 'company',
        label: 'Kaarobar',
        hint: 'Company',
        href: '/admin/companies',
        perm: 'company.manage',
        icon: BriefcaseBusiness,
        simple: 'hide',
    },
    {
        key: 'audit',
        label: 'Audit Log',
        hint: 'Kis ne kya kiya',
        href: '/admin/audit',
        perm: 'audit.view',
        icon: History,
        simple: 'hide',
    },
];

/** Shown in both modes, always open. */
const FIXED_GROUPS: NavGroupDef[] = [
    { key: 'top', label: '', collapsible: false, items: [GHAR] },
    { key: 'kaam', label: 'Kaam Karein', collapsible: false, items: KAAM },
    {
        key: 'dekhein',
        label: 'Hisaab Dekhein',
        collapsible: false,
        items: DEKHEIN,
    },
];

/** Poora (Full) mode only; collapsible, closed until opened. */
const MODULE_GROUPS: NavGroupDef[] = [
    {
        key: 'bikri',
        label: 'Bikri',
        hint: 'Sales',
        collapsible: true,
        items: BIKRI,
    },
    {
        key: 'khareed',
        label: 'Khareed',
        hint: 'Purchase',
        collapsible: true,
        items: KHAREED,
    },
    {
        key: 'maal',
        label: 'Maal aur Stock',
        hint: 'Inventory',
        collapsible: true,
        items: MAAL,
    },
    {
        key: 'mulazim',
        label: 'Mulazim',
        hint: 'Staff',
        collapsible: true,
        items: MULAZIM,
    },
    {
        key: 'karkhana',
        label: 'Karkhana',
        hint: 'Production',
        collapsible: true,
        items: KARKHANA,
    },
    {
        key: 'agent',
        label: 'Agent ka Maal',
        hint: 'Consignment',
        collapsible: true,
        items: AGENT,
    },
    {
        key: 'munshi.reports',
        label: 'Munshi ki Reportein',
        hint: 'Accounts reports',
        collapsible: true,
        items: MUNSHI_REPORTS,
    },
    {
        key: 'munshi.kaam',
        label: 'Munshi ka Kaam',
        hint: 'Accountant',
        collapsible: true,
        items: MUNSHI_KAAM,
    },
    {
        key: 'intezam',
        label: 'Intezam',
        hint: 'Admin',
        collapsible: true,
        items: INTEZAM,
    },
];

/** Aasaan mode's collapsible "Aur" group, in this order. */
const AUR_KEYS = [
    'kharcha.fehrist',
    'bikri.fehrist',
    'bikri.wapsi',
    'khareed.wapsi',
    'stock.durusti',
    'maal.fehrist',
    'gahak',
    'supplier',
    'mulazim.fehrist',
];

/** Every menu item, in menu order. */
export const NAV_ITEMS: readonly NavEntry[] = [
    ...FIXED_GROUPS.flatMap((g) => g.items),
    ...MODULE_GROUPS.flatMap((g) => g.items),
];

const BY_KEY = new Map(NAV_ITEMS.map((item) => [item.key, item]));

/** Look an item up by key (e.g. 'udhaar'). */
export function navItem(key: string): NavEntry | undefined {
    return BY_KEY.get(key);
}

/* ------------------------------------------------------------------ */
/* Account menu (tap your name at the bottom of the menu; both modes) */
/* ------------------------------------------------------------------ */

/** Personal settings screens. Not menu rows; shown in the account menu. */
const ACCOUNT_ITEMS: readonly NavEntry[] = [
    {
        key: 'profile',
        label: 'Meri Maloomat',
        hint: 'Profile: naam, email',
        href: '/settings/profile',
        icon: UserRound,
        simple: 'show',
        keywords: ['profile', 'naam', 'email', 'settings'],
    },
    {
        key: 'password',
        label: 'Password',
        hint: 'Password badlein',
        href: '/settings/security',
        icon: KeyRound,
        simple: 'show',
        keywords: ['security', 'hifazat', 'settings'],
    },
    {
        key: 'appearance',
        label: 'Rang (Din / Raat)',
        hint: 'Light / dark',
        href: '/settings/appearance',
        icon: SunMoon,
        simple: 'show',
        keywords: ['theme', 'dark', 'light', 'appearance', 'settings'],
    },
];

/** Admin screens that are also in the account menu, in both modes. */
const ACCOUNT_ADMIN_KEYS = ['users', 'company'];

/**
 * The account menu's screens for this user: personal settings, plus the
 * admin screens (Login wale, Kaarobar) the user is allowed to open. Same
 * labels and icons as the menu rows.
 */
export function accountNav(can: (ability: string) => boolean): {
    personal: NavEntry[];
    admin: NavEntry[];
} {
    return {
        personal: [...ACCOUNT_ITEMS],
        admin: ACCOUNT_ADMIN_KEYS.map((key) => BY_KEY.get(key)).filter(
            (item): item is NavEntry =>
                !!item && (!item.perm || can(item.perm)),
        ),
    };
}

export type NavMode = 'simple' | 'full';

/**
 * The groups a user should see: permission-filtered, and in Aasaan mode only
 * the everyday groups plus the collapsible "Aur" group. Empty groups vanish.
 */
export function buildNav(
    mode: NavMode,
    can: (ability: string) => boolean,
): NavGroupDef[] {
    const allowed = (item: NavEntry) => !item.perm || can(item.perm);

    if (mode === 'simple') {
        const aur: NavGroupDef = {
            key: 'aur',
            label: 'Aur',
            hint: 'Bill, Wapsi, Gahak, Maal',
            collapsible: true,
            items: AUR_KEYS.map((key) => BY_KEY.get(key)).filter(
                (item): item is NavEntry => !!item && allowed(item),
            ),
        };

        return [
            ...FIXED_GROUPS.map((g) => ({
                ...g,
                items: g.items.filter(
                    (item) => item.simple === 'show' && allowed(item),
                ),
            })),
            aur,
        ].filter((g) => g.items.length > 0);
    }

    return [...FIXED_GROUPS, ...MODULE_GROUPS]
        .map((g) => ({ ...g, items: g.items.filter(allowed) }))
        .filter((g) => g.items.length > 0);
}

/** "/sales/receipts/5?x=1" → "/sales/receipts/5" (no query, no end slash). */
export function normalizePath(url: string): string {
    let path: string;
    try {
        path = new URL(url, 'http://localhost').pathname;
    } catch {
        path = url.split(/[?#]/)[0] || '/';
    }

    return path.length > 1 ? path.replace(/\/+$/, '') || '/' : path;
}

/**
 * Length of `prefix` when it covers `path`, else -1. "/a" covers "/a" and
 * "/a/…" (never "/ab"); "/a/" covers only the pages below "/a".
 */
function matchLength(path: string, prefix: string): number {
    if (prefix.length > 1 && prefix.endsWith('/')) {
        return path.startsWith(prefix) && path.length > prefix.length
            ? prefix.length
            : -1;
    }

    return path === prefix || path.startsWith(prefix + '/')
        ? prefix.length
        : -1;
}

/**
 * Which visible item is "you are here" for `path`: an exact href wins, else
 * the longest matching prefix (an item's own href beats another item's
 * activeMatch of the same length), else the longest fallbackMatch.
 */
export function findActiveKey(
    path: string,
    items: readonly NavEntry[],
): string | null {
    let bestKey: string | null = null;
    let bestScore = -1;

    for (const item of items) {
        if (path === item.href) {
            return item.key;
        }
        const own = matchLength(path, item.href);
        let score = own >= 0 ? own * 2 + 1 : -1;
        for (const prefix of item.activeMatch ?? []) {
            const len = matchLength(path, prefix);
            if (len >= 0) {
                score = Math.max(score, len * 2);
            }
        }
        if (score > bestScore) {
            bestScore = score;
            bestKey = item.key;
        }
    }

    if (bestKey) {
        return bestKey;
    }

    for (const item of items) {
        for (const prefix of item.fallbackMatch ?? []) {
            const len = matchLength(path, prefix);
            if (len > bestScore) {
                bestScore = len;
                bestKey = item.key;
            }
        }
    }

    return bestKey;
}

function normalizeText(text: string): string {
    return text
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

/**
 * Screens whose name, hint or keywords contain every typed word
 * (case-insensitive). Best matches first: name equals, name starts with,
 * name contains, then hint/keyword matches.
 */
export function searchScreens(
    term: string,
    items: readonly NavEntry[],
    limit = 6,
): NavEntry[] {
    const query = normalizeText(term);
    const words = query.split(' ').filter(Boolean);
    if (words.length === 0) {
        return [];
    }

    const scored: { item: NavEntry; score: number }[] = [];
    for (const item of items) {
        const label = normalizeText(item.label);
        const haystack = normalizeText(
            [item.label, item.hint ?? '', ...(item.keywords ?? [])].join(' '),
        );
        if (!words.every((w) => haystack.includes(w))) {
            continue;
        }
        const score =
            label === query
                ? 0
                : label.startsWith(query)
                  ? 1
                  : label.includes(query)
                    ? 2
                    : words.every((w) => label.includes(w))
                      ? 3
                      : 4;
        scored.push({ item, score });
    }

    return scored
        .sort((a, b) => a.score - b.score)
        .slice(0, limit)
        .map((s) => s.item);
}
