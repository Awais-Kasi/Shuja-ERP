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

type Option = { id: number; code: string; name: string };
type Line = { item_id: string; quantity: string; description: string };
const emptyLine = (): Line => ({ item_id: '', quantity: '', description: '' });

export default function CreateDispatch({
    sources,
    consignmentWarehouses,
    agents,
    items,
    today,
}: {
    sources: Option[];
    consignmentWarehouses: Option[];
    agents: Option[];
    items: Option[];
    today: string;
}) {
    const form = useForm<{
        from_warehouse_id: string;
        to_warehouse_id: string;
        agent_customer_id: string;
        commission_percent: string;
        via_transit: boolean;
        dispatch_date: string;
        memo: string;
        lines: Line[];
    }>({
        from_warehouse_id: '',
        to_warehouse_id: '',
        agent_customer_id: '',
        commission_percent: '',
        via_transit: false,
        dispatch_date: today,
        memo: '',
        lines: [emptyLine()],
    });
    const lines = form.data.lines;
    const setLines = (n: Line[]) => form.setData('lines', n);
    const update = (i: number, f: keyof Line, v: string) =>
        setLines(lines.map((l, idx) => (idx === i ? { ...l, [f]: v } : l)));
    // Every problem at once — line errors (lines.0.quantity …) have no field of their own.
    const errors = Object.values(form.errors).filter(Boolean) as string[];
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/consignment/dispatches');
    };

    return (
        <>
            <Head title="Naya Dispatch (Maal Rawangi)" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Naya Dispatch (Maal Rawangi)
                    </h1>
                    <Button type="submit" disabled={form.processing}>
                        {form.data.via_transit
                            ? 'Transit mein bhejein'
                            : 'Dispatch Pakka Karein'}
                    </Button>
                </div>
                {errors.length > 0 && (
                    <AlertError title="Yeh theek karein" errors={errors} />
                )}
                <div className="grid gap-4 sm:grid-cols-4">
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
                                {sources.map((w) => (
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
                        <Label>Consignment godown</Label>
                        <Select
                            value={form.data.to_warehouse_id}
                            onValueChange={(v) =>
                                form.setData('to_warehouse_id', v)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue placeholder="Kis consignment godown mein" />
                            </SelectTrigger>
                            <SelectContent>
                                {consignmentWarehouses.map((w) => (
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
                        <Label>Agent (Gahak)</Label>
                        <Select
                            value={form.data.agent_customer_id}
                            onValueChange={(v) =>
                                form.setData('agent_customer_id', v)
                            }
                        >
                            <SelectTrigger
                                aria-invalid={!!form.errors.agent_customer_id}
                            >
                                <SelectValue placeholder="Agent chunein" />
                            </SelectTrigger>
                            <SelectContent>
                                {agents.map((a) => (
                                    <SelectItem key={a.id} value={String(a.id)}>
                                        {a.code} — {a.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.agent_customer_id && (
                            <p className="text-destructive text-xs">
                                {form.errors.agent_customer_id}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="d">Dispatch ki Tareekh</Label>
                        <Input
                            id="d"
                            type="date"
                            value={form.data.dispatch_date}
                            onChange={(e) =>
                                form.setData('dispatch_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="comm">Agent Commission</Label>
                        <div className="relative">
                            <Input
                                id="comm"
                                inputMode="decimal"
                                value={form.data.commission_percent}
                                onChange={(e) =>
                                    form.setData(
                                        'commission_percent',
                                        e.target.value,
                                    )
                                }
                                className="pr-8 text-right font-mono"
                                placeholder="0"
                            />
                            <span className="text-muted-foreground pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-sm">
                                %
                            </span>
                        </div>
                        {form.errors.commission_percent && (
                            <p className="text-destructive text-xs">
                                {form.errors.commission_percent}
                            </p>
                        )}
                    </div>
                </div>

                <label className="bg-muted/20 flex w-fit cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2 text-sm">
                    <Checkbox
                        checked={form.data.via_transit}
                        onCheckedChange={(v) =>
                            form.setData('via_transit', v === true)
                        }
                    />
                    <span>
                        Via{' '}
                        <span className="font-medium">Goods in Transit</span>{' '}
                        bhejein — pohanchne par receive karein, tabhi settle ho
                        sakega
                    </span>
                </label>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[560px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-3 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-[45%]">Maal</th>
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
                    Pakka karne par maal lagat (cost) par consignment jagah par
                    chala jata hai (Dr Inventory on Consignment / Cr source
                    inventory). Jab tak hisaab (settlement) na ho, koi bikri
                    darj nahi hoti.
                </p>
            </form>
        </>
    );
}
