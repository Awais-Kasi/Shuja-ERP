import { Head, Link, router } from '@inertiajs/react';
import { Plus, Receipt, Search } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import { Pagination, type Paginated } from '@/components/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/hooks/use-permissions';
import { money, moneyOrDash } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Row = {
    id: number;
    number: string | null;
    date: string;
    customer: string;
    status: string;
    total: number;
    /** Still owed on a posted bill (0 when fully paid / not posted). */
    balance?: number;
};
type Filters = { q?: string; from?: string | null; to?: string | null };

export default function InvoicesIndex({
    invoices,
    filters = {},
}: {
    invoices: Paginated<Row>;
    filters?: Filters;
}) {
    const { can } = usePermissions();
    const [q, setQ] = useState(filters.q ?? '');
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const filtered = Boolean(filters.q || filters.from || filters.to);

    const load = (params: Record<string, string>) =>
        router.get('/sales/invoices', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    const apply = (e: React.FormEvent) => {
        e.preventDefault();
        const params: Record<string, string> = {};
        if (q.trim()) params.q = q.trim();
        if (from) params.from = from;
        if (to) params.to = to;
        load(params);
    };
    const clear = () => {
        setQ('');
        setFrom('');
        setTo('');
        load({});
    };

    const empty = invoices.data.length === 0;

    return (
        <>
            <Head title="Bikri ke Bill" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Bikri ke Bill
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {invoices.total} bill
                            {filtered ? ' (talaash ke mutabiq)' : ''}
                        </p>
                    </div>
                    {can('sales.invoice.post') && (
                        <Button asChild className="h-11 md:h-9">
                            <Link href="/sales/invoices/create">
                                <Plus className="size-4" /> Naya Bill
                            </Link>
                        </Button>
                    )}
                </div>

                {/* Dhoondo + Se / Tak — kept in the URL so the pager keeps them */}
                <form
                    onSubmit={apply}
                    className="bg-card grid grid-cols-2 gap-3 rounded-xl border p-3 shadow-sm md:grid-cols-[minmax(0,1fr)_10rem_10rem_auto] md:items-end"
                >
                    <div className="col-span-2 space-y-1 md:col-span-1">
                        <Label htmlFor="inv-q">Dhoondo</Label>
                        <div className="relative">
                            <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                            <Input
                                id="inv-q"
                                type="search"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder="Bill No. ya gahak ka naam"
                                className="h-11 pl-9 md:h-9"
                            />
                        </div>
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="inv-from">Se</Label>
                        <Input
                            id="inv-from"
                            type="date"
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                            className="h-11 md:h-9"
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="inv-to">Tak</Label>
                        <Input
                            id="inv-to"
                            type="date"
                            value={to}
                            onChange={(e) => setTo(e.target.value)}
                            className="h-11 md:h-9"
                        />
                    </div>
                    <div className="col-span-2 flex gap-2 md:col-span-1">
                        <Button type="submit" className="h-11 flex-1 md:h-9">
                            Dikhayein
                        </Button>
                        {filtered && (
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11 md:h-9"
                                onClick={clear}
                            >
                                Saaf karein
                            </Button>
                        )}
                    </div>
                </form>

                {empty &&
                    (filtered ? (
                        <div className="rounded-xl border">
                            <EmptyState
                                icon={Search}
                                title="Is talaash mein koi bill nahi mila."
                                hint="Naam ya tareekh badal kar dekhein, ya 'Saaf karein' dabayein."
                            />
                        </div>
                    ) : (
                        <div className="rounded-xl border">
                            <EmptyState
                                icon={Receipt}
                                title="Abhi tak koi bikri nahi"
                                hint="Nayi bikri 'Nai Bikri' se shuru karein — maal chunein aur pakki karein."
                                actionLabel="Nai Bikri"
                                actionHref="/sales/quick"
                            />
                        </div>
                    ))}

                {!empty && (
                    <>
                        {/* Phone: one card per bill */}
                        <div className="space-y-2 md:hidden">
                            {invoices.data.map((b) => (
                                <Link
                                    key={b.id}
                                    href={`/sales/invoices/${b.id}`}
                                    className="bg-card active:bg-muted/40 block rounded-xl border p-3 shadow-sm"
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <div className="truncate font-medium">
                                                {b.customer}
                                            </div>
                                            <div className="text-muted-foreground mt-0.5 text-xs">
                                                <span className="font-mono">
                                                    {b.number ?? '—'}
                                                </span>{' '}
                                                · {b.date}
                                            </div>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <div className="font-mono font-semibold tabular-nums">
                                                {money(b.total)}
                                            </div>
                                            {(b.balance ?? 0) > 0.005 && (
                                                <div className="text-xs text-rose-600 dark:text-rose-400">
                                                    Baqi {money(b.balance)}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                    <Badge variant="secondary" className="mt-2">
                                        {statusLabel(b.status)}
                                    </Badge>
                                </Link>
                            ))}
                        </div>

                        {/* Computer: the table */}
                        <div className="hidden overflow-x-auto rounded-xl border md:block">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                        <th className="w-32">Bill No.</th>
                                        <th className="w-28">Tareekh</th>
                                        <th>Gahak</th>
                                        <th className="w-36 text-right">Kul</th>
                                        <th className="w-32 text-right">
                                            Baqi
                                        </th>
                                        <th className="w-24">Halat</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {invoices.data.map((b) => (
                                        <tr
                                            key={b.id}
                                            onClick={() =>
                                                router.visit(
                                                    `/sales/invoices/${b.id}`,
                                                )
                                            }
                                            className="hover:bg-muted/40 cursor-pointer"
                                        >
                                            <td className="px-4 py-2.5 font-mono text-xs">
                                                <Link
                                                    href={`/sales/invoices/${b.id}`}
                                                    className="hover:underline"
                                                    onClick={(e) =>
                                                        e.stopPropagation()
                                                    }
                                                >
                                                    {b.number ?? '—'}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2.5 tabular-nums">
                                                {b.date}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                {b.customer}
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                                {money(b.total)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-mono text-rose-600 tabular-nums dark:text-rose-400">
                                                {moneyOrDash(b.balance)}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <Badge variant="secondary">
                                                    {statusLabel(b.status)}
                                                </Badge>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}

                <Pagination page={invoices} />
            </div>
        </>
    );
}
