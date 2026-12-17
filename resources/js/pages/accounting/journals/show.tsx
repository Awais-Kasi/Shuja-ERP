import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ExternalLink, Pencil, Undo2 } from 'lucide-react';
import { type ReactNode } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/use-permissions';
import { moneyOrDash } from '@/lib/format';
import { journalTypeLabel, statusLabel } from '@/lib/labels';

type Party = { kind: string; name: string; url: string | null };

type Line = {
    id: number;
    account: string;
    cost_center: string | null;
    description: string | null;
    // Who a Khata (Lena / Dena / Tankhwa) line belongs to.
    party: Party | null;
    debit: number;
    credit: number;
};

type Journal = {
    id: number;
    number: string | null;
    entry_date: string;
    type: string;
    reference: string | null;
    memo: string | null;
    status: string;
    posted_at: string | null;
    created_by: string | null;
    reverses: string | null;
    lines: Line[];
};

function Meta({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs tracking-wide uppercase">
                {label}
            </dt>
            <dd className="mt-0.5 text-sm">{value ?? '—'}</dd>
        </div>
    );
}

export default function ShowJournal({
    journal,
    can_reverse,
    source_url,
    edit_url,
    reversed_by,
}: {
    journal: Journal;
    /** Only vouchers with no bill/raseed of their own can be undone here. */
    can_reverse: boolean;
    /** The bill / raseed / return this voucher came from, if any. */
    source_url: string | null;
    /** A Nai Kharcha opens "Kharcha Badlein" from here. */
    edit_url: string | null;
    reversed_by: { id: number; number: string | null } | null;
}) {
    const { can } = usePermissions();
    const confirm = useConfirm();
    const totalDebit = journal.lines.reduce((s, l) => s + l.debit, 0);
    const totalCredit = journal.lines.reduce((s, l) => s + l.credit, 0);

    const reverse = async () => {
        if (
            await confirm({
                title: `Voucher ${journal.number} wapas karein?`,
                body: 'Is ka ulta (mirror) hisaab lag jayega; purana record mehfooz rahega.',
                confirmLabel: 'Haan, wapas karein',
                destructive: true,
            })
        ) {
            router.post(`/accounting/journals/${journal.id}/reverse`);
        }
    };

    return (
        <>
            <Head title={`Voucher ${journal.number ?? ''}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Button asChild variant="ghost" size="icon">
                            <Link
                                href="/accounting/journals"
                                aria-label="Wapas"
                            >
                                <ArrowLeft className="size-4" />
                            </Link>
                        </Button>
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                                {journal.number}
                                <Badge variant="secondary">
                                    {statusLabel(journal.status)}
                                </Badge>
                                {reversed_by && (
                                    <Badge
                                        variant="outline"
                                        className="border-amber-300 text-amber-700 dark:text-amber-300"
                                    >
                                        Wapas ho chuka
                                    </Badge>
                                )}
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                {journalTypeLabel(journal.type)} — voucher
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {source_url && (
                            <Button asChild variant="outline">
                                <Link href={source_url}>
                                    <ExternalLink className="size-4" /> Asal
                                    bill / raseed kholein
                                </Link>
                            </Button>
                        )}
                        {edit_url && (
                            <Button asChild variant="outline">
                                <Link href={edit_url}>
                                    <Pencil className="size-4" /> Kharcha
                                    Badlein
                                </Link>
                            </Button>
                        )}
                        {can_reverse && can('accounting.journal.post') && (
                            <Button variant="outline" onClick={reverse}>
                                <Undo2 className="size-4" /> Galti? Wapas karein
                            </Button>
                        )}
                    </div>
                </div>

                {source_url && !reversed_by && (
                    <p className="rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-100">
                        Yeh voucher ek bill / raseed se khud bana hai. Galti
                        theek karni ho to upar &quot;Asal bill / raseed
                        kholein&quot; dabayein aur wahan se theek karein.
                    </p>
                )}
                {reversed_by && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
                        Yeh voucher wapas ho chuka hai — ulta voucher:{' '}
                        <Link
                            href={`/accounting/journals/${reversed_by.id}`}
                            className="font-medium underline underline-offset-2"
                        >
                            {reversed_by.number}
                        </Link>
                    </p>
                )}

                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 sm:grid-cols-4">
                    <Meta label="Tareekh" value={journal.entry_date} />
                    <Meta label="Hawala" value={journal.reference} />
                    <Meta label="Pakka hua" value={journal.posted_at} />
                    <Meta label="Banaya" value={journal.created_by} />
                    {journal.memo && (
                        <div className="col-span-2 sm:col-span-4">
                            <Meta label="Tafseel" value={journal.memo} />
                        </div>
                    )}
                    {journal.reverses && (
                        <Meta label="Kis ka ulta" value={journal.reverses} />
                    )}
                </dl>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Khaata</th>
                                <th>Tafseel</th>
                                <th className="w-40">Cost center</th>
                                <th className="w-36 text-right">Debit</th>
                                <th className="w-36 text-right">Credit</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {journal.lines.map((l) => (
                                <tr key={l.id}>
                                    <td className="px-4 py-2.5">
                                        <div>{l.account}</div>
                                        {l.party && (
                                            <div className="text-muted-foreground mt-0.5 text-xs">
                                                {l.party.kind}:{' '}
                                                {l.party.url ? (
                                                    <Link
                                                        href={l.party.url}
                                                        className="text-primary font-medium hover:underline"
                                                    >
                                                        {l.party.name}
                                                    </Link>
                                                ) : (
                                                    <span className="text-foreground font-medium">
                                                        {l.party.name}
                                                    </span>
                                                )}
                                            </div>
                                        )}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {l.description ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {l.cost_center ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {moneyOrDash(l.debit)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {moneyOrDash(l.credit)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-2.5">
                                <td colSpan={3} className="text-right">
                                    Kul
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {moneyOrDash(totalDebit)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {moneyOrDash(totalCredit)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </>
    );
}
