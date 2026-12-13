import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

type Option = { id: number; code: string; name: string };
type InvLine = {
    id: number;
    item_id: number;
    remaining: number;
    rate: number;
    unit_cost: number;
};
type Invoice = {
    id: number;
    customer_id: number;
    number: string;
    warehouse_id: number;
    lines: InvLine[];
};
type Line = {
    item_id: string;
    sales_invoice_line_id: number | null;
    quantity: string;
    rate: string;
};

const emptyLine = (): Line => ({
    item_id: '',
    sales_invoice_line_id: null,
    quantity: '',
    rate: '',
});

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 md:h-9';

/** Same columns for the line header and every line (from md up; a small card on phone). */
const lineCols = 'md:grid-cols-[minmax(0,1fr)_7rem_7rem_8rem_2.25rem]';

export default function CreateSalesReturn({
    customers,
    warehouses,
    items,
    invoices,
    today,
}: {
    customers: Option[];
    warehouses: Option[];
    items: Option[];
    invoices: Invoice[];
    today: string;
}) {
    const [lines, setLines] = useState<Line[]>([emptyLine()]);
    const form = useForm({
        customer_id: '',
        sales_invoice_id: '',
        warehouse_id: warehouses.length === 1 ? String(warehouses[0].id) : '',
        return_date: today,
        tax_amount: '',
        memo: '',
    });

    const customerInvoices = useMemo(
        () =>
            invoices.filter(
                (i) => String(i.customer_id) === form.data.customer_id,
            ),
        [invoices, form.data.customer_id],
    );

    const setCustomer = (v: string) => {
        form.setData((d) => ({ ...d, customer_id: v, sales_invoice_id: '' }));
        setLines([emptyLine()]);
    };
    const loadInvoice = (v: string) => {
        const inv = invoices.find((i) => String(i.id) === v);
        form.setData((d) => ({
            ...d,
            sales_invoice_id: v,
            warehouse_id: inv ? String(inv.warehouse_id) : d.warehouse_id,
        }));
        setLines(
            inv
                ? inv.lines.map((l) => ({
                      item_id: String(l.item_id),
                      sales_invoice_line_id: l.id,
                      quantity: String(l.remaining),
                      rate: String(l.rate),
                  }))
                : [emptyLine()],
        );
    };
    const update = (i: number, f: keyof Line, val: string) =>
        setLines(lines.map((l, idx) => (idx === i ? { ...l, [f]: val } : l)));
    const removeLine = (i: number) =>
        setLines(
            lines.length > 1 ? lines.filter((_, idx) => idx !== i) : lines,
        );

    const lineAmount = (l: Line) =>
        (parseFloat(l.quantity) || 0) * (parseFloat(l.rate) || 0);
    const subtotal = lines.reduce((s, l) => s + lineAmount(l), 0);
    const tax = parseFloat(form.data.tax_amount) || 0;
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            lines: lines
                .filter((l) => l.item_id && (parseFloat(l.quantity) || 0) > 0)
                .map((l) => ({
                    item_id: Number(l.item_id),
                    sales_invoice_line_id: l.sales_invoice_line_id,
                    quantity: parseFloat(l.quantity) || 0,
                    rate: parseFloat(l.rate) || 0,
                })),
        }));
        form.post('/sales/returns');
    };

    return (
        <>
            <Head title="Gahak se Nayi Wapsi" />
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
                        <Link href="/sales/returns">
                            <ArrowLeft className="size-4" /> Wapas
                        </Link>
                    </Button>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Gahak se Nayi Wapsi
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                Gahak ne jo maal wapas kiya, woh yahan likhein.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            className="h-11 w-full sm:w-auto md:h-9"
                            disabled={
                                form.processing ||
                                !form.data.customer_id ||
                                !form.data.warehouse_id
                            }
                        >
                            {form.processing
                                ? 'Save ho rahi hai…'
                                : 'Wapsi Pakki Karein'}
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
                    <div className="grid gap-1.5">
                        <Label htmlFor="sr-customer">Gahak</Label>
                        <select
                            id="sr-customer"
                            className={selectClass}
                            value={form.data.customer_id}
                            onChange={(e) => setCustomer(e.target.value)}
                        >
                            <option value="">— Gahak chunein —</option>
                            {customers.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sr-invoice">
                            Kis bill ki wapsi?{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <select
                            id="sr-invoice"
                            className={selectClass}
                            value={form.data.sales_invoice_id}
                            onChange={(e) => loadInvoice(e.target.value)}
                            disabled={!form.data.customer_id}
                        >
                            <option value="">— Bina bill ke —</option>
                            {customerInvoices.map((i) => (
                                <option key={i.id} value={i.id}>
                                    {i.number}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sr-warehouse">
                            Kis godown mein wapas aaya
                        </Label>
                        <select
                            id="sr-warehouse"
                            className={selectClass}
                            value={form.data.warehouse_id}
                            onChange={(e) =>
                                form.setData('warehouse_id', e.target.value)
                            }
                        >
                            <option value="">— Godown chunein —</option>
                            {warehouses.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="sr-date">Tareekh</Label>
                        <Input
                            id="sr-date"
                            type="date"
                            className="h-11 md:h-9"
                            value={form.data.return_date}
                            onChange={(e) =>
                                form.setData('return_date', e.target.value)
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
                        <span className="text-right">Tadaad</span>
                        <span className="text-right">Rate</span>
                        <span className="text-right">Raqam</span>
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
                                        // A line from the bill keeps the bill's maal.
                                        disabled={
                                            line.sales_invoice_line_id !== null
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
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Tadaad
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
                                        placeholder="0"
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
                                        placeholder="0.00"
                                    />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Raqam
                                    </span>
                                    <span className="flex h-11 items-center font-mono font-semibold tabular-nums md:h-9 md:justify-end md:font-normal">
                                        {money(lineAmount(line))}
                                    </span>
                                </div>
                                <div className="flex items-end justify-end md:items-center">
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
                            onClick={() => setLines([...lines, emptyLine()])}
                        >
                            <Plus className="size-4" /> Aur maal daalein
                        </Button>
                    </div>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="sr-memo">
                            Note{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="sr-memo"
                            className="h-11 md:h-9"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            placeholder="Maslan: maal kharab nikla"
                        />
                    </div>
                    <div className="flex flex-col items-end gap-1.5 text-sm">
                        <div className="flex w-full max-w-72 justify-between">
                            <span className="text-muted-foreground">Raqam</span>
                            <span className="font-mono tabular-nums">
                                {money(subtotal)}
                            </span>
                        </div>
                        <div className="flex w-full max-w-72 items-center justify-between gap-3">
                            <Label
                                htmlFor="sr-tax"
                                className="text-muted-foreground font-normal"
                            >
                                Tax <span className="text-xs">(agar ho)</span>
                            </Label>
                            <Input
                                id="sr-tax"
                                inputMode="decimal"
                                value={form.data.tax_amount}
                                onChange={(e) =>
                                    form.setData('tax_amount', e.target.value)
                                }
                                className="h-11 w-32 text-right font-mono md:h-8"
                                placeholder="0.00"
                            />
                        </div>
                        <div className="flex w-full max-w-72 justify-between border-t pt-1.5 text-base font-semibold">
                            <span>Kul Wapsi</span>
                            <span className="font-mono tabular-nums">
                                {money(subtotal + tax)}
                            </span>
                        </div>
                    </div>
                </div>
                <p className="text-muted-foreground pb-6 text-xs">
                    Pakka karne par: maal chune hue godown mein wapas aa jayega,
                    aur gahak ka udhaar itna kam ho jayega.
                </p>
            </form>
        </>
    );
}
