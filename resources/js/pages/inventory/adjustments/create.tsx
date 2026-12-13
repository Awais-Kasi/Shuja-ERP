import { Head, Link, useForm } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAppMode } from '@/hooks/use-app-mode';
import { adjustmentReasonLabel } from '@/lib/labels';

type Item = { id: number; code: string; name: string };
type Warehouse = { id: number; code: string; name: string };
type Account = { id: number; code?: string; label: string };

type Line = {
    item_id: string;
    warehouse_id: string;
    quantity: string;
    rate: string;
    description: string;
};

const emptyLine = (warehouseId = ''): Line => ({
    item_id: '',
    warehouse_id: warehouseId,
    quantity: '',
    rate: '',
    description: '',
});

const REASONS = ['adjustment', 'opening', 'damage', 'count'];

/**
 * The usual "dusra khata" (offset account) for each reason, by chart code, so
 * Aasaan mode never has to ask for a GL account:
 *  - opening stock → 3100 Owner's Capital (the owner's own maal brought in)
 *  - damage / count / durusti → 5500 Inventory Variance (stock gain / loss)
 */
const DEFAULT_OFFSET_CODE: Record<string, string> = {
    adjustment: '5500',
    opening: '3100',
    damage: '5500',
    count: '5500',
};

/** One plain line under "Wajah" saying how to fill the quantities. */
const REASON_HINT: Record<string, string> = {
    adjustment:
        'Stock sahi karne ke liye: barhana ho to plus (+), ghatana ho to minus (−) tadaad likhein.',
    opening:
        'Pehle se pada maal pehli dafa system mein daalein: plus (+) tadaad aur us ka rate.',
    damage: 'Toota / kharab maal stock se nikaalein: tadaad minus (−) mein likhein, jaise −5.',
    count: 'Ginti mein farq: zyada nikla to plus (+), kam nikla to minus (−) likhein.',
};

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:h-9';

/** Same columns for the line header and every line (from md up; a small card on phone). */
const lineCols =
    'md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_7rem_7rem_minmax(0,1fr)_2.25rem]';

export default function CreateAdjustment({
    items,
    warehouses,
    accounts,
    today,
}: {
    items: Item[];
    warehouses: Warehouse[];
    accounts: Account[];
    today: string;
}) {
    const { mode } = useAppMode();
    const simple = mode === 'simple';

    /** The usual khata for a reason ('' when this company's chart doesn't have it). */
    const defaultOffsetId = (reason: string): string => {
        const code = DEFAULT_OFFSET_CODE[reason];
        const account = code
            ? accounts.find((a) => a.code === code)
            : undefined;
        return account ? String(account.id) : '';
    };
    const firstWarehouse = warehouses[0] ? String(warehouses[0].id) : '';

    const form = useForm<{
        adjustment_date: string;
        reason: string;
        offset_account_id: string;
        memo: string;
        lines: Line[];
    }>({
        adjustment_date: today,
        reason: 'adjustment',
        offset_account_id: defaultOffsetId('adjustment'),
        memo: '',
        lines: [emptyLine(firstWarehouse)],
    });

    const lines = form.data.lines;
    const setLines = (n: Line[]) => form.setData('lines', n);
    const update = (i: number, field: keyof Line, value: string) =>
        setLines(
            lines.map((l, idx) => (idx === i ? { ...l, [field]: value } : l)),
        );
    const addLine = () =>
        setLines([
            ...lines,
            emptyLine(lines[lines.length - 1]?.warehouse_id ?? firstWarehouse),
        ]);
    const removeLine = (i: number) =>
        setLines(
            lines.length > 1 ? lines.filter((_, idx) => idx !== i) : lines,
        );

    const pickReason = (reason: string) =>
        form.setData((d) => ({
            ...d,
            reason,
            // Follow the reason's usual khata — unless one was picked by hand.
            offset_account_id:
                !d.offset_account_id ||
                d.offset_account_id === defaultOffsetId(d.reason)
                    ? defaultOffsetId(reason) || d.offset_account_id
                    : d.offset_account_id,
        }));

    // Aasaan mode: the khata is picked automatically from the reason. The
    // picker only shows when this company's chart has no usual khata for it.
    const autoOffset =
        form.data.offset_account_id !== '' &&
        form.data.offset_account_id === defaultOffsetId(form.data.reason);
    const showOffsetPicker = !simple || !autoOffset;

    // "Nuqsaan" with a plus quantity would ADD stock — almost always a slip.
    const damageWithPlus =
        form.data.reason === 'damage' &&
        lines.some((l) => (parseFloat(l.quantity) || 0) > 0);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/inventory/adjustments');
    };

    const errors = Object.values(form.errors).filter(Boolean) as string[];

    return (
        <>
            <Head title="Nayi Stock Durusti" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6"
            >
                <div>
                    <Button
                        asChild
                        variant="ghost"
                        size="sm"
                        className="mb-2 -ml-2 h-11 md:h-8"
                    >
                        <Link href="/inventory/adjustments">
                            <ArrowLeft className="size-4" /> Wapas
                        </Link>
                    </Button>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Nayi Stock Durusti
                        </h1>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="h-11 w-full sm:w-auto md:h-9"
                        >
                            {form.processing
                                ? 'Save ho rahi hai…'
                                : 'Durusti Pakki Karein'}
                        </Button>
                    </div>
                </div>

                {errors.length > 0 && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        <ul className="list-inside list-disc space-y-0.5">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="bg-card grid gap-4 rounded-2xl border p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="adj-date">Tareekh</Label>
                        <Input
                            id="adj-date"
                            type="date"
                            className="h-11 md:h-9"
                            value={form.data.adjustment_date}
                            onChange={(e) =>
                                form.setData('adjustment_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="adj-reason">Wajah</Label>
                        <select
                            id="adj-reason"
                            className={selectClass}
                            value={form.data.reason}
                            onChange={(e) => pickReason(e.target.value)}
                        >
                            {REASONS.map((r) => (
                                <option key={r} value={r}>
                                    {adjustmentReasonLabel(r)}
                                </option>
                            ))}
                        </select>
                        <p className="text-muted-foreground text-xs">
                            {REASON_HINT[form.data.reason]}
                        </p>
                    </div>
                    {showOffsetPicker && (
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="adj-offset">Dusra Khata</Label>
                            <select
                                id="adj-offset"
                                className={selectClass}
                                value={form.data.offset_account_id}
                                onChange={(e) =>
                                    form.setData(
                                        'offset_account_id',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="">— Khata chunein —</option>
                                {accounts.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div
                        className={`grid content-start gap-1.5 ${showOffsetPicker ? '' : 'lg:col-span-2'}`}
                    >
                        <Label htmlFor="adj-memo">
                            Note{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="adj-memo"
                            className="h-11 md:h-9"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            placeholder="Maslan: barish mein bori geeli ho gayi"
                        />
                    </div>
                </div>

                {damageWithPlus && (
                    <div className="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                        <p>
                            Nuqsaan mein tadaad minus (−) mein likhein, jaise
                            −5. Plus (+) likhne se stock <b>barh</b> jayega.
                        </p>
                    </div>
                )}

                {/* Lines: a small card per line on phone, a table-like row from md up */}
                <div className="bg-card overflow-hidden rounded-2xl border shadow-sm">
                    <div
                        className={`bg-muted/50 text-muted-foreground hidden gap-3 px-3 py-2.5 text-xs font-medium tracking-wide uppercase md:grid ${lineCols}`}
                    >
                        <span>Maal</span>
                        <span>Godown</span>
                        <span className="text-right">Tadaad (±)</span>
                        <span className="text-right">Rate</span>
                        <span>Tafseel</span>
                        <span />
                    </div>
                    <div className="divide-y">
                        {lines.map((line, i) => (
                            <div
                                key={i}
                                className={`grid grid-cols-2 gap-2 p-3 text-sm md:items-center md:gap-3 md:py-2 ${lineCols}`}
                            >
                                <div className="col-span-2 flex flex-col gap-1 md:col-span-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Maal
                                    </span>
                                    <select
                                        className={selectClass}
                                        value={line.item_id}
                                        onChange={(e) =>
                                            update(i, 'item_id', e.target.value)
                                        }
                                        aria-label="Maal"
                                    >
                                        <option value="">
                                            — Maal chunein —
                                        </option>
                                        {items.map((it) => (
                                            <option key={it.id} value={it.id}>
                                                {it.name} ({it.code})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="col-span-2 flex flex-col gap-1 md:col-span-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Godown
                                    </span>
                                    <select
                                        className={selectClass}
                                        value={line.warehouse_id}
                                        onChange={(e) =>
                                            update(
                                                i,
                                                'warehouse_id',
                                                e.target.value,
                                            )
                                        }
                                        aria-label="Godown"
                                    >
                                        <option value="">— Godown —</option>
                                        {warehouses.map((w) => (
                                            <option key={w.id} value={w.id}>
                                                {w.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Tadaad (±)
                                    </span>
                                    <Input
                                        inputMode="decimal"
                                        className="h-11 text-right font-mono tabular-nums md:h-9"
                                        aria-label="Tadaad"
                                        value={line.quantity}
                                        onChange={(e) =>
                                            update(
                                                i,
                                                'quantity',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="±0"
                                    />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Rate
                                    </span>
                                    <Input
                                        inputMode="decimal"
                                        className="h-11 text-right font-mono tabular-nums md:h-9"
                                        aria-label="Rate"
                                        value={line.rate}
                                        onChange={(e) =>
                                            update(i, 'rate', e.target.value)
                                        }
                                        placeholder="Ausat"
                                    />
                                </div>
                                <div className="col-span-2 flex flex-col gap-1 md:col-span-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Tafseel{' '}
                                        <span className="font-normal">
                                            (zaroori nahi)
                                        </span>
                                    </span>
                                    <Input
                                        className="h-11 md:h-9"
                                        aria-label="Tafseel"
                                        value={line.description}
                                        onChange={(e) =>
                                            update(
                                                i,
                                                'description',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="—"
                                    />
                                </div>
                                <div className="col-span-2 flex justify-end md:col-span-1 md:items-center">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        onClick={() => removeLine(i)}
                                        disabled={lines.length === 1}
                                        className="text-muted-foreground size-11 hover:text-rose-600 md:size-9"
                                        title="Yeh line hatayein"
                                        aria-label="Yeh line hatayein"
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                    <div className="border-t p-3">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="h-11 gap-1.5 md:h-8"
                            onClick={addLine}
                        >
                            <Plus className="size-4" /> Aur maal daalein
                        </Button>
                    </div>
                </div>
                <p className="text-muted-foreground pb-6 text-xs">
                    Plus (+) tadaad stock barhaati hai (is rate par — rate khali
                    chhorein to maal ki maujooda ausat laagat lagegi); minus (−)
                    tadaad stock kam karti hai (pichli laagat par — rate ki
                    zaroorat nahi).
                </p>
            </form>
        </>
    );
}
