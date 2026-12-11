import { Head, Link, router } from '@inertiajs/react';
import { ClipboardList, Plus } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { Pagination, type Paginated } from '@/components/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/use-permissions';
import { adjustmentReasonLabel, statusLabel } from '@/lib/labels';

type Row = {
    id: number;
    number: string | null;
    date: string;
    reason: string;
    memo: string | null;
    status: string;
    lines_count: number;
};

export default function AdjustmentsIndex({
    adjustments,
}: {
    adjustments: Paginated<Row>;
}) {
    const { can } = usePermissions();
    const canCreate = can('inventory.adjustment.create');
    const empty = adjustments.data.length === 0;

    return (
        <>
            <Head title="Stock Durusti" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Stock Durusti
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {adjustments.total} durusti · shuruaati stock,
                            nuqsaan ya ginti ka farq
                        </p>
                    </div>
                    {canCreate && (
                        <Button asChild className="h-11 md:h-9">
                            <Link href="/inventory/adjustments/create">
                                <Plus className="size-4" /> Nayi Durusti
                            </Link>
                        </Button>
                    )}
                </div>

                {empty && (
                    <div className="rounded-xl border">
                        <EmptyState
                            icon={ClipboardList}
                            title="Abhi tak koi durusti nahi."
                            hint="Shuruaati stock daalna ho, maal toot gaya ho, ya ginti mein farq aaye — 'Nayi Durusti' dabayein."
                            actionLabel={canCreate ? 'Nayi Durusti' : undefined}
                            actionHref={
                                canCreate
                                    ? '/inventory/adjustments/create'
                                    : undefined
                            }
                        />
                    </div>
                )}

                {!empty && (
                    <>
                        {/* Phone: one card per durusti */}
                        <div className="space-y-2 md:hidden">
                            {adjustments.data.map((a) => (
                                <Link
                                    key={a.id}
                                    href={`/inventory/adjustments/${a.id}`}
                                    className="bg-card active:bg-muted/40 block rounded-xl border p-3 shadow-sm"
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <div className="font-medium">
                                                {adjustmentReasonLabel(
                                                    a.reason,
                                                )}
                                            </div>
                                            <div className="text-muted-foreground mt-0.5 text-xs">
                                                <span className="font-mono">
                                                    {a.number ?? '—'}
                                                </span>{' '}
                                                · {a.date} · {a.lines_count}{' '}
                                                cheezein
                                            </div>
                                            {a.memo && (
                                                <div className="text-muted-foreground mt-1 truncate text-xs">
                                                    {a.memo}
                                                </div>
                                            )}
                                        </div>
                                        <Badge
                                            variant="secondary"
                                            className="shrink-0"
                                        >
                                            {statusLabel(a.status)}
                                        </Badge>
                                    </div>
                                </Link>
                            ))}
                        </div>

                        {/* Computer: the table */}
                        <div className="hidden overflow-x-auto rounded-xl border md:block">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                        <th className="w-32">Durusti No.</th>
                                        <th className="w-28">Tareekh</th>
                                        <th className="w-36">Wajah</th>
                                        <th>Note</th>
                                        <th className="w-24 text-right">
                                            Cheezein
                                        </th>
                                        <th className="w-24">Halat</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {adjustments.data.map((a) => (
                                        <tr
                                            key={a.id}
                                            onClick={() =>
                                                router.visit(
                                                    `/inventory/adjustments/${a.id}`,
                                                )
                                            }
                                            className="hover:bg-muted/40 cursor-pointer"
                                        >
                                            <td className="px-4 py-2.5 font-mono text-xs">
                                                <Link
                                                    href={`/inventory/adjustments/${a.id}`}
                                                    className="hover:underline"
                                                    onClick={(e) =>
                                                        e.stopPropagation()
                                                    }
                                                >
                                                    {a.number ?? '—'}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2.5 tabular-nums">
                                                {a.date}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                {adjustmentReasonLabel(
                                                    a.reason,
                                                )}
                                            </td>
                                            <td className="text-muted-foreground px-4 py-2.5">
                                                {a.memo ?? '—'}
                                            </td>
                                            <td className="px-4 py-2.5 text-right tabular-nums">
                                                {a.lines_count}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <Badge variant="secondary">
                                                    {statusLabel(a.status)}
                                                </Badge>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}

                <Pagination page={adjustments} />
            </div>
        </>
    );
}
