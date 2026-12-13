import { Head } from '@inertiajs/react';
import { HandCoins } from 'lucide-react';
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
    employee: string | null;
    month: string | null;
};

/** "Di gayi Tankhwa" — every Tankhwa Dein payment, with "Galti? Wapas karein". */
export default function TankhwaIndex({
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
            title: r.employee ?? 'Mulazim',
            subtitle: r.month ? `${r.month} ki tankhwa` : null,
        })),
    };

    return (
        <>
            <Head title="Di gayi Tankhwa" />
            <MoneyEntryList
                heading="Di gayi Tankhwa"
                kicker="Mulazim"
                help="Is mahine kis ko kitni tankhwa di — sab yahan hai. Galti se di gayi tankhwa ki line par 'Wapas' dabayein — paisa wapas Cash/Bank mein aa jayega."
                icon={HandCoins}
                colors={['#4338ca', '#312e81']}
                path="/hr/tankhwa/list"
                rows={list}
                total={total}
                filters={filters}
                titleHeader="Mulazim"
                newHref="/hr/tankhwa"
                newLabel="Tankhwa Dein"
                emptyTitle="Is muddat mein koi tankhwa nahi di gayi"
                emptyHint="Tankhwa dene ke liye 'Tankhwa Dein' dabayein."
                canUndo={can('hr.payroll.pay')}
                undoUrl={(r) => `/hr/tankhwa/${r.id}/reverse`}
                undoTitle={(r) =>
                    `${r.title} ki tankhwa ${r.number} wapas karein?`
                }
                undoBody={(r) =>
                    `Rs ${money(r.amount)} wapas ${r.paid_from ?? 'khate'} mein aa jayenge, aur ${r.subtitle ?? 'is mahine'} phir se khali dikhegi. Record mitega nahi — "Wapas" likha rahega.`
                }
            />
        </>
    );
}
