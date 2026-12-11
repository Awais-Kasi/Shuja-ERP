import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';

type Row = {
    id: number;
    number: string | null;
    date: string;
    supplier: string;
    warehouse: string;
    status: string;
    billed: boolean;
    total_value: number;
};
type Paginator<T> = { data: T[]; total: number };

export default function ReceiptsIndex({
    receipts,
}: {
    receipts: Paginator<Row>;
}) {
    const { can } = usePermissions();
    return (
        <>
            <Head title="Maal ki Rasid" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Maal ki Rasid
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {receipts.total} rasid
                        </p>
                    </div>
                    {can('purchase.grn.create') && (
                        <Button asChild>
                            <Link href="/purchase/receipts/create">
                                <Plus className="size-4" /> Nayi Rasid
                            </Link>
                        </Button>
                    )}
                </div>
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-32">Rasid No.</th>
                                <th className="w-28">Tareekh</th>
                                <th>Supplier</th>
                                <th className="w-20">Godown</th>
                                <th className="w-36 text-right">Qeemat</th>
                                <th className="w-24">Bill?</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {receipts.data.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Abhi tak koi rasid nahi.
                                    </td>
                                </tr>
                            )}
                            {receipts.data.map((g) => (
                                <tr
                                    key={g.id}
                                    onClick={() =>
                                        router.visit(
                                            `/purchase/receipts/${g.id}`,
                                        )
                                    }
                                    className="hover:bg-muted/40 cursor-pointer"
                                >
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {g.number ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5 tabular-nums">
                                        {g.date}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {g.supplier}
                                    </td>
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {g.warehouse}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(g.total_value)}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {g.billed ? (
                                            <Badge
                                                variant="secondary"
                                                className="bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
                                            >
                                                Bill ban gaya
                                            </Badge>
                                        ) : (
                                            <Badge variant="outline">
                                                Bill baaki
                                            </Badge>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}
