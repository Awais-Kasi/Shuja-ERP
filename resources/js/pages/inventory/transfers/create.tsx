import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent } from 'react';
import AlertError from '@/components/alert-error';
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

type Item = { id: number; code: string; name: string };
type Warehouse = { id: number; code: string; name: string };
type Line = { item_id: string; quantity: string; description: string };

const emptyLine = (): Line => ({ item_id: '', quantity: '', description: '' });

export default function CreateTransfer({
    items,
    warehouses,
    today,
}: {
    items: Item[];
    warehouses: Warehouse[];
    today: string;
}) {
    const form = useForm<{
        transfer_date: string;
        from_warehouse_id: string;
        to_warehouse_id: string;
        memo: string;
        lines: Line[];
    }>({
        transfer_date: today,
        from_warehouse_id: '',
        to_warehouse_id: '',
        memo: '',
        lines: [emptyLine()],
    });

    const lines = form.data.lines;
    const setLines = (n: Line[]) => form.setData('lines', n);
    const update = (i: number, field: keyof Line, value: string) =>
        setLines(
            lines.map((l, idx) => (idx === i ? { ...l, [field]: value } : l)),
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/inventory/transfers');
    };

    // Every problem at once — line errors (lines.0.quantity …) have no field of their own.
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    return (
        <>
            <Head title="Naya Maal Transfer" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Maal Transfer
                    </h1>
                    <Button type="submit" disabled={form.processing}>
                        Transfer Pakka Karein
                    </Button>
                </div>

                {errors.length > 0 && (
                    <AlertError title="Yeh theek karein" errors={errors} />
                )}

                <div className="grid gap-4 sm:grid-cols-4">
                    <div className="grid gap-1.5">
                        <Label htmlFor="date">Tareekh</Label>
                        <Input
                            id="date"
                            type="date"
                            value={form.data.transfer_date}
                            onChange={(e) =>
                                form.setData('transfer_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>Kahan se</Label>
                        <Select
                            value={form.data.from_warehouse_id}
                            onValueChange={(v) =>
                                form.setData('from_warehouse_id', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Kis godown se" />
                            </SelectTrigger>
                            <SelectContent>
                                {warehouses.map((w) => (
                                    <SelectItem key={w.id} value={String(w.id)}>
                                        {w.code} — {w.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.from_warehouse_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.from_warehouse_id}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label>Kahan</Label>
                        <Select
                            value={form.data.to_warehouse_id}
                            onValueChange={(v) =>
                                form.setData('to_warehouse_id', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Kis godown mein" />
                            </SelectTrigger>
                            <SelectContent>
                                {warehouses.map((w) => (
                                    <SelectItem key={w.id} value={String(w.id)}>
                                        {w.code} — {w.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.to_warehouse_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.to_warehouse_id}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="memo">Tafseel</Label>
                        <Input
                            id="memo"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            placeholder="Optional"
                        />
                    </div>
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[560px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-[40%]">Maal</th>
                                <th className="w-40 text-right">Tadaad</th>
                                <th>Tafseel</th>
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
                                            value={line.item_id}
                                            onValueChange={(v) =>
                                                update(i, 'item_id', v)
                                            }
                                        >
                                            <SelectTrigger className="w-full">
                                                <SelectValue placeholder="Maal chunein" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {items.map((it) => (
                                                    <SelectItem
                                                        key={it.id}
                                                        value={String(it.id)}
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
                                        <Plus className="size-4" /> Aur Maal
                                    </Button>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Maal ek godown se doosre godown mein chala jayega (maujooda
                    rate par).
                </p>
            </form>
        </>
    );
}
