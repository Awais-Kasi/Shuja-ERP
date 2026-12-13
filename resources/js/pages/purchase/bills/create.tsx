import { Head, router, useForm } from '@inertiajs/react';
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

type PrefillLine = {
    item_id: number;
    item_label: string;
    quantity: number;
    rate: number;
};
type Prefill = {
    goods_receipt_id: number;
    receipt_number: string | null;
    supplier_id: number;
    supplier_name: string | null;
    lines: PrefillLine[];
};
type Line = {
    item_id: string;
    item_label: string;
    quantity: string;
    rate: string;
};

export default function CreateBill({
    suppliers,
    unbilledReceipts,
    prefill,
    today,
}: {
    suppliers: { id: number; code: string; name: string }[];
    unbilledReceipts: { id: number; label: string }[];
    prefill: Prefill | null;
    today: string;
}) {
    const form = useForm<{
        supplier_id: string;
        goods_receipt_id: string;
        bill_date: string;
        due_date: string;
        supplier_invoice_no: string;
        tax_amount: string;
        memo: string;
        lines: Line[];
    }>({
        supplier_id: prefill ? String(prefill.supplier_id) : '',
        goods_receipt_id: prefill ? String(prefill.goods_receipt_id) : '',
        bill_date: today,
        due_date: '',
        supplier_invoice_no: '',
        tax_amount: '',
        memo: '',
        lines: prefill
            ? prefill.lines.map((l) => ({
                  item_id: String(l.item_id),
                  item_label: l.item_label,
                  quantity: String(l.quantity),
                  rate: String(l.rate),
              }))
            : [],
    });

    const lines = form.data.lines;
    const update = (i: number, f: keyof Line, v: string) =>
        form.setData(
            'lines',
            lines.map((l, idx) => (idx === i ? { ...l, [f]: v } : l)),
        );
    const subtotal = lines.reduce(
        (s, l) => s + (parseFloat(l.quantity) || 0) * (parseFloat(l.rate) || 0),
        0,
    );
    const tax = parseFloat(form.data.tax_amount) || 0;
    // Every message from the server (posting problems and field checks alike).
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            lines: data.lines.map((l) => ({
                item_id: l.item_id,
                quantity: l.quantity,
                rate: l.rate,
            })),
        }));
        form.post('/purchase/bills');
    };

    if (!prefill) {
        return (
            <>
                <Head title="Naya Kharidari Bill" />
                <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Kharidari Bill
                    </h1>
                    <div className="grid max-w-md gap-1.5">
                        <Label>Jis rasid ka bill banana hai woh chunein</Label>
                        <Select
                            onValueChange={(v) =>
                                router.get('/purchase/bills/create', {
                                    goods_receipt_id: v,
                                })
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Maal ki rasid chunein" />
                            </SelectTrigger>
                            <SelectContent>
                                {unbilledReceipts.length === 0 && (
                                    <div className="text-muted-foreground px-2 py-4 text-center text-sm">
                                        Koi bina-bill rasid nahi.
                                    </div>
                                )}
                                {unbilledReceipts.map((r) => (
                                    <SelectItem key={r.id} value={String(r.id)}>
                                        {r.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <p className="text-muted-foreground mt-1 text-xs">
                            Bill banne se maal ka hisaab pakka ho jayega aur
                            supplier ka dena (udhaar) darj ho jayega.
                        </p>
                    </div>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Naya Kharidari Bill" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Kharidari Bill
                    </h1>
                    <Button type="submit" disabled={form.processing}>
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

                <p className="text-muted-foreground text-sm">
                    Maal-aamad{' '}
                    <span className="text-foreground font-mono">
                        {prefill.receipt_number}
                    </span>{' '}
                    ka bill. Tadaad wohi rahegi jo aayi thi — supplier ka rate
                    mukhtalif ho to sirf Rate badlein.
                </p>

                <div className="grid gap-4 sm:grid-cols-4">
                    <div className="grid gap-1.5">
                        <Label>Supplier</Label>
                        {/* The bill belongs to the receipt's supplier — not changeable here. */}
                        <div className="bg-muted/40 flex h-9 items-center rounded-md border px-3 text-sm">
                            {prefill.supplier_name ??
                                suppliers.find(
                                    (s) => s.id === prefill.supplier_id,
                                )?.name ??
                                '—'}
                        </div>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="inv">Supplier ka Bill No.</Label>
                        <Input
                            id="inv"
                            value={form.data.supplier_invoice_no}
                            onChange={(e) =>
                                form.setData(
                                    'supplier_invoice_no',
                                    e.target.value,
                                )
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="bd">Bill ki Tareekh</Label>
                        <Input
                            id="bd"
                            type="date"
                            value={form.data.bill_date}
                            onChange={(e) =>
                                form.setData('bill_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="dd">
                            Paisa Dene ki Tareekh{' '}
                            <span className="text-muted-foreground font-normal">
                                (khaali = supplier ke udhaar ke din)
                            </span>
                        </Label>
                        <Input
                            id="dd"
                            type="date"
                            value={form.data.due_date}
                            onChange={(e) =>
                                form.setData('due_date', e.target.value)
                            }
                        />
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th>Maal</th>
                                <th className="w-32 text-right">Tadaad</th>
                                <th className="w-32 text-right">Rate</th>
                                <th className="w-36 text-right">Raqam</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lines.map((line, i) => (
                                <tr
                                    key={i}
                                    className="align-top [&>td]:px-3 [&>td]:py-1.5"
                                >
                                    <td className="pt-3">{line.item_label}</td>
                                    <td className="pt-3 text-right font-mono tabular-nums">
                                        {/* Same as the receipt — less maal is a Wapsi, not a smaller bill. */}
                                        {line.quantity}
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
                                        />
                                    </td>
                                    <td className="text-muted-foreground pt-3 text-right font-mono tabular-nums">
                                        {money(
                                            (parseFloat(line.quantity) || 0) *
                                                (parseFloat(line.rate) || 0),
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="flex flex-col items-end gap-2">
                    <div className="flex w-72 items-center justify-between text-sm">
                        <span className="text-muted-foreground">
                            Maal ki Qeemat
                        </span>
                        <span className="font-mono tabular-nums">
                            {money(subtotal)}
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
                        </span>
                    </div>
                </div>
            </form>
        </>
    );
}
