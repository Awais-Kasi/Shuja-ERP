/**
 * One place for the plain Roman-Urdu words the whole app shows a non-technical
 * user, so a concept reads the same on every screen. Import from here instead of
 * hard-coding English/accounting terms in each page.
 */

/** Document / record status → a plain Urdu badge word. */
const STATUS_LABELS: Record<string, string> = {
    draft: 'Adhoora',
    posted: 'Pakka',
    reversed: 'Wapas',
    cancelled: 'Cancel',
    canceled: 'Cancel',
    void: 'Cancel',
    paid: 'Ada ho gaya',
    partially_paid: 'Thora baqi',
    unpaid: 'Baqi',
    active: 'Chaalu',
    inactive: 'Band',
    pending: 'Baqi',
    open: 'Khula',
    closed: 'Band',
    locked: 'Lock',
    settled: 'Hisaab mukammal',
    partially_settled: 'Thora baqi',
    in_transit: 'Raaste mein',
    received: 'Pohanch gaya',
    confirmed: 'Pakka',
    delivered: 'Pohancha diya',
    completed: 'Mukammal',
    complete: 'Mukammal',
    in_progress: 'Chal raha',
    approved: 'Manzoor',
    verified: 'Tasdeeq shuda',
};

/** Plain Urdu label for a status; falls back to the de-underscored word. */
export function statusLabel(status: string | null | undefined): string {
    if (!status) return '—';
    const key = String(status).toLowerCase();
    return STATUS_LABELS[key] ?? String(status).replace(/_/g, ' ');
}

/** Item type → a factory-friendly Urdu label (values stay the same in the DB). */
const ITEM_TYPE_LABELS: Record<string, string> = {
    raw_material: 'Kaccha maal (dana)',
    finished_good: 'Tayyar maal',
    stock: 'Becne ka maal',
    consumable: 'Istemal ka saman',
    service: 'Service (kaam)',
};

export function itemTypeLabel(type: string | null | undefined): string {
    if (!type) return '—';
    const key = String(type).toLowerCase();
    return ITEM_TYPE_LABELS[key] ?? String(type).replace(/_/g, ' ');
}

/** Daily-attendance status → a plain Urdu word. */
const ATTENDANCE_LABELS: Record<string, string> = {
    present: 'Hazir',
    absent: 'Ghair-hazir',
    leave: 'Chutti',
    half_day: 'Aadha din',
    holiday: 'Chutti ka din',
};

export function attendanceLabel(status: string | null | undefined): string {
    if (!status) return '—';
    const key = String(status).toLowerCase();
    return ATTENDANCE_LABELS[key] ?? String(status).replace(/_/g, ' ');
}

/**
 * Voucher (journal) type → what actually happened, in plain Urdu. Used on
 * Aaj ka Hisaab, the dashboard and the Khata so the owner reads "Bikri" or
 * "Paisa aaya" instead of raw codes like "sales_invoice".
 */
const JOURNAL_TYPE_LABELS: Record<string, string> = {
    manual: 'Voucher',
    opening: 'Shuruaati baqaya',
    sales: 'Bikri',
    sales_invoice: 'Bikri',
    purchase: 'Khareed',
    purchase_bill: 'Khareed',
    goods_receipt: 'Maal aaya',
    receipt: 'Paisa aaya',
    payment: 'Paisa diya',
    expense: 'Kharcha',
    tankhwa: 'Tankhwa',
    wage_entry: 'Dihari ka kaam',
    wage_payment: 'Dihari di',
    payroll_accrual: 'Mahana tankhwa',
    payroll_payment: 'Tankhwa di',
    sales_return: 'Gahak se wapsi',
    purchase_return: 'Supplier ko wapsi',
    stock_adjustment: 'Stock durusti',
    stock_transfer: 'Maal transfer',
    transfer: 'Cash ↔ Bank',
    stock_reclass: 'Godown ka stock khata badla',
    production_issue: 'Banane mein laga',
    production_complete: 'Maal tayyar hua',
    consignment_trip: 'Agent chakkar',
    consignment_trip_sale: 'Agent ki bikri',
    consignment_dispatch: 'Maal rawangi',
    consignment_receipt: 'Agent se paisa',
    consignment_expense: 'Agent ka kharcha',
    consignment_settlement: 'Agent ka hisaab',
    depreciation: 'Ghisaai (depreciation)',
    asset_acquisition: 'Jaidaad li',
    asset_disposal: 'Jaidaad bechi',
    fx_revaluation: 'Currency ka farq',
    bank_adjustment: 'Bank durusti',
    closing: 'Saal band',
    recurring: 'Baar-baar voucher',
    reversal: 'Galti theek (ulta)',
};

export function journalTypeLabel(type: string | null | undefined): string {
    if (!type) return '—';
    const key = String(type).toLowerCase().replace(/ /g, '_');
    if (JOURNAL_TYPE_LABELS[key]) return JOURNAL_TYPE_LABELS[key];
    // e.g. sales_return_reversal, sales_invoice_cancel → a plain "cancel" word.
    if (key.endsWith('_reversal') || key.endsWith('_cancel')) return 'Cancel';
    return key.replace(/_/g, ' ');
}

/** Stock-adjustment reason → plain Urdu (values stay the same in the DB). */
const ADJUSTMENT_REASON_LABELS: Record<string, string> = {
    adjustment: 'Durusti',
    opening: 'Shuruaati stock',
    damage: 'Nuqsaan / Tuta',
    count: 'Ginti',
};

export function adjustmentReasonLabel(
    reason: string | null | undefined,
): string {
    if (!reason) return '—';
    const key = String(reason).toLowerCase();
    return ADJUSTMENT_REASON_LABELS[key] ?? String(reason).replace(/_/g, ' ');
}

/** Employee employment type (salaried | wage) → plain Urdu. */
export function employmentTypeLabel(type: string | null | undefined): string {
    if (!type) return '—';
    const key = String(type).toLowerCase();
    if (key === 'salaried') return 'Mahana';
    if (key === 'wage') return 'Dihari';
    return key.replace(/_/g, ' ');
}

/** How money was paid (cash | bank | cheque) → plain word. */
export function paymentMethodLabel(method: string | null | undefined): string {
    if (!method) return '—';
    const key = String(method).toLowerCase();
    if (key === 'cash') return 'Cash';
    if (key === 'bank') return 'Bank';
    if (key === 'cheque' || key === 'check') return 'Cheque';
    return key.replace(/_/g, ' ');
}

/** Day names the owner uses (index = JS Date#getDay(), Sunday = 0). */
const URDU_WEEKDAYS = [
    'Itwar',
    'Peer',
    'Mangal',
    'Budh',
    'Jumeraat',
    'Juma',
    'Hafta',
];

export function urduWeekday(date: Date): string {
    return URDU_WEEKDAYS[date.getDay()] ?? '';
}
