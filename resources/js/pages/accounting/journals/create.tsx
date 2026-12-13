import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { money } from '@/lib/format';

type Account = {
    id: number;
    code: string;
    name: string;
    type: string;
    /** 'ar' (Lena) / 'ap' (Dena) lines must name their gahak / supplier. */
    control_type: string | null;
};
type CostCenter = { id: number; code: string; name: string };
type Party = { id: number; code: string | null; name: string };

type Line = {
    account_id: string;
    party_id: string;
    debit: string;
    credit: string;
    cost_center_id: string;
    description: string;
};

const emptyLine = (): Line => ({
    account_id: '',
    party_id: '',
    debit: '',
    credit: '',
    cost_center_id: '',
    description: '',
});

/** A line with no khata and no amount — left out when the voucher is saved. */
const isBlank = (l: Line) =>
    !l.account_id && !(parseFloat(l.debit) > 0) && !(parseFloat(l.credit) > 0);

export default function CreateJournal({
    accounts,
    costCenters,
    customers,
    suppliers,
    baseCurrency,
    today,
}: {
    accounts: Account[];
    costCenters: CostCenter[];
    customers: Party[];
    suppliers: Party[];
    baseCurrency: string;
    today: string;
}) {
    const form = useForm<{
        entry_date: string;
        reference: string;
        memo: string;
        lines: Line[];
    }>({
        entry_date: today,
        reference: '',
        memo: '',
        lines: [emptyLine(), emptyLine()],
    });

    const lines = form.data.lines;
    const setLines = (next: Line[]) => form.setData('lines', next);

    const updateLine = (i: number, field: keyof Line, value: string) => {
        const next = lines.map((l, idx) => {
            if (idx !== i) return l;
            const updated = { ...l, [field]: value };
            // keep each line one-sided
            if (field === 'debit' && value) updated.credit = '';
            if (field === 'credit' && value) updated.debit = '';
            // a new khata needs its own gahak / supplier
            if (field === 'account_id') updated.party_id = '';
            return updated;
        });
        setLines(next);
    };

    const controlOf = (accountId: string) =>
        accounts.find((a) => String(a.id) === accountId)?.control_type ?? null;

    const errors = form.errors as Record<string, string>;
    /** Server message for one field of one line, e.g. lines.2.account_id. */
    const lineError = (i: number, ...fields: string[]) =>
        fields.map((f) => errors[`lines.${i}.${f}`]).find(Boolean);

    const totalDebit = lines.reduce(
        (s, l) => s + (parseFloat(l.debit) || 0),
        0,
    );
    const totalCredit = lines.reduce(
        (s, l) => s + (parseFloat(l.credit) || 0),
        0,
    );
    const diff = Math.round((totalDebit - totalCredit) * 10000) / 10000;
    const balanced = diff === 0 && totalDebit > 0;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // Empty rows are left out, here and on screen, so the server's
        // "lines.N" errors point at the rows the user still sees.
        const filled = lines.filter((l) => !isBlank(l));
        if (filled.length !== lines.length) setLines(filled);
        form.transform((data) => ({
            ...data,
            lines: data.lines.filter((l) => !isBlank(l)),
        }));
        form.post('/accounting/journals');
    };

    const postingError = errors.posting ?? errors.lines;

    return (
        <>
            <Head title="Naya Voucher" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Voucher
                    </h1>
                    <div className="flex items-center gap-3">
                        <div
                            className={`rounded-md px-3 py-1.5 text-sm font-medium tabular-nums ${
                                balanced
                                    ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    : 'bg-amber-500/15 text-amber-600 dark:text-amber-400'
                            }`}
                        >
                            {balanced
                                ? 'Barabar'
                                : `Farq ${money(Math.abs(diff))}`}
                        </div>
                        <Button
                            type="submit"
                            disabled={!balanced || form.processing}
                        >
                            Voucher Pakka Karein
                        </Button>
                    </div>
                </div>

                {postingError && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        {postingError}
                    </div>
                )}

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="entry_date">Tareekh</Label>
                        <Input
                            id="entry_date"
                            type="date"
                            value={form.data.entry_date}
                            onChange={(e) =>
                                form.setData('entry_date', e.target.value)
                            }
                        />
                        {form.errors.entry_date && (
                            <p className="text-destructive text-xs">
                                {form.errors.entry_date}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="reference">Hawala</Label>
                        <Input
                            id="reference"
                            value={form.data.reference}
                            onChange={(e) =>
                                form.setData('reference', e.target.value)
                            }
                            placeholder="Marzi se"
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="memo">Tafseel</Label>
                        <Input
                            id="memo"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            placeholder="Yeh entry kis liye hai?"
                        />
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[720px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-[30%]">Khaata</th>
                                <th>Tafseel</th>
                                <th className="w-40">Cost center</th>
                                <th className="w-32 text-right">Debit</th>
                                <th className="w-32 text-right">Credit</th>
                                <th className="w-10"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lines.map((line, i) => (
                                <tr
                                    key={i}
                                    className="align-top [&>td]:px-3 [&>td]:py-1.5"
                                >
                                    <td>
                                        <Select
                                            value={line.account_id}
                                            onValueChange={(v) =>
                                                updateLine(i, 'account_id', v)
                                            }
                                        >
                                            <SelectTrigger className="w-full">
                                                <SelectValue placeholder="Khaata chunein" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {accounts.map((a) => (
                                                    <SelectItem
                                                        key={a.id}
                                                        value={String(a.id)}
                                                    >
                                                        <span className="font-mono text-xs">
                                                            {a.code}
                                                        </span>{' '}
                                                        {a.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {(() => {
                                            const control = controlOf(
                                                line.account_id,
                                            );
                                            if (
                                                control !== 'ar' &&
                                                control !== 'ap'
                                            ) {
                                                return null;
                                            }
                                            const parties =
                                                control === 'ar'
                                                    ? customers
                                                    : suppliers;
                                            return (
                                                <Select
                                                    value={line.party_id}
                                                    onValueChange={(v) =>
                                                        updateLine(
                                                            i,
                                                            'party_id',
                                                            v,
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="mt-1.5 w-full">
                                                        <SelectValue
                                                            placeholder={
                                                                control === 'ar'
                                                                    ? 'Gahak chunein'
                                                                    : 'Supplier chunein'
                                                            }
                                                        />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {parties.map((p) => (
                                                            <SelectItem
                                                                key={p.id}
                                                                value={String(
                                                                    p.id,
                                                                )}
                                                            >
                                                                {p.name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            );
                                        })()}
                                        {lineError(
                                            i,
                                            'account_id',
                                            'party_id',
                                        ) && (
                                            <p className="text-destructive mt-1 text-xs">
                                                {lineError(
                                                    i,
                                                    'account_id',
                                                    'party_id',
                                                )}
                                            </p>
                                        )}
                                    </td>
                                    <td>
                                        <Input
                                            value={line.description}
                                            onChange={(e) =>
                                                updateLine(
                                                    i,
                                                    'description',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="—"
                                        />
                                    </td>
                                    <td>
                                        <Select
                                            value={line.cost_center_id}
                                            onValueChange={(v) =>
                                                updateLine(
                                                    i,
                                                    'cost_center_id',
                                                    v,
                                                )
                                            }
                                        >
                                            <SelectTrigger className="w-full">
                                                <SelectValue placeholder="—" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {costCenters.map((c) => (
                                                    <SelectItem
                                                        key={c.id}
                                                        value={String(c.id)}
                                                    >
                                                        {c.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        {lineError(i, 'cost_center_id') && (
                                            <p className="text-destructive mt-1 text-xs">
                                                {lineError(i, 'cost_center_id')}
                                            </p>
                                        )}
                                    </td>
                                    <td>
                                        <Input
                                            inputMode="decimal"
                                            className="text-right font-mono tabular-nums"
                                            value={line.debit}
                                            onChange={(e) =>
                                                updateLine(
                                                    i,
                                                    'debit',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="0.00"
                                        />
                                    </td>
                                    <td>
                                        <Input
                                            inputMode="decimal"
                                            className="text-right font-mono tabular-nums"
                                            value={line.credit}
                                            onChange={(e) =>
                                                updateLine(
                                                    i,
                                                    'credit',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="0.00"
                                        />
                                        {lineError(i, 'debit', 'credit') && (
                                            <p className="text-destructive mt-1 text-xs">
                                                {lineError(
                                                    i,
                                                    'debit',
                                                    'credit',
                                                )}
                                            </p>
                                        )}
                                    </td>
                                    <td className="text-center">
                                        {lines.length > 2 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                onClick={() =>
                                                    setLines(
                                                        lines.filter(
                                                            (_, idx) =>
                                                                idx !== i,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 className="text-muted-foreground size-4" />
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="border-t-2">
                            <tr className="font-medium [&>td]:px-3 [&>td]:py-2.5">
                                <td colSpan={3}>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setLines([...lines, emptyLine()])
                                        }
                                    >
                                        <Plus className="size-4" /> Nayi line
                                    </Button>
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalDebit)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalCredit)}
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Raqam {baseCurrency} mein. Har line mein ya debit ya credit;
                    voucher barabar hone par hi pakka hoga. Khaali lines khud
                    hat jayengi. Lena / Dena (Udhaar) ke khaate par gahak ya
                    supplier chunna zaroori hai.
                </p>
            </form>
        </>
    );
}
