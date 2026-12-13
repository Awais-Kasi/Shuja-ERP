import { Head } from '@inertiajs/react';
import { ArrowRightLeft } from 'lucide-react';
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
    account_name: string | null;
    to_kind: string | null;
    paid_from: string | null;
    from_account: string | null;
    memo: string | null;
    reversed_by: string | null;
};

/** "Pichhli Entries" of Paisa ek khate se doosre mein, with "Wapas". */
export default function TransferIndex({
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
            title:
                r.to_kind === 'cash'
                    ? 'Cash (Naqdi)'
                    : (r.account_name ?? 'Khata'),
            // The memo is "what happened — note"; show only the note typed.
            subtitle:
                (r.memo ?? '').split(' — ').slice(1).join(' — ').trim() || null,
        })),
    };

    return (
        <>
            <Head title="Paisa ek khate se doosre mein — entries" />
            <MoneyEntryList
                heading="Paisa ek khate se doosre mein"
                kicker="Cash ↔ Bank"
                help="Cash bank mein jama, bank se nikala, ya ek bank se doosre mein — sab yahan hain. Galti se likha gaya ho to 'Wapas' dabayein: paisa pehle wale khate mein laut aayega."
                icon={ArrowRightLeft}
                colors={['#0369a1', '#0c4a6e']}
                path="/transfers"
                rows={list}
                total={total}
                filters={filters}
                titleHeader="Kahan mein gaya"
                newHref="/transfer"
                newLabel="Nayi Entry"
                emptyTitle="Is muddat mein koi entry nahi"
                emptyHint="Cash bank mein jama karwaya ya bank se nikala? 'Nayi Entry' se likhein."
                canUndo={can('purchase.payment.manage')}
                undoUrl={(r) => `/transfers/${r.id}/reverse`}
                undoTitle={(r) => `${r.number} wapas karein?`}
                undoBody={(r) =>
                    `Rs ${money(r.amount)} wapas ${r.paid_from ?? 'pehle wale khate'} mein aa jayenge. Record mitega nahi — "Wapas" likha rahega.`
                }
            />
        </>
    );
}
