import { Head, useForm } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Package, Pencil, Plus } from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';
import { itemTypeLabel } from '@/lib/labels';

type ItemRow = {
    id: number;
    code: string;
    name: string;
    type: string;
    uom: string | null;
    valuation: string;
    account: string | null;
    sale_price: number;
    standard_cost: number;
    reorder_level: number;
    qty: number;
    value: number;
    is_active: boolean;
};

type Option = { id: number; label?: string; code?: string; name?: string };
type AccountOption = { id: number; code: string; label: string; type: string };

const TYPES = [
    'stock',
    'raw_material',
    'finished_good',
    'consumable',
    'service',
];

export default function Items({
    items,
    uoms,
    accounts,
}: {
    items: ItemRow[];
    uoms: Option[];
    accounts: AccountOption[];
    defaultValuation: string;
}) {
    const { can } = usePermissions();
    const [open, setOpen] = useState(false);
    const [advanced, setAdvanced] = useState(false);
    const [editing, setEditing] = useState<ItemRow | null>(null);
    const canManage = can('inventory.item.manage');

    const assetAccounts = accounts.filter((a) => a.type === 'asset');
    const incomeAccounts = accounts.filter((a) => a.type === 'income');
    const expenseAccounts = accounts.filter((a) => a.type === 'expense');

    // Pick the right ledger accounts automatically from the item type, so users
    // never have to understand accounting to add an item.
    const idByCode = (code: string) => {
        const a = accounts.find((x) => x.code === code);
        return a ? String(a.id) : '';
    };
    const accountDefaults = (type: string) => ({
        inventory_account_id:
            type === 'service'
                ? ''
                : idByCode(type === 'raw_material' ? '1121' : '1123'),
        income_account_id: type === 'raw_material' ? '' : idByCode('4100'),
        cogs_account_id: type === 'raw_material' ? '' : idByCode('5100'),
    });

    const form = useForm({
        code: '',
        name: '',
        type: 'stock',
        uom_id: '' as string,
        sale_price: '' as string,
        standard_cost: '' as string,
        reorder_level: '' as string,
        valuation_method: '' as string,
        ...accountDefaults('stock'),
    });
    // Sales accounts only matter for items you sell (finished goods, stock, etc.).
    const sellable = form.data.type !== 'raw_material';
    const onType = (v: string) =>
        form.setData((d) => ({ ...d, type: v, ...accountDefaults(v) }));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/inventory/items', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <>
            <Head title="Maal" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Maal
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {items.length} cheezein
                        </p>
                    </div>
                    {can('inventory.item.manage') && (
                        <Dialog open={open} onOpenChange={setOpen}>
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus className="size-4" /> Naya Maal
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <form onSubmit={submit}>
                                    <DialogHeader>
                                        <DialogTitle>Naya Maal</DialogTitle>
                                        <DialogDescription>
                                            Naya maal daalein — naam, unit aur
                                            rate.
                                        </DialogDescription>
                                    </DialogHeader>
                                    <div className="grid gap-4 py-4">
                                        <div className="grid grid-cols-3 gap-3">
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label htmlFor="code">
                                                    Code
                                                </Label>
                                                <Input
                                                    id="code"
                                                    value={form.data.code}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'code',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                                {form.errors.code && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.code}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="col-span-2 grid gap-1.5">
                                                <Label htmlFor="name">
                                                    Naam
                                                </Label>
                                                <Input
                                                    id="name"
                                                    value={form.data.name}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'name',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                                {form.errors.name && (
                                                    <p className="text-destructive text-xs">
                                                        {form.errors.name}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label>Type</Label>
                                                <Select
                                                    value={form.data.type}
                                                    onValueChange={onType}
                                                >
                                                    <SelectTrigger className="w-full">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {TYPES.map((t) => (
                                                            <SelectItem
                                                                key={t}
                                                                value={t}
                                                            >
                                                                {itemTypeLabel(
                                                                    t,
                                                                )}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label>Unit</Label>
                                                <Select
                                                    value={form.data.uom_id}
                                                    onValueChange={(v) =>
                                                        form.setData(
                                                            'uom_id',
                                                            v,
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="w-full">
                                                        <SelectValue placeholder="e.g. KG" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {uoms.map((u) => (
                                                            <SelectItem
                                                                key={u.id}
                                                                value={String(
                                                                    u.id,
                                                                )}
                                                            >
                                                                {u.code} —{' '}
                                                                {u.name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        <div className="grid grid-cols-2 gap-3">
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label htmlFor="sale_price">
                                                    Bikri Rate{' '}
                                                    <span className="text-muted-foreground font-normal">
                                                        (Sale price)
                                                    </span>
                                                </Label>
                                                <Input
                                                    id="sale_price"
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    placeholder="0"
                                                    value={form.data.sale_price}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'sale_price',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="grid min-w-0 gap-1.5">
                                                <Label htmlFor="standard_cost">
                                                    Khareed Rate{' '}
                                                    <span className="text-muted-foreground font-normal">
                                                        (Cost)
                                                    </span>
                                                </Label>
                                                <Input
                                                    id="standard_cost"
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    placeholder="0"
                                                    value={
                                                        form.data.standard_cost
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'standard_cost',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                        </div>

                                        <div className="grid gap-1.5">
                                            <Label htmlFor="reorder_level">
                                                Kam ho to batao{' '}
                                                <span className="text-muted-foreground font-normal">
                                                    (Jitna stock reh jaye to
                                                    dashboard par alert aaye)
                                                </span>
                                            </Label>
                                            <Input
                                                id="reorder_level"
                                                type="number"
                                                min="0"
                                                step="any"
                                                placeholder="0 = koi alert nahi"
                                                value={form.data.reorder_level}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'reorder_level',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>

                                        <p className="text-muted-foreground bg-muted/40 rounded-md px-3 py-2 text-xs">
                                            ✓ Bikri Rate Quick Sale mein khud
                                            bhar jata hai. Accounting
                                            (inventory, income &amp; cost
                                            accounts) Type se automatic set hoti
                                            hai — <b>Advanced</b> sirf tab
                                            kholein jab posting badalni ho.
                                        </p>

                                        <button
                                            type="button"
                                            onClick={() =>
                                                setAdvanced((a) => !a)
                                            }
                                            className="text-muted-foreground hover:text-foreground flex w-fit items-center gap-1 text-xs font-medium"
                                        >
                                            {advanced ? (
                                                <ChevronDown className="size-3.5" />
                                            ) : (
                                                <ChevronRight className="size-3.5" />
                                            )}{' '}
                                            Advanced options
                                        </button>

                                        {advanced && (
                                            <div className="bg-muted/20 grid gap-4 rounded-lg border p-3">
                                                <div className="grid grid-cols-2 gap-3">
                                                    <div className="grid min-w-0 gap-1.5">
                                                        <Label>Valuation</Label>
                                                        <Select
                                                            value={
                                                                form.data
                                                                    .valuation_method
                                                            }
                                                            onValueChange={(
                                                                v,
                                                            ) =>
                                                                form.setData(
                                                                    'valuation_method',
                                                                    v ===
                                                                        'default'
                                                                        ? ''
                                                                        : v,
                                                                )
                                                            }
                                                        >
                                                            <SelectTrigger className="w-full">
                                                                <SelectValue placeholder="Company default" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="default">
                                                                    Company
                                                                    default
                                                                </SelectItem>
                                                                <SelectItem value="weighted_average">
                                                                    Weighted
                                                                    Average
                                                                </SelectItem>
                                                                <SelectItem value="fifo">
                                                                    FIFO
                                                                </SelectItem>
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="grid min-w-0 gap-1.5">
                                                        <Label>
                                                            Inventory account
                                                        </Label>
                                                        <Select
                                                            value={
                                                                form.data
                                                                    .inventory_account_id
                                                            }
                                                            onValueChange={(
                                                                v,
                                                            ) =>
                                                                form.setData(
                                                                    'inventory_account_id',
                                                                    v,
                                                                )
                                                            }
                                                        >
                                                            <SelectTrigger className="w-full">
                                                                <SelectValue placeholder="—" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {assetAccounts.map(
                                                                    (a) => (
                                                                        <SelectItem
                                                                            key={
                                                                                a.id
                                                                            }
                                                                            value={String(
                                                                                a.id,
                                                                            )}
                                                                        >
                                                                            {
                                                                                a.label
                                                                            }
                                                                        </SelectItem>
                                                                    ),
                                                                )}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                </div>
                                                {sellable && (
                                                    <div className="grid grid-cols-2 gap-3">
                                                        <div className="grid min-w-0 gap-1.5">
                                                            <Label>
                                                                Income account{' '}
                                                                <span className="text-muted-foreground font-normal">
                                                                    (sales)
                                                                </span>
                                                            </Label>
                                                            <Select
                                                                value={
                                                                    form.data
                                                                        .income_account_id
                                                                }
                                                                onValueChange={(
                                                                    v,
                                                                ) =>
                                                                    form.setData(
                                                                        'income_account_id',
                                                                        v,
                                                                    )
                                                                }
                                                            >
                                                                <SelectTrigger className="w-full">
                                                                    <SelectValue placeholder="—" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {incomeAccounts.map(
                                                                        (a) => (
                                                                            <SelectItem
                                                                                key={
                                                                                    a.id
                                                                                }
                                                                                value={String(
                                                                                    a.id,
                                                                                )}
                                                                            >
                                                                                {
                                                                                    a.label
                                                                                }
                                                                            </SelectItem>
                                                                        ),
                                                                    )}
                                                                </SelectContent>
                                                            </Select>
                                                        </div>
                                                        <div className="grid min-w-0 gap-1.5">
                                                            <Label>
                                                                COGS account{' '}
                                                                <span className="text-muted-foreground font-normal">
                                                                    (sales)
                                                                </span>
                                                            </Label>
                                                            <Select
                                                                value={
                                                                    form.data
                                                                        .cogs_account_id
                                                                }
                                                                onValueChange={(
                                                                    v,
                                                                ) =>
                                                                    form.setData(
                                                                        'cogs_account_id',
                                                                        v,
                                                                    )
                                                                }
                                                            >
                                                                <SelectTrigger className="w-full">
                                                                    <SelectValue placeholder="—" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {expenseAccounts.map(
                                                                        (a) => (
                                                                            <SelectItem
                                                                                key={
                                                                                    a.id
                                                                                }
                                                                                value={String(
                                                                                    a.id,
                                                                                )}
                                                                            >
                                                                                {
                                                                                    a.label
                                                                                }
                                                                            </SelectItem>
                                                                        ),
                                                                    )}
                                                                </SelectContent>
                                                            </Select>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                    <DialogFooter>
                                        <Button
                                            type="submit"
                                            disabled={form.processing}
                                        >
                                            Maal banayein
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    )}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table data-phone-cards className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-28">Code</th>
                                <th>Naam</th>
                                <th className="w-28">Qism</th>
                                <th className="w-16">Unit</th>
                                <th className="w-28 text-right">Bikri Rate</th>
                                <th className="w-28 text-right">Stock</th>
                                <th className="w-36 text-right">Qeemat</th>
                                {canManage && (
                                    <th className="w-28">
                                        <span className="sr-only">Badlein</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {items.length === 0 && (
                                <tr>
                                    <td colSpan={canManage ? 8 : 7}>
                                        <EmptyState
                                            icon={Package}
                                            title="Abhi tak koi maal nahi"
                                            hint="'Naya Maal' se apni cheezein daalein — naam, unit, aur bikri rate."
                                        />
                                    </td>
                                </tr>
                            )}
                            {items.map((i) => (
                                <tr key={i.id} className="hover:bg-muted/40">
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {i.code}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {i.name}
                                        {!i.is_active && (
                                            <span className="bg-muted text-muted-foreground ml-2 rounded px-1.5 py-0.5 text-xs">
                                                Band
                                            </span>
                                        )}
                                    </td>
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {itemTypeLabel(i.type)}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {i.uom ?? '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {i.sale_price
                                            ? money(i.sale_price)
                                            : '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {i.qty ? money(i.qty) : '—'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {i.value ? money(i.value) : '—'}
                                    </td>
                                    {canManage && (
                                        <td className="px-2 py-1.5 text-right">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                className="h-11 md:h-8"
                                                onClick={() => setEditing(i)}
                                            >
                                                <Pencil className="size-4" />{' '}
                                                Badlein
                                            </Button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
            {editing && (
                <ItemEditDialog
                    key={editing.id}
                    item={editing}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

/**
 * "Badlein" for one maal. Mounted with `key={item.id}` so it always opens with
 * the row being edited. Type, unit and accounts are not editable here — once
 * stock has moved, changing them would re-value posted history.
 */
function ItemEditDialog({
    item,
    onClose,
}: {
    item: ItemRow;
    onClose: () => void;
}) {
    const form = useForm({
        name: item.name,
        sale_price: item.sale_price ? String(item.sale_price) : '',
        standard_cost: item.standard_cost ? String(item.standard_cost) : '',
        reorder_level: item.reorder_level ? String(item.reorder_level) : '',
        is_active: item.is_active,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(`/inventory/items/${item.id}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const rate = (
        key: 'sale_price' | 'standard_cost' | 'reorder_level',
        label: string,
        hint: string,
        placeholder = '0',
    ) => (
        <div className="grid min-w-0 gap-1.5">
            <Label htmlFor={`edit-${key}`}>
                {label}{' '}
                <span className="text-muted-foreground font-normal">
                    {hint}
                </span>
            </Label>
            <Input
                id={`edit-${key}`}
                type="number"
                min="0"
                step="any"
                inputMode="decimal"
                placeholder={placeholder}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                className="h-11 text-right font-mono md:h-9"
            />
            {form.errors[key] && (
                <p className="text-destructive text-xs">{form.errors[key]}</p>
            )}
        </div>
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>Maal ki maloomat badlein</DialogTitle>
                        <DialogDescription>
                            Code{' '}
                            <span className="font-mono text-xs">
                                {item.code}
                            </span>{' '}
                            aur qism / unit wahi rahenge. Naya rate sirf agle
                            bill se lagega — purane bill nahi badlenge.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 py-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="edit-name">Naam</Label>
                            <Input
                                id="edit-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                className="h-11 md:h-9"
                            />
                            {form.errors.name && (
                                <p className="text-destructive text-xs">
                                    {form.errors.name}
                                </p>
                            )}
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            {rate(
                                'sale_price',
                                'Bikri Rate',
                                '(Nai Bikri mein)',
                            )}
                            {rate(
                                'standard_cost',
                                'Khareed Rate',
                                '(Nai Khareed mein)',
                            )}
                        </div>
                        {rate(
                            'reorder_level',
                            'Kam ho to batao',
                            '(itna stock reh jaye to alert)',
                            '0 = koi alert nahi',
                        )}
                        <label className="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3">
                            <Checkbox
                                checked={form.data.is_active}
                                onCheckedChange={(v) =>
                                    form.setData('is_active', v === true)
                                }
                                className="mt-0.5"
                            />
                            <span className="grid gap-0.5 text-sm">
                                <span className="font-medium">
                                    Chalu hai — list mein dikhe
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    Yeh maal ab nahi bikta to nishan hata dein:
                                    naye bill mein nahi aayega, purana stock aur
                                    hisaab wahi rahega.
                                </span>
                            </span>
                        </label>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 md:h-9"
                            onClick={onClose}
                        >
                            Nahi
                        </Button>
                        <Button
                            type="submit"
                            className="h-11 md:h-9"
                            disabled={form.processing}
                        >
                            Save Karein
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
