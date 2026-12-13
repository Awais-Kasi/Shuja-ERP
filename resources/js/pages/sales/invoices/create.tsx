import { Head, router, useForm } from '@inertiajs/react';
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
import { useAppMode } from '@/hooks/use-app-mode';
import { money } from '@/lib/format';

type Option = { id: number; code: string; name: string };
/** A maal, with its saved sale price (filled in when picked). */
type ItemOption = Option & { rate?: number };
type PrefillLine = {
    sales_order_line_id: number;
    item_id: number;
    item_label: string;
    quantity: number;
    rate: number;
};
type Prefill = {
    sales_order_id: number;
    number: string;
    customer_id: number;
    warehouse_id: number | null;
    lines: PrefillLine[];
};
type Line = {
    item_id: string;
    sales_order_line_id: string;
    quantity: string;
    rate: string;
    description: string;
};

const emptyLine = (): Line => ({
    item_id: '',
    sales_order_line_id: '',
    quantity: '',
    rate: '',
    description: '',
});

export default function CreateInvoice({
    customers,
    warehouses,
    items,
    openOrders,
    prefill,
    today,
    baseCurrency,
    currencies,
    rates,
}: {
    customers: Option[];
    warehouses: Option[];
    items: ItemOption[];
    openOrders: { id: number; label: string }[];
    prefill: Prefill | null;
    today: string;
    baseCurrency: string;
    currencies: string[];
    rates: Record<string, number>;
}) {
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const form = useForm<{
        customer_id: string;
        warehouse_id: string;
        sales_order_id: string;
        invoice_date: string;
        due_date: string;
        currency: string;
        fx_rate: string;
        tax_amount: string;
        memo: string;
        lines: Line[];
    }>({
        customer_id: prefill ? String(prefill.customer_id) : '',
        warehouse_id: prefill?.warehouse_id ? String(prefill.warehouse_id) : '',
        sales_order_id: prefill ? String(prefill.sales_order_id) : '',
        invoice_date: today,
        due_date: '',
        currency: baseCurrency,
        fx_rate: '1',
        tax_amount: '',
        memo: '',
        lines: prefill
            ? prefill.lines.map((l) => ({
                  item_id: String(l.item_id),
                  sales_order_line_id: String(l.sales_order_line_id),
                  quantity: String(l.quantity),
                  rate: String(l.rate),
                  description: '',
              }))
            : [emptyLine()],
    });

    const lines = form.data.lines;
    const setLines = (n: Line[]) => form.setData('lines', n);
    const update = (i: number, f: keyof Line, v: string) =>
        setLines(lines.map((l, idx) => (idx === i ? { ...l, [f]: v } : l)));
    const subtotal = lines.reduce(
        (s, l) => s + (parseFloat(l.quantity) || 0) * (parseFloat(l.rate) || 0),
        0,
    );
    const tax = parseFloat(form.data.tax_amount) || 0;
    // Every message from the server, so nothing fails silently (line errors
    // such as "lines.0.quantity" have no field of their own on screen).
    const errors = [
        ...new Set(Object.values(form.errors).filter(Boolean) as string[]),
    ];
    // Picking a maal fills its saved sale price when the rate is still empty.
    const pickItem = (i: number, id: string) => {
        const saved = items.find((it) => String(it.id) === id)?.rate ?? 0;
        setLines(
            lines.map((l, idx) =>
                idx === i
                    ? {
                          ...l,
                          item_id: id,
                          rate:
                              l.rate.trim() === '' && saved > 0
                                  ? String(saved)
                                  : l.rate,
                      }
                    : l,
            ),
        );
    };

    // A one-currency business never sees the currency picker or "PKR" noise —
    // and neither does Simple mode: there the bill is always in the base
    // currency at rate 1.
    const multiCurrency = !simple && currencies.length > 1;
    const currency = multiCurrency ? form.data.currency : baseCurrency;
    const curSuffix = multiCurrency ? ` ${currency}` : '';
    const isForeign = currency !== baseCurrency;
    const fxRate = parseFloat(form.data.fx_rate) || 0;
    const pickCurrency = (c: string) => {
        form.setData('currency', c);
        form.setData(
            'fx_rate',
            c === baseCurrency ? '1' : String(rates[c] ?? ''),
        );
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            // No currency fields on screen (Simple mode) = base currency, rate 1.
            ...(multiCurrency ? {} : { currency: baseCurrency, fx_rate: '1' }),
            lines: data.lines.map((l) => ({
                ...l,
                sales_order_line_id: l.sales_order_line_id || null,
            })),
        }));
        form.post('/sales/invoices');
    };

    return (
        <>
            <Head title="Naya Bikri Bill" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Bikri Bill
                    </h1>
                    <Button
                        type="submit"
                        disabled={form.processing}
                        className="h-11 md:h-9"
                    >
                        Bill Pakka Karein
                    </Button>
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
                {prefill && (
                    <p className="text-muted-foreground text-sm">
                        Is bikri order ka bill:{' '}
                        <span className="text-foreground font-mono">
                            {prefill.number}
                        </span>
                        .
                    </p>
                )}
                {!prefill && openOrders.length > 0 && (
                    <div className="grid gap-1.5 sm:max-w-md">
                        <Label className="text-xs">
                            Kisi bikri order ka bill banayein
                        </Label>
                        <Select
                            onValueChange={(v) =>
                                router.get('/sales/invoices/create', {
                                    sales_order_id: v,
                                })
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Bikri order chunein (zaroori nahi)" />
                            </SelectTrigger>
                            <SelectContent>
                                {openOrders.map((o) => (
                                    <SelectItem key={o.id} value={String(o.id)}>
                                        {o.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                )}

                <div className="grid gap-4 sm:grid-cols-4">
                    <div className="grid gap-1.5">
                        <Label>Gahak</Label>
                        <Select
                            value={form.data.customer_id}
                            onValueChange={(v) =>
                                form.setData('customer_id', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Chunein" />
                            </SelectTrigger>
                            <SelectContent>
                                {customers.map((s) => (
                                    <SelectItem key={s.id} value={String(s.id)}>
                                        {s.code} — {s.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.customer_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.customer_id}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label>Kis Godown se</Label>
                        <Select
                            value={form.data.warehouse_id}
                            onValueChange={(v) =>
                                form.setData('warehouse_id', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Chunein" />
                            </SelectTrigger>
                            <SelectContent>
                                {warehouses.map((w) => (
                                    <SelectItem key={w.id} value={String(w.id)}>
                                        {w.code} — {w.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.warehouse_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.warehouse_id}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="d">Bill ki Tareekh</Label>
                        <Input
                            id="d"
                            type="date"
                            value={form.data.invoice_date}
                            onChange={(e) =>
                                form.setData('invoice_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="dd">Paisa Dene ki Tareekh</Label>
                        <Input
                            id="dd"
                            type="date"
                            value={form.data.due_date}
                            onChange={(e) =>
                                form.setData('due_date', e.target.value)
                            }
                        />
                    </div>
                    {multiCurrency && (
                        <div className="grid gap-1.5">
                            <Label>Currency</Label>
                            <Select
                                value={form.data.currency}
                                onValueChange={pickCurrency}
                            >
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {currencies.map((c) => (
                                        <SelectItem key={c} value={c}>
                                            {c}
                                            {c === baseCurrency
                                                ? ' · base'
                                                : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}
                    {multiCurrency && isForeign && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="fx">Rate → {baseCurrency}</Label>
                            <Input
                                id="fx"
                                inputMode="decimal"
                                className="text-right font-mono tabular-nums"
                                value={form.data.fx_rate}
                                onChange={(e) =>
                                    form.setData('fx_rate', e.target.value)
                                }
                                placeholder="0.0000"
                            />
                            {form.errors.fx_rate && (
                                <p className="text-destructive text-xs">
                                    {form.errors.fx_rate}
                                </p>
                            )}
                        </div>
                    )}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[720px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-[40%]">Maal</th>
                                <th className="w-32 text-right">Tadaad</th>
                                <th className="w-32 text-right">Rate</th>
                                <th className="w-36 text-right">Raqam</th>
                                <th className="w-10"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lines.map((line, i) => {
                                const amt =
                                    (parseFloat(line.quantity) || 0) *
                                    (parseFloat(line.rate) || 0);
                                return (
                                    <tr
                                        key={i}
                                        className="align-top [&>td]:px-3 [&>td]:py-1.5"
                                    >
                                        <td>
                                            <Select
                                                value={line.item_id}
                                                onValueChange={(v) =>
                                                    pickItem(i, v)
                                                }
                                                // An order line keeps the order's maal.
                                                disabled={
                                                    line.sales_order_line_id !==
                                                    ''
                                                }
                                            >
                                                <SelectTrigger className="w-full">
                                                    <SelectValue placeholder="Maal chunein" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {items.map((it) => (
                                                        <SelectItem
                                                            key={it.id}
                                                            value={String(
                                                                it.id,
                                                            )}
                                                        >
                                                            <span className="font-mono text-xs">
                                                                {it.code}
                                                            </span>{' '}
                                                            {it.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </td>
                                        <td>
                                            <Input
                                                inputMode="decimal"
                                                className="text-right font-mono tabular-nums"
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
                                        </td>
                                        <td>
                                            <Input
                                                inputMode="decimal"
                                                className="text-right font-mono tabular-nums"
                                                value={line.rate}
                                                onChange={(e) =>
                                                    update(
                                                        i,
                                                        'rate',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="0.00"
                                            />
                                        </td>
                                        <td className="text-muted-foreground pt-3 text-right font-mono tabular-nums">
                                            {money(amt)}
                                        </td>
                                        <td className="text-center">
                                            {lines.length > 1 && (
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
                                );
                            })}
                        </tbody>
                        <tfoot className="border-t">
                            <tr>
                                <td colSpan={5} className="px-3 py-2.5">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setLines([...lines, emptyLine()])
                                        }
                                    >
                                        <Plus className="size-4" /> Aur Maal
                                    </Button>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div className="flex flex-col items-end gap-2">
                    <div className="flex w-72 items-center justify-between text-sm">
                        <span className="text-muted-foreground">Raqam</span>
                        <span className="font-mono tabular-nums">
                            {money(subtotal)}
                            {curSuffix}
                        </span>
                    </div>
                    <div className="flex w-72 items-center justify-between gap-3 text-sm">
                        <span className="text-muted-foreground">Tax</span>
                        <Input
                            inputMode="decimal"
                            className="h-8 w-32 text-right font-mono tabular-nums"
                            value={form.data.tax_amount}
                            onChange={(e) =>
                                form.setData('tax_amount', e.target.value)
                            }
                            placeholder="0.00"
                        />
                    </div>
                    <div className="flex w-72 items-center justify-between border-t pt-2 text-base font-semibold">
                        <span>Kul</span>
                        <span className="font-mono tabular-nums">
                            {money(subtotal + tax)}
                            {curSuffix}
                        </span>
                    </div>
                    {multiCurrency && isForeign && fxRate > 0 && (
                        <div className="text-muted-foreground flex w-72 items-center justify-between text-xs">
                            <span>≈ {baseCurrency} mein</span>
                            <span className="font-mono tabular-nums">
                                {money((subtotal + tax) * fxRate)}
                            </span>
                        </div>
                    )}
                </div>
                <p className="text-muted-foreground text-xs">
                    Pakka karne par: maal godown se nikal jayega, aur bikri, tax
                    aur gahak ka udhaar sab khud darj ho jayega
                    {multiCurrency && isForeign
                        ? ` (${form.data.currency} mein, rate ${form.data.fx_rate})`
                        : ''}
                    .
                </p>
            </form>
        </>
    );
}
