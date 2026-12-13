import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

type Option = { id: number; code: string; name: string };
type BillLine = {
    id: number;
    item_id: number;
    remaining: number;
    rate: number;
};
type Bill = {
    id: number;
    supplier_id: number;
    number: string;
    warehouse_id: number | null;
    /** Rupee bill: its lines come off the Khata at the bill's own price. */
    priced?: boolean;
    lines: BillLine[];
};
type Line = {
    item_id: string;
    purchase_bill_line_id: number | null;
    quantity: string;
};

const emptyLine = (): Line => ({
    item_id: '',
    purchase_bill_line_id: null,
    quantity: '',
});

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 md:h-9';

/** Same columns for the line header and every line (from md up; a small card on phone). */
const lineCols = 'md:grid-cols-[minmax(0,1fr)_8rem_2.25rem]';

export default function CreatePurchaseReturn({
    suppliers,
    warehouses,
    items,
    bills,
    today,
}: {
    suppliers: Option[];
    warehouses: Option[];
    items: Option[];
    bills: Bill[];
    today: string;
}) {
    const [lines, setLines] = useState<Line[]>([emptyLine()]);
    const form = useForm({
        supplier_id: '',
        purchase_bill_id: '',
        warehouse_id: warehouses.length === 1 ? String(warehouses[0].id) : '',
        return_date: today,
        tax_amount: '',
        memo: '',
    });

    const supplierBills = useMemo(
        () =>
            bills.filter(
                (b) => String(b.supplier_id) === form.data.supplier_id,
            ),
        [bills, form.data.supplier_id],
    );

    const setSupplier = (v: string) => {
        form.setData((d) => ({ ...d, supplier_id: v, purchase_bill_id: '' }));
        setLines([emptyLine()]);
    };
    const loadBill = (v: string) => {
        const bill = bills.find((b) => String(b.id) === v);
        form.setData((d) => ({
            ...d,
            purchase_bill_id: v,
            warehouse_id: bill?.warehouse_id
                ? String(bill.warehouse_id)
                : d.warehouse_id,
        }));
        setLines(
            bill
                ? bill.lines.map((l) => ({
                      item_id: String(l.item_id),
                      purchase_bill_line_id: l.id,
                      quantity: String(l.remaining),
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

    const errors = Object.values(form.errors).filter(Boolean) as string[];

    // What comes off the supplier's Khata: bill price × tadaad for bill lines.
    // Without a bill the goods go back at their stock cost (known after saving).
    const chosenBill = bills.find(
        (b) => String(b.id) === form.data.purchase_bill_id,
    );
    const billLineRate = (id: number | null) =>
        chosenBill?.lines.find((l) => l.id === id)?.rate ?? 0;
    const priced = !!chosenBill?.priced;
    const goodsValue = priced
        ? lines.reduce(
              (s, l) =>
                  s +
                  (parseFloat(l.quantity) || 0) *
                      billLineRate(l.purchase_bill_line_id),
              0,
          )
        : 0;
    const returnTax = parseFloat(form.data.tax_amount) || 0;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            lines: lines
                .filter((l) => l.item_id && (parseFloat(l.quantity) || 0) > 0)
                .map((l) => ({
                    item_id: Number(l.item_id),
                    purchase_bill_line_id: l.purchase_bill_line_id,
                    quantity: parseFloat(l.quantity) || 0,
                })),
        }));
        form.post('/purchase/returns');
    };

    return (
        <>
            <Head title="Supplier ko Nayi Wapsi" />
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
                        <Link href="/purchase/returns">
                            <ArrowLeft className="size-4" /> Wapas
                        </Link>
                    </Button>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Supplier ko Nayi Wapsi
                            </h1>
                            <p className="text-muted-foreground text-sm">
                                Jo maal supplier ko wapas kiya, woh yahan
                                likhein.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            className="h-11 w-full sm:w-auto md:h-9"
                            disabled={
                                form.processing ||
                                !form.data.supplier_id ||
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
                        <Label htmlFor="pr-supplier">Supplier</Label>
                        <select
                            id="pr-supplier"
                            className={selectClass}
                            value={form.data.supplier_id}
                            onChange={(e) => setSupplier(e.target.value)}
                        >
                            <option value="">— Supplier chunein —</option>
                            {suppliers.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="pr-bill">
                            Kis bill ki wapsi?{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <select
                            id="pr-bill"
                            className={selectClass}
                            value={form.data.purchase_bill_id}
                            onChange={(e) => loadBill(e.target.value)}
                            disabled={!form.data.supplier_id}
                        >
                            <option value="">— Bina bill ke —</option>
                            {supplierBills.map((b) => (
                                <option key={b.id} value={b.id}>
                                    {b.number}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="pr-warehouse">
                            Kis godown se nikla
                        </Label>
                        <select
                            id="pr-warehouse"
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
                        <Label htmlFor="pr-date">Tareekh</Label>
                        <Input
                            id="pr-date"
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
                        <span />
                    </div>
                    <div className="divide-y">
                        {lines.map((line, i) => (
                            <div
                                key={i}
                                className={`grid grid-cols-[minmax(0,1fr)_auto] gap-2 p-3 text-sm md:items-center md:gap-3 md:py-2 ${lineCols}`}
                            >
                                <div className="col-span-2 flex flex-col gap-1 md:col-span-1">
                                    <span className="text-muted-foreground text-xs md:hidden">
                                        Maal
                                    </span>
                                    {/* A bill line keeps that bill's maal. */}
                                    <select
                                        className={selectClass}
                                        value={line.item_id}
                                        onChange={(e) =>
                                            update(i, 'item_id', e.target.value)
                                        }
                                        disabled={
                                            line.purchase_bill_line_id !== null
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
                    {/* With a bill chosen only its own lines go back; other maal is a separate "bina bill" return. */}
                    {!form.data.purchase_bill_id && (
                        <div className="border-t p-3">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-11 gap-1.5 md:h-8"
                                onClick={() =>
                                    setLines([...lines, emptyLine()])
                                }
                            >
                                <Plus className="size-4" /> Aur maal daalein
                            </Button>
                        </div>
                    )}
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="pr-memo">
                            Note{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="pr-memo"
                            className="h-11 md:h-9"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            placeholder="Maslan: maal ghalat aaya tha"
                        />
                    </div>
                    <div className="flex flex-col items-end gap-1.5 text-sm">
                        <div className="flex w-full max-w-72 items-center justify-between gap-3">
                            <Label
                                htmlFor="pr-tax"
                                className="text-muted-foreground font-normal"
                            >
                                Tax jo wapas lena hai{' '}
                                <span className="text-xs">(agar ho)</span>
                            </Label>
                            <Input
                                id="pr-tax"
                                inputMode="decimal"
                                value={form.data.tax_amount}
                                onChange={(e) =>
                                    form.setData('tax_amount', e.target.value)
                                }
                                className="h-11 w-32 text-right font-mono md:h-8"
                                placeholder="0.00"
                            />
                        </div>
                    </div>
                </div>
                <div className="flex flex-col items-end gap-1 text-sm">
                    {priced ? (
                        <div className="flex w-full max-w-72 items-center justify-between border-t pt-2 font-semibold">
                            <span>Supplier ka dena itna kam hoga</span>
                            <span className="font-mono tabular-nums">
                                Rs {money(goodsValue + returnTax)}
                            </span>
                        </div>
                    ) : (
                        <p className="text-muted-foreground max-w-md text-right text-xs">
                            {form.data.purchase_bill_id
                                ? 'Yeh bill dusri currency mein hai — maal stock ki keemat par wapas hoga.'
                                : 'Bina bill ke: maal apni stock ki keemat par wapas hoga — raqam save karne ke baad dikhegi.'}
                            {returnTax > 0 &&
                                ` Is ke ilawa tax Rs ${money(returnTax)}.`}
                        </p>
                    )}
                </div>
                <p className="text-muted-foreground pb-6 text-xs">
                    Pakka karne par: maal chune hue godown se nikal jayega, aur
                    supplier ko dena (udhaar) itna kam ho jayega.
                </p>
            </form>
        </>
    );
}
