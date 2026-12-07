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
