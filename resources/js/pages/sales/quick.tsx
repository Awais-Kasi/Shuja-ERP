import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2, Zap } from 'lucide-react';
import { useState } from 'react';
import { NewPartyDialog, type Party } from '@/components/new-party-dialog';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money, rupees } from '@/lib/format';

type Customer = { id: number; code: string; name: string };
type Warehouse = { id: number; code: string; name: string };
type ItemOpt = { id: number; code: string; name: string; rate: number };
type AccountOpt = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};

type Props = {
    customers: Customer[];
    warehouses: Warehouse[];
    items: ItemOpt[];
    accounts: AccountOpt[];
    today: string;
    baseCurrency: string;
    defaultCustomerId: number | null;
};

type Line = { item_id: string; quantity: string; rate: string };

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:h-9';

/** Same columns for the line header and every line (from md up; a small card on phone). */
const lineCols = 'md:grid-cols-[minmax(0,1fr)_6rem_7rem_8rem_2.25rem]';

export default function QuickSale({
    customers: customersProp,
    warehouses,
    items,
    accounts,
    today,
    baseCurrency,
    defaultCustomerId,
}: Props) {
    const [customers, setCustomers] = useState<Party[]>(customersProp);
    const form = useForm<{
        customer_id: string;
        warehouse_id: string;
        invoice_date: string;
        memo: string;
        lines: Line[];
        amount_received: string;
        account_id: string;
    }>({
        customer_id: defaultCustomerId ? String(defaultCustomerId) : '',
        warehouse_id: warehouses[0] ? String(warehouses[0].id) : '',
        invoice_date: today,
        memo: '',
        lines: [{ item_id: '', quantity: '1', rate: '' }],
        amount_received: '',
        account_id: accounts[0] ? String(accounts[0].id) : '',
    });

    const setLine = (idx: number, key: keyof Line, val: string) => {
        form.setData(
            'lines',
            form.data.lines.map((l, i) =>
                i === idx ? { ...l, [key]: val } : l,
            ),
        );
    };
    // Picking an item auto-fills its saved sale price (only when the rate is still blank).
    const onItem = (idx: number, itemId: string) => {
        const item = items.find((it) => String(it.id) === itemId);
        form.setData(
            'lines',
            form.data.lines.map((l, i) =>
                i === idx
                    ? {
                          ...l,
                          item_id: itemId,
                          rate:
                              l.rate ||
                              (item && item.rate ? String(item.rate) : l.rate),
                      }
                    : l,
            ),
        );
    };
    const addLine = () =>
        form.setData('lines', [
            ...form.data.lines,
            { item_id: '', quantity: '1', rate: '' },
        ]);
    const removeLine = (idx: number) =>
        form.setData(
            'lines',
            form.data.lines.length > 1
                ? form.data.lines.filter((_, i) => i !== idx)
                : form.data.lines,
        );

    const lineAmount = (l: Line) =>
        parseFloat(l.quantity || '0') * parseFloat(l.rate || '0') || 0;
    const total = form.data.lines.reduce((s, l) => s + lineAmount(l), 0);
    const received = parseFloat(form.data.amount_received || '0') || 0;
    const balanceDue = Math.max(0, total - received);
    const currencyLabel = baseCurrency === 'PKR' ? 'Rs' : baseCurrency;

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/sales/quick');
    };

    const errors = Object.values(form.errors).filter(Boolean) as string[];

    return (
        <>
            <Head title="Nai Bikri" />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-4xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex items-center gap-2">
                    <Zap className="size-6 text-amber-500" />
                    <h1 className="text-2xl font-bold tracking-tight">
                        Nai Bikri
                    </h1>
                </div>

                <ScreenHelp>
                    Aik hi screen par bikri: gahak chunein (phutkar bikri ke
                    liye <b>"Cash Walk-in"</b> pehle se chuna hua hai), maal
                    daalein, aur agar paisa mil gaya to "Paisa mila" mein likh
                    dein — sab kuch aik saath ho jata hai.
                </ScreenHelp>

                {errors.length > 0 && (
                    <div className="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
                        <ul className="list-inside list-disc space-y-0.5">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* Header fields */}
                <div className="bg-card grid gap-4 rounded-2xl border p-4 shadow-sm sm:grid-cols-3">
                    <div className="space-y-1.5 sm:col-span-1">
                        <div className="flex items-center justify-between gap-2">
                            <Label>Gahak</Label>
                            <NewPartyDialog
                                kind="customer"
                                onCreated={(c) => {
                                    setCustomers((prev) => [...prev, c]);
                                    form.setData('customer_id', String(c.id));
                                }}
                            />
                        </div>
                        <select
                            className={selectClass}
                            value={form.data.customer_id}
                            onChange={(e) =>
                                form.setData('customer_id', e.target.value)
                            }
                            aria-label="Gahak"
                        >
                            <option value="">— Gahak chunein —</option>
                            {customers.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-1.5">
                        <Label>Godown</Label>
                        <select
                            className={selectClass}
                            value={form.data.warehouse_id}
                            onChange={(e) =>
                                form.setData('warehouse_id', e.target.value)
                            }
                            aria-label="Godown"
                        >
                            {warehouses.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-1.5">
                        <Label>Tareekh</Label>
                        <Input
                            type="date"
                            className="h-11 md:h-9"
                            value={form.data.invoice_date}
                            onChange={(e) =>
                                form.setData('invoice_date', e.target.value)
                            }
                        />
                    </div>
                </div>

                {/* Lines: a small card per line on phone, a table-like row from md up */}
                <div className="bg-card overflow-hidden rounded-2xl border shadow-sm">
                    <div
                        className={`bg-muted/50 text-muted-foreground hidden gap-3 px-3 py-2.5 text-xs font-medium tracking-wide uppercase md:grid ${lineCols}`}
                    >
                        <span>Maal</span>
                        <span>Tadaad</span>
                        <span>Rate</span>
                        <span className="text-right">Raqam</span>
                        <span />
                    </div>
                    <div className="divide-y">
                        {form.data.lines.map((l, idx) => (
                            <div
                                key={idx}
                                className={`grid grid-cols-2 gap-2 p-3 text-sm md:items-center md:gap-3 md:py-2 ${lineCols}`}
                            >
                                <div className="col-span-2 flex flex-col gap-1 md:col-span-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Maal
                                    </span>
                                    <select
                                        className={selectClass}
                                        value={l.item_id}
                                        onChange={(e) =>
                                            onItem(idx, e.target.value)
                                        }
                                        aria-label="Maal"
                                    >
                                        <option value="">— Maal chunein —</option>
                                        {items.map((it) => (
                                            <option key={it.id} value={it.id}>
                                                {it.name} ({it.code})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Tadaad
                                    </span>
                                    <Input
                                        type="number"
                                        inputMode="decimal"
                                        min="0"
                                        step="any"
                                        className="h-11 md:h-9"
                                        aria-label="Tadaad"
                                        value={l.quantity}
                                        onChange={(e) =>
                                            setLine(
                                                idx,
                                                'quantity',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Rate
                                    </span>
                                    <Input
                                        type="number"
                                        inputMode="decimal"
                                        min="0"
                                        step="any"
                                        className="h-11 md:h-9"
                                        aria-label="Rate"
                                        value={l.rate}
                                        onChange={(e) =>
                                            setLine(idx, 'rate', e.target.value)
                                        }
                                    />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Raqam
                                    </span>
                                    <span className="flex h-11 items-center font-mono font-semibold tabular-nums md:h-9 md:justify-end md:font-normal">
                                        {money(lineAmount(l))}
                                    </span>
                                </div>
                                <div className="flex items-end justify-end md:items-center">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        onClick={() => removeLine(idx)}
                                        disabled={form.data.lines.length === 1}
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
                            onClick={addLine}
                            className="h-11 gap-1.5 md:h-8"
                        >
                            <Plus className="size-4" /> Aur maal daalein
                        </Button>
                    </div>
                </div>

                {/* Totals + payment */}
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="bg-card space-y-3 rounded-2xl border p-4 shadow-sm">
                        <div className="text-sm font-semibold">
                            Paisa mila (abhi)
                        </div>
                        <div className="flex items-end gap-2">
                            <div className="flex-1 space-y-1.5">
                                <Label htmlFor="qs-received">
                                    Wusool raqam ({currencyLabel})
                                </Label>
                                <Input
                                    id="qs-received"
                                    type="number"
                                    inputMode="decimal"
                                    min="0"
                                    step="any"
                                    placeholder="0"
                                    className="h-11 md:h-9"
                                    value={form.data.amount_received}
                                    onChange={(e) =>
                                        form.setData(
                                            'amount_received',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11 md:h-9"
                                onClick={() =>
                                    form.setData(
                                        'amount_received',
                                        total ? total.toFixed(2) : '',
                                    )
                                }
                            >
                                Poora
                            </Button>
                        </div>
                        {received > 0 && (
                            <div className="space-y-1.5">
                                <Label>Kis mein aaya?</Label>
                                <select
                                    className={selectClass}
                                    value={form.data.account_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'account_id',
                                            e.target.value,
                                        )
                                    }
                                    aria-label="Kis mein aaya?"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.name} (
                                            {a.control_type === 'cash'
                                                ? 'Cash'
                                                : 'Bank'}
                                            )
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <p className="text-muted-foreground text-xs">
                            Khaali chhor dein agar poora udhaar hai — gahak ke
                            khate mein baqi chala jayega.
                        </p>
                    </div>

                    <div className="bg-card space-y-2 rounded-2xl border p-4 shadow-sm">
                        <div className="flex items-center justify-between text-sm">
                            <span className="text-muted-foreground">
                                Kul Bikri
                            </span>
                            <span className="font-mono text-lg font-bold tabular-nums">
                                {rupees(total)}
                            </span>
                        </div>
                        <div className="flex items-center justify-between text-sm">
                            <span className="text-muted-foreground">
                                Paisa mila
                            </span>
                            <span className="font-mono text-emerald-600 tabular-nums dark:text-emerald-400">
                                {money(received)}
                            </span>
                        </div>
                        <div className="flex items-center justify-between border-t pt-2 text-sm">
                            <span className="text-muted-foreground">
                                Baqi (Udhaar)
                            </span>
                            <span className="font-mono text-base font-bold text-rose-600 tabular-nums dark:text-rose-400">
                                {money(balanceDue)}
                            </span>
                        </div>
                    </div>
                </div>

                <div className="flex items-center justify-end gap-2 pb-6">
                    <Button
                        type="submit"
                        size="lg"
                        disabled={form.processing}
                        className="h-11 w-full gap-2 sm:w-auto md:h-10"
                    >
                        <Zap className="size-4" />{' '}
                        {form.processing
                            ? 'Save ho rahi hai…'
                            : 'Bikri Pakki Karein'}
                    </Button>
                </div>
            </form>
        </>
    );
}
