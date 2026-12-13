import { Head, router } from '@inertiajs/react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

type Row = {
    party: string;
    current: number;
    d1_30: number;
    d31_60: number;
    d61_90: number;
    d90_plus: number;
    // Money not tied to any bill: advances (minus) or old opening balances.
    on_account?: number;
    total: number;
    currencies?: string;
};
type Report = {
    as_of: string;
    base_currency?: string;
    has_foreign?: boolean;
    rows: Row[];
    totals: Omit<Row, 'party'>;
};

type NumKey = Exclude<keyof Row, 'party' | 'currencies'>;

const COLS: { key: NumKey; label: string }[] = [
    // "Current" = the paisa-dene-ki-tareekh has not come yet; the day columns
    // count how many days past that date the money is late.
    { key: 'current', label: 'Waqt baqi hai' },
    { key: 'd1_30', label: '1–30 din' },
    { key: 'd31_60', label: '31–60 din' },
    { key: 'd61_90', label: '61–90 din' },
    { key: 'd90_plus', label: '90+ din' },
    { key: 'on_account', label: 'Bina bill' },
    { key: 'total', label: 'Kul' },
];

export function AgingReport({
    title,
    subtitle,
    partyLabel,
    report,
}: {
    title: string;
    subtitle: string;
    partyLabel: string;
    report: Report;
}) {
    const setAsOf = (v: string) =>
        router.get(
            window.location.pathname,
            { as_of: v },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    // "Bina bill" only shows when some party has money not tied to a bill
    // (an advance, or an old opening balance) — otherwise it is just noise.
    const hasOnAccount =
        Math.abs(report.totals.on_account ?? 0) >= 0.01 ||
        report.rows.some((r) => Math.abs(r.on_account ?? 0) >= 0.01);
    const cols = COLS.filter((c) => c.key !== 'on_account' || hasOnAccount);
    return (
        <>
            <Head title={title} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {title}
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {subtitle} · {report.as_of} tak
                            {report.base_currency
                                ? ` · raqam ${report.base_currency} mein`
                                : ''}
                            {' · '}din = paisa dene ki tareekh se kitne din upar
                        </p>
                    </div>
                    <div className="grid gap-1.5">
                        <Label className="text-xs">Kis tareekh tak</Label>
                        <Input
                            type="date"
                            value={report.as_of}
                            onChange={(e) => setAsOf(e.target.value)}
                            className="w-44"
                        />
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="text-left">{partyLabel}</th>
                                {cols.map((c) => (
                                    <th key={c.key} className="text-right">
                                        {c.label}
                                    </th>
                                ))}
                                {report.has_foreign && (
                                    <th className="text-right">
                                        Doosri currency
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {report.rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={
                                            cols.length +
                                            1 +
                                            (report.has_foreign ? 1 : 0)
                                        }
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Kisi ka kuch baqi nahi.
                                    </td>
                                </tr>
                            )}
                            {report.rows.map((r, i) => (
                                <tr
                                    key={i}
                                    className="[&>td]:px-4 [&>td]:py-2.5"
                                >
                                    <td className="font-medium">{r.party}</td>
                                    {cols.map((c) => (
                                        <td
                                            key={c.key}
                                            className={`text-right font-mono tabular-nums ${c.key === 'total' ? 'font-semibold' : ''} ${c.key === 'd90_plus' && r.d90_plus > 0 ? 'text-rose-600' : ''}`}
                                        >
                                            {r[c.key]
                                                ? money(r[c.key] ?? 0)
                                                : '—'}
                                        </td>
                                    ))}
                                    {report.has_foreign && (
                                        <td className="text-muted-foreground text-right font-mono text-xs tabular-nums">
                                            {r.currencies || '—'}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-3">
                                <td>Kul</td>
                                {cols.map((c) => (
                                    <td
                                        key={c.key}
                                        className="text-right font-mono tabular-nums"
                                    >
                                        {money(report.totals[c.key] ?? 0)}
                                    </td>
                                ))}
                                {report.has_foreign && <td />}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </>
    );
}

export default function AgedReceivables({ report }: { report: Report }) {
    return (
        <AgingReport
            title="Gahak ka Purana Udhaar"
            subtitle="Kis gahak se kitna paisa lena hai, aur kitni der se"
            partyLabel="Gahak"
            report={report}
        />
    );
}
