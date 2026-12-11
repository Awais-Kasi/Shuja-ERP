import { Head, Link, router } from '@inertiajs/react';
import { Plus, Undo2 } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { Pagination, type Paginated } from '@/components/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { statusLabel } from '@/lib/labels';

type Row = {
    id: number;
    number: string | null;
    date: string;
    supplier: string;
    total: number;
    status: string;
};

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

/** Green for a live return, red once it has been taken back ("Wapas"). */
const badgeClass = (status: string) =>
    status === 'reversed'
        ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400'
        : 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400';

export default function PurchaseReturnsIndex({
    returns,
}: {
    returns: Paginated<Row>;
}) {
    const { can } = usePermissions();
    const canCreate = can('purchase.return.create');
    const empty = returns.data.length === 0;

    return (
        <>
            <Head title="Supplier ko Wapsi" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6">
                <div
                    className="relative overflow-hidden rounded-2xl p-5 text-white shadow-lg md:p-6"
                    style={gradient('#b45309', '#92400e')}
                >
                    <Undo2 className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div className="text-xs font-medium tracking-widest text-amber-100 uppercase">
                                Khareed
                            </div>
                            <h1 className="mt-1 text-3xl font-bold tracking-tight">
                                Supplier ko Wapsi
                            </h1>
                            <p className="mt-1 text-sm text-amber-50/80">
                                Maal supplier ko wapas kiya? Yahan likhein —
                                maal godown se nikal jayega aur supplier ko
                                dena (udhaar) kam ho jayega.
                            </p>
                            <p className="mt-1 text-sm text-amber-50/80">
                                {returns.total} wapsi
                            </p>
                        </div>
                        {canCreate && (
                            <Button
                                asChild
                                className="h-11 bg-white text-amber-700 hover:bg-white/90 md:h-9"
                            >
                                <Link href="/purchase/returns/create">
                                    <Plus className="size-4" /> Nayi Wapsi
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                {empty && (
                    <div className="rounded-xl border">
                        <EmptyState
                            icon={Undo2}
                            title="Abhi tak koi wapsi nahi."
                            hint="Jab maal supplier ko wapas karein, 'Nayi Wapsi' dabayein aur us ka bill chunein."
                            actionLabel={canCreate ? 'Nayi Wapsi' : undefined}
                            actionHref={
                                canCreate
                                    ? '/purchase/returns/create'
                                    : undefined
                            }
                        />
                    </div>
                )}

                {!empty && (
                    <>
                        {/* Phone: one card per wapsi */}
                        <div className="space-y-2 md:hidden">
                            {returns.data.map((r) => (
                                <Link
                                    key={r.id}
                                    href={`/purchase/returns/${r.id}`}
                                    className="bg-card active:bg-muted/40 block rounded-xl border p-3 shadow-sm"
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <div className="truncate font-medium">
                                                {r.supplier}
                                            </div>
                                            <div className="text-muted-foreground mt-0.5 text-xs">
                                                <span className="font-mono">
                                                    {r.number ?? '—'}
                                                </span>{' '}
                                                · {r.date}
                                            </div>
                                        </div>
                                        <div className="shrink-0 font-mono font-semibold tabular-nums">
                                            {money(r.total)}
                                        </div>
                                    </div>
                                    <Badge
                                        variant="secondary"
                                        className={`mt-2 ${badgeClass(r.status)}`}
                                    >
                                        {statusLabel(r.status)}
                                    </Badge>
                                </Link>
                            ))}
                        </div>

                        {/* Computer: the table */}
                        <div className="hidden overflow-x-auto rounded-xl border md:block">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                        <th className="w-32 text-left">
                                            Wapsi No.
                                        </th>
                                        <th className="w-28 text-left">
                                            Tareekh
                                        </th>
                                        <th className="text-left">Supplier</th>
                                        <th className="w-36 text-right">Kul</th>
                                        <th className="w-24 text-left">
                                            Halat
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {returns.data.map((r) => (
                                        <tr
                                            key={r.id}
                                            onClick={() =>
                                                router.visit(
                                                    `/purchase/returns/${r.id}`,
                                                )
                                            }
                                            className="hover:bg-muted/40 cursor-pointer [&>td]:px-4 [&>td]:py-2.5"
                                        >
                                            <td className="font-mono text-xs">
                                                <Link
                                                    href={`/purchase/returns/${r.id}`}
                                                    className="hover:underline"
                                                    onClick={(e) =>
                                                        e.stopPropagation()
                                                    }
                                                >
                                                    {r.number ?? '—'}
                                                </Link>
                                            </td>
                                            <td className="tabular-nums">
                                                {r.date}
                                            </td>
                                            <td className="font-medium">
                                                {r.supplier}
                                            </td>
                                            <td className="text-right font-mono tabular-nums">
                                                {money(r.total)}
                                            </td>
                                            <td>
                                                <Badge
                                                    variant="secondary"
                                                    className={badgeClass(
                                                        r.status,
                                                    )}
                                                >
                                                    {statusLabel(r.status)}
                                                </Badge>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}

                <Pagination page={returns} />
            </div>
        </>
    );
}
