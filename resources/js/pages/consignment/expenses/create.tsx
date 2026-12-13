import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent } from 'react';
import AlertError from '@/components/alert-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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

type Dispatch = {
    id: number;
    number: string;
    warehouse: string;
    warehouse_id: number;
    items: string[];
};
type Account = { id: number; label: string; control_type: string | null };
type Supplier = { id: number; code: string; name: string };
type Line = { expense_type: string; amount: string; capitalise: boolean };
const emptyLine = (): Line => ({
    expense_type: 'freight',
    amount: '',
    capitalise: true,
});
const TYPES = ['freight', 'transport', 'loading', 'labour', 'other'];

export default function CreateExpense({
    dispatch,
    accounts,
    suppliers,
    today,
}: {
    dispatch: Dispatch;
    accounts: Account[];
    suppliers: Supplier[];
    today: string;
}) {
    const form = useForm<{
        consignment_dispatch_id: number;
        warehouse_id: number;
        credit_account_id: string;
        supplier_id: string;
        expense_date: string;
        allocation_basis: string;
        memo: string;
        lines: Line[];
    }>({
        consignment_dispatch_id: dispatch.id,
        warehouse_id: dispatch.warehouse_id,
        credit_account_id: '',
        supplier_id: '',
        expense_date: today,
        allocation_basis: 'value',
        memo: '',
        lines: [emptyLine()],
    });
    // Owed to the carrier (Supplier ka udhaar) → whose khata it lands in.
    const onCredit =
        accounts.find((a) => String(a.id) === form.data.credit_account_id)
            ?.control_type === 'ap';
    const lines = form.data.lines;
    const setLines = (n: Line[]) => form.setData('lines', n);
    const update = (i: number, f: keyof Line, v: string | boolean) =>
        setLines(lines.map((l, idx) => (idx === i ? { ...l, [f]: v } : l)));
    const capTotal = lines
        .filter((l) => l.capitalise)
        .reduce((s, l) => s + (parseFloat(l.amount) || 0), 0);
    const total = lines.reduce((s, l) => s + (parseFloat(l.amount) || 0), 0);
    // Every problem at once — line errors (lines.0.amount …) have no field of their own.
    const errors = Object.values(form.errors).filter(Boolean) as string[];
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/consignment/expenses');
    };

    return (
        <>
            <Head title="Naya Consignment Kharcha" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Naya Consignment Kharcha
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            Dispatch{' '}
                            <span className="font-mono">{dispatch.number}</span>{' '}
                            · {dispatch.warehouse} ke maal mein shamil
                        </p>
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        Kharcha Pakka Karein
                    </Button>
                </div>
                {errors.length > 0 && (
                    <AlertError title="Yeh theek karein" errors={errors} />
                )}
                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="grid gap-1.5">
                        <Label>Kahan se / Credit</Label>
                        <Select
                            value={form.data.credit_account_id}
                            onValueChange={(v) =>
                                form.setData((d) => ({
                                    ...d,
                                    credit_account_id: v,
                                    supplier_id:
                                        accounts.find((a) => String(a.id) === v)
                                            ?.control_type === 'ap'
                                            ? d.supplier_id
                                            : '',
                                }))
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Naqdi / Bank / Supplier ka udhaar" />
                            </SelectTrigger>
                            <SelectContent>
                                {accounts.map((a) => (
                                    <SelectItem key={a.id} value={String(a.id)}>
                                        {a.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.credit_account_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.credit_account_id}
                            </p>
                        )}
                    </div>
                    {onCredit && (
                        <div className="grid gap-1.5">
                            <Label>Kis supplier ka udhaar?</Label>
                            <Select
                                value={form.data.supplier_id}
                                onValueChange={(v) =>
                                    form.setData('supplier_id', v)
                                }
                            >
                                <SelectTrigger
                                    aria-invalid={!!form.errors.supplier_id}
                                >
                                    <SelectValue placeholder="Supplier chunein" />
                                </SelectTrigger>
                                <SelectContent>
                                    {suppliers.map((sp) => (
                                        <SelectItem
                                            key={sp.id}
                                            value={String(sp.id)}
                                        >
                                            {sp.code} — {sp.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {form.errors.supplier_id && (
                                <p className="text-destructive text-xs">
                                    {form.errors.supplier_id}
                                </p>
                            )}
                        </div>
                    )}
                    <div className="grid gap-1.5">
                        <Label>Taqseem kis hisaab se</Label>
                        <Select
                            value={form.data.allocation_basis}
                            onValueChange={(v) =>
                                form.setData('allocation_basis', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="value">
                                    Qeemat ke hisaab se
                                </SelectItem>
                                <SelectItem value="quantity">
                                    Tadaad ke hisaab se
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="d">Tareekh</Label>
                        <Input
                            id="d"
                            type="date"
                            value={form.data.expense_date}
                            onChange={(e) =>
                                form.setData('expense_date', e.target.value)
                            }
                        />
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[560px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-48">Qism</th>
                                <th className="w-40 text-right">Raqam</th>
                                <th className="w-40 text-center">
                                    Maal mein shamil?
                                </th>
                                <th className="w-10"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lines.map((line, i) => (
                                <tr
                                    key={i}
                                    className="align-middle [&>td]:px-3 [&>td]:py-1.5"
                                >
                                    <td>
                                        <Select
                                            value={line.expense_type}
                                            onValueChange={(v) =>
                                                update(i, 'expense_type', v)
                                            }
                                        >
                                            <SelectTrigger className="w-full">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {TYPES.map((t) => (
                                                    <SelectItem
                                                        key={t}
                                                        value={t}
                                                        className="capitalize"
                                                    >
                                                        {t}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </td>
                                    <td>
                                        <Input
                                            inputMode="decimal"
                                            className="text-right font-mono tabular-nums"
                                            value={line.amount}
                                            onChange={(e) =>
                                                update(
                                                    i,
                                                    'amount',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="0.00"
                                        />
                                    </td>
                                    <td className="text-center">
                                        <Checkbox
                                            checked={line.capitalise}
                                            onCheckedChange={(v) =>
                                                update(
                                                    i,
                                                    'capitalise',
                                                    Boolean(v),
                                                )
                                            }
                                        />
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
                            ))}
                        </tbody>
                        <tfoot className="border-t">
                            <tr>
                                <td colSpan={4} className="px-3 py-2.5">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setLines([...lines, emptyLine()])
                                        }
                                    >
                                        <Plus className="size-4" /> Nayi Line
                                    </Button>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div className="text-muted-foreground text-sm">
                    Maal mein shamil:{' '}
                    <span className="text-foreground font-mono">
                        {money(capTotal)}
                    </span>{' '}
                    · Kul:{' '}
                    <span className="text-foreground font-mono">
                        {money(total)}
                    </span>
                </div>
                <p className="text-muted-foreground text-xs">
                    Jo lines maal mein shamil ki jaati hain woh consignment maal
                    ki qeemat barha deti hain (har maal par taqseem ho kar);
                    baaqi lines seedha P&L mein jaati hain.
                </p>
            </form>
        </>
    );
}
