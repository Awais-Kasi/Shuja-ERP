import { Head, router } from '@inertiajs/react';
import { money } from '@/lib/format';

type Row = { id: number; code: string; name: string; payable: number };

export default function SupplierLedger({
    rows,
    total,
}: {
    rows: Row[];
    total: number;
}) {
    return (
        <>
            <Head title="Supplier Khata" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Supplier Khata
                    </h1>
                    <p className="text-muted-foreground text-sm">
                        Kis supplier ko kitna dena hai — naam par click karein
                        to us ka poora khata khul jayega.
                    </p>
                </div>
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="hidden w-28 text-left sm:table-cell">
                                    Code
                                </th>
                                <th className="text-left">Supplier</th>
                                <th className="w-40 text-right">Dena hai</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={3}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Kisi supplier ko kuch dena baqi nahi.
                                    </td>
                                </tr>
                            )}
                            {rows.map((r) => (
                                <tr
                                    key={r.id}
                                    onClick={() =>
                                        router.visit(
                                            `/purchase/supplier-ledger/${r.id}`,
                                        )
                                    }
                                    className="hover:bg-muted/40 cursor-pointer"
                                >
                                    <td className="hidden px-4 py-3 font-mono text-xs sm:table-cell">
                                        {r.code}
                                    </td>
                                    <td className="px-4 py-3">
                                        <div className="font-medium">
                                            {r.name}
                                        </div>
                                        <div className="text-muted-foreground font-mono text-xs sm:hidden">
                                            {r.code}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 text-right font-mono tabular-nums">
                                        {money(r.payable)}
                                        {r.payable < 0 && (
                                            <div className="text-xs font-normal text-emerald-600 dark:text-emerald-400">
                                                advance (peshgi)
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-3">
                                <td
                                    colSpan={2}
                                    className="hidden text-right sm:table-cell"
                                >
                                    Kul dena
                                </td>
                                <td className="text-right sm:hidden">
                                    Kul dena
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(total)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Minus (−) ka matlab aap ka advance (peshgi) supplier ke paas
                    jama hai.
                </p>
            </div>
        </>
    );
}
