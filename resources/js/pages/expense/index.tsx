import { Head } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import {
    MoneyEntryList,
    type MoneyEntryRow,
} from '@/components/money-entry-list';
import type { Paginated } from '@/components/pagination';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';

type Row = {
    id: number;
    number: string;
    date: string;
    amount: number;
    paid_from: string | null;
    reversed_by: string | null;
    category: string | null;
    detail: string | null;
    replaced_by: string | null;
    replaces: string | null;
};

/** "Saare Kharchay" — every Nai Kharcha, with "Badlein" and "Galti? Wapas karein". */
export default function ExpenseIndex({
    rows,
    total,
    filters,
}: {
    rows: Paginated<Row>;
    total: number;
    filters: { from: string; to: string };
}) {
    const { can } = usePermissions();

    const list: Paginated<MoneyEntryRow> = {
        ...rows,
        data: rows.data.map((r) => ({
            ...r,
            title: r.category ?? 'Kharcha',
            subtitle: r.detail,
        })),
    };

    return (
        <>
            <Head title="Saare Kharchay" />
            <MoneyEntryList
                heading="Saare Kharchay"
                kicker="Kharcha"
                help="Is mahine ke saare kharchay yahan hain. Raqam, qism, tareekh ya note ghalat ho to us ki line par 'Badlein' dabayein. Kharcha hua hi nahi tha to 'Wapas' dabayein — paisa wapas Cash/Bank mein aa jayega."
                icon={Wallet}
                colors={['#b45309', '#7c2d12']}
                path="/expenses"
                rows={list}
                total={total}
                filters={filters}
                titleHeader="Kis cheez ka"
                newHref="/expense"
                newLabel="Nai Kharcha"
                emptyTitle="Is muddat mein koi kharcha nahi"
                emptyHint="Kiraya, bijli, petrol — jo bhi kharcha ho, 'Nai Kharcha' se likhein."
                canUndo={can('purchase.payment.manage')}
                undoUrl={(r) => `/expenses/${r.id}/reverse`}
                editUrl={(r) => `/expenses/${r.id}/edit`}
                undoTitle={(r) => `Kharcha ${r.number} wapas karein?`}
                undoBody={(r) =>
                    `Rs ${money(r.amount)} (${r.title}) wapas ${r.paid_from ?? 'khate'} mein aa jayenge. Record mitega nahi — "Wapas" likha rahega.`
                }
            />
        </>
    );
}
