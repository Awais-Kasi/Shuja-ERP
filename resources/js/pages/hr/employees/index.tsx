import { Head, useForm } from '@inertiajs/react';
import {
    BadgeDollarSign,
    ChevronDown,
    ChevronRight,
    Pencil,
    Plus,
    UserCheck,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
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
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';

type Option = { id: number; code: string; name: string };

/** Everything the dialog edits, as the server sends it (all strings). */
type EmployeeForm = {
    code: string;
    name: string;
    designation: string;
    department: string;
    employment_type: string;
    payment_method: string;
    cost_center_id: string;
    salary_expense_account_id: string;
    cnic: string;
    eobi_no: string;
    bank_name: string;
    bank_account_no: string;
    phone: string;
    basic_salary: string;
    house_rent: string;
    medical: string;
    conveyance: string;
    other_allowance: string;
    date_joined: string;
    is_active: boolean;
};

type Employee = {
    id: number;
    code: string;
    name: string;
    designation: string | null;
    department: string | null;
    employment_type: string;
    payment_method: string;
    cost_center: string | null;
    gross: number;
    is_active: boolean;
    edit: EmployeeForm;
};
type Summary = { total: number; active: number; monthly_gross: number };

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

const typeStyle: Record<string, string> = {
    salaried: 'bg-indigo-500/15 text-indigo-600 dark:text-indigo-400',
    wage: 'bg-amber-500/15 text-amber-600 dark:text-amber-400',
};

const typeLabel: Record<string, string> = {
    salaried: 'Mahana',
    wage: 'Dihari',
};

const ALLOWANCES = [
    'house_rent',
    'medical',
    'conveyance',
    'other_allowance',
] as const;

export default function EmployeesIndex({
    employees,
    costCenters,
    salaryAccounts,
    nextCode,
    summary,
}: {
    employees: Employee[];
    costCenters: Option[];
    salaryAccounts: Option[];
    nextCode: string;
    summary: Summary;
}) {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const canManage = can('hr.employee.manage');
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<Employee | null>(null);

    const tiles: {
        label: string;
        value: string;
        icon: LucideIcon;
        from: string;
        to: string;
    }[] = [
        {
            label: 'Kul Mulazim',
            value: String(summary.total),
            icon: Users,
            from: '#8b5cf6',
            to: '#6d28d9',
        },
        {
            label: 'Kaam par',
            value: String(summary.active),
            icon: UserCheck,
            from: '#10b981',
            to: '#0f766e',
        },
        {
            label: 'Mahana Tankhwa',
            value: money(summary.monthly_gross),
            icon: BadgeDollarSign,
            from: '#f59e0b',
            to: '#c2410c',
        },
    ];

    const columns = simple ? 6 : 9;

    return (
        <>
            <Head title="Mulazim" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div
                    className="relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={gradient('#4c1d95', '#7c3aed')}
                >
                    <Users className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-3xl font-bold tracking-tight">
                                Mulazim
                            </h1>
                            <p className="mt-1 text-sm text-violet-100/80">
                                Aap ka staff — naam, kaam aur mahana tankhwa.
                                Tankhwa "Tankhwa Dein" se di jati hai.
                            </p>
                        </div>
                        {canManage && (
                            <Button
                                className="h-11 bg-white text-violet-700 hover:bg-white/90 md:h-9"
                                onClick={() => setAdding(true)}
                            >
                                <Plus className="size-4" /> Naya Mulazim
                            </Button>
                        )}
                    </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-3">
                    {tiles.map((t) => (
                        <div
                            key={t.label}
                            className="relative overflow-hidden rounded-2xl p-4 text-white shadow-md"
                            style={gradient(t.from, t.to)}
                        >
                            <t.icon className="absolute -right-3 -bottom-3 size-20 opacity-20" />
                            <div className="relative">
                                <div className="text-xs font-medium tracking-wide text-white/80 uppercase">
                                    {t.label}
                                </div>
                                <div className="mt-2 font-mono text-2xl font-bold tabular-nums">
                                    {t.value}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table
                        data-phone-cards
                        className={`w-full text-sm ${simple ? 'min-w-[560px]' : 'min-w-[860px]'}`}
                    >
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-28">Code</th>
                                <th>Naam</th>
                                <th>Kaam</th>
                                {!simple && <th>Shuba</th>}
                                {!simple && <th className="w-24">Qism</th>}
                                {!simple && (
                                    <th className="w-24">Cost Center</th>
                                )}
                                <th className="w-32 text-right">Tankhwa</th>
                                <th className="w-24">Halat</th>
                                <th className="w-28">
                                    <span className="sr-only">Badlein</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {employees.length === 0 && (
                                <tr>
                                    <td colSpan={columns}>
                                        <EmptyState
                                            icon={Users}
                                            title="Abhi koi mulazim nahi"
                                            hint={
                                                canManage
                                                    ? 'Upar "Naya Mulazim" dabayein — naam, kaam aur mahana tankhwa kaafi hai.'
                                                    : undefined
                                            }
                                        />
                                    </td>
                                </tr>
                            )}
                            {employees.map((e) => (
                                <tr
                                    key={e.id}
                                    className={`hover:bg-muted/40 ${e.is_active ? '' : 'text-muted-foreground'}`}
                                >
                                    <td className="px-4 py-2.5 font-mono text-xs">
                                        {e.code}
                                    </td>
                                    <td className="px-4 py-2.5 font-medium">
                                        {e.name}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {e.designation || '—'}
                                    </td>
                                    {!simple && (
                                        <td className="px-4 py-2.5">
                                            {e.department || '—'}
                                        </td>
                                    )}
                                    {!simple && (
                                        <td className="px-4 py-2.5">
                                            <Badge
                                                variant="secondary"
                                                className={
                                                    typeStyle[
                                                        e.employment_type
                                                    ] ?? ''
                                                }
                                            >
                                                {typeLabel[e.employment_type] ??
                                                    e.employment_type}
                                            </Badge>
                                        </td>
                                    )}
                                    {!simple && (
                                        <td className="px-4 py-2.5 font-mono text-xs">
                                            {e.cost_center ?? '—'}
                                        </td>
                                    )}
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums">
                                        {money(e.gross)}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {e.is_active ? (
                                            <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-600 dark:text-emerald-400">
                                                <span className="size-1.5 rounded-full bg-emerald-500" />{' '}
                                                Kaam par
                                            </span>
                                        ) : (
                                            <span className="text-muted-foreground text-xs">
                                                Band
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-2 py-1.5 text-right">
                                        {canManage && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                className="h-11 md:h-8"
                                                onClick={() => setEditing(e)}
                                            >
                                                <Pencil className="size-4" />{' '}
                                                Badlein
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {adding && (
                <EmployeeDialog
                    key={`new-${nextCode}`}
                    initial={{
                        code: nextCode,
                        name: '',
                        designation: '',
                        department: '',
                        employment_type: 'salaried',
                        payment_method: 'cash',
                        cost_center_id: '',
                        salary_expense_account_id: '',
                        cnic: '',
                        eobi_no: '',
                        bank_name: '',
                        bank_account_no: '',
                        phone: '',
                        basic_salary: '',
                        house_rent: '',
                        medical: '',
                        conveyance: '',
                        other_allowance: '',
                        date_joined: '',
                        is_active: true,
                    }}
                    simple={simple}
                    costCenters={costCenters}
                    salaryAccounts={salaryAccounts}
                    onClose={() => setAdding(false)}
                />
            )}
            {editing && (
                <EmployeeDialog
                    key={editing.id}
                    employeeId={editing.id}
                    initial={{
                        ...editing.edit,
                        // The server sends '' for zero; the form needs a number.
                        basic_salary: editing.edit.basic_salary || '0',
                    }}
                    simple={simple}
                    costCenters={costCenters}
                    salaryAccounts={salaryAccounts}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

/**
 * "Naya Mulazim" and "Badlein" in one dialog. In Aasaan (simple) mode it asks
 * only what a shop owner knows — naam, kaam, phone, mahana tankhwa — and keeps
 * the rest (allowances, shuba, bank, CNIC…) behind "Aur maloomat". An employee
 * who already has allowances always sees the full salary breakdown, so a saved
 * value is never hidden from the person editing it.
 */
function EmployeeDialog({
    employeeId,
    initial,
    simple,
    costCenters,
    salaryAccounts,
    onClose,
}: {
    employeeId?: number;
    initial: EmployeeForm;
    simple: boolean;
    costCenters: Option[];
    salaryAccounts: Option[];
    onClose: () => void;
}) {
    const editingExisting = employeeId !== undefined;
    const hasAllowances = ALLOWANCES.some((k) => Number(initial[k] || 0) > 0);
    const [more, setMore] = useState(!simple || hasAllowances);
    const form = useForm<EmployeeForm>(initial);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };

        if (editingExisting) {
            form.put(`/hr/employees/${employeeId}`, options);
        } else {
            form.post('/hr/employees', options);
        }
    };

    const field = (
        key: Exclude<keyof EmployeeForm, 'is_active'>,
        label: string,
        props: Record<string, unknown> = {},
    ) => (
        <div className="grid min-w-0 gap-1.5">
            <Label htmlFor={`emp-${key}`}>{label}</Label>
            <Input
                id={`emp-${key}`}
                value={form.data[key]}
                onChange={(ev) => form.setData(key, ev.target.value)}
                className="h-11 md:h-9"
                {...props}
            />
            {form.errors[key] && (
                <p className="text-destructive text-xs">{form.errors[key]}</p>
            )}
        </div>
    );

    const moneyField = (
        key: 'basic_salary' | (typeof ALLOWANCES)[number],
        label: string,
    ) =>
        field(key, label, {
            type: 'number',
            min: '0',
            step: 'any',
            inputMode: 'decimal',
            placeholder: '0',
            className: 'h-11 text-right font-mono md:h-9',
        });

    const select = (
        key: 'employment_type' | 'payment_method',
        label: string,
        options: [string, string][],
    ) => (
        <div className="grid min-w-0 gap-1.5">
            <Label>{label}</Label>
            <Select
                value={form.data[key]}
                onValueChange={(v) => form.setData(key, v)}
            >
                <SelectTrigger className="h-11 md:h-9">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map(([value, text]) => (
                        <SelectItem key={value} value={value}>
                            {text}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {editingExisting
                                ? `${initial.name} — maloomat badlein`
                                : 'Naya Mulazim'}
                        </DialogTitle>
                        <DialogDescription>
                            {editingExisting
                                ? 'Nayi tankhwa agli dafa "Tankhwa Dein" par khud bhar jayegi — pehle di gayi tankhwa nahi badlegi.'
                                : 'Naam aur mahana tankhwa kaafi hai — baqi baad mein bhi bhar sakte hain.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 sm:grid-cols-2">
                        {field('name', 'Naam', {
                            placeholder: 'Mulazim ka naam',
                            autoFocus: !editingExisting,
                        })}
                        {field('designation', 'Kaam', {
                            placeholder: 'Maslan: Munshi, Driver, Helper',
                        })}
                        {field('phone', 'Phone', { inputMode: 'tel' })}
                        {!more && moneyField('basic_salary', 'Mahana Tankhwa')}
                        {field('code', 'Code', {
                            readOnly: editingExisting,
                            className: `h-11 font-mono md:h-9 ${editingExisting ? 'bg-muted' : ''}`,
                        })}
                        {field('date_joined', 'Kab se kaam par', {
                            type: 'date',
                        })}
                    </div>

                    {editingExisting && (
                        <label className="flex min-h-11 items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.is_active}
                                onCheckedChange={(v) =>
                                    form.setData('is_active', v === true)
                                }
                            />
                            Abhi kaam par hai
                            <span className="text-muted-foreground text-xs">
                                (chhor gaya ho to nishan hata dein — Tankhwa
                                Dein ki list se hat jayega)
                            </span>
                        </label>
                    )}

                    <button
                        type="button"
                        onClick={() => setMore((m) => !m)}
                        className="text-muted-foreground hover:text-foreground flex min-h-11 items-center gap-1 text-left text-sm font-medium"
                    >
                        {more ? (
                            <ChevronDown className="size-4" />
                        ) : (
                            <ChevronRight className="size-4" />
                        )}
                        Aur maloomat (tankhwa ki tafseel, shuba, bank, CNIC)
                    </button>

                    {more && (
                        <>
                            <div className="text-muted-foreground text-xs font-semibold tracking-wide uppercase">
                                Mahana tankhwa ki tafseel
                            </div>
                            <div className="grid gap-4 sm:grid-cols-3">
                                {moneyField('basic_salary', 'Bunyadi tankhwa')}
                                {moneyField('house_rent', 'Makaan kiraya')}
                                {moneyField('medical', 'Ilaaj (medical)')}
                                {moneyField('conveyance', 'Aana jana')}
                                {moneyField('other_allowance', 'Aur allowance')}
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                {field('department', 'Shuba (department)')}
                                {select('employment_type', 'Qism', [
                                    ['salaried', 'Mahana tankhwa'],
                                    ['wage', 'Dihari'],
                                ])}
                                {select('payment_method', 'Tankhwa kaise', [
                                    ['cash', 'Cash (Naqdi)'],
                                    ['bank', 'Bank'],
                                ])}
                                <div className="grid min-w-0 gap-1.5">
                                    <Label>Cost center</Label>
                                    <Select
                                        value={form.data.cost_center_id}
                                        onValueChange={(v) =>
                                            form.setData('cost_center_id', v)
                                        }
                                    >
                                        <SelectTrigger className="h-11 md:h-9">
                                            <SelectValue placeholder="Zaroori nahi" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {costCenters.map((c) => (
                                                <SelectItem
                                                    key={c.id}
                                                    value={String(c.id)}
                                                >
                                                    {c.code} — {c.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid min-w-0 gap-1.5 sm:col-span-2">
                                    <Label>Tankhwa kis khate mein</Label>
                                    <Select
                                        value={
                                            form.data.salary_expense_account_id
                                        }
                                        onValueChange={(v) =>
                                            form.setData(
                                                'salary_expense_account_id',
                                                v,
                                            )
                                        }
                                    >
                                        <SelectTrigger className="h-11 md:h-9">
                                            <SelectValue placeholder="Khud (Tankhwa kharcha)" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {salaryAccounts.map((a) => (
                                                <SelectItem
                                                    key={a.id}
                                                    value={String(a.id)}
                                                >
                                                    {a.code} — {a.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            <div className="text-muted-foreground text-xs font-semibold tracking-wide uppercase">
                                Shanakht aur bank
                            </div>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {field('cnic', 'CNIC (shanakhti card)')}
                                {field('eobi_no', 'EOBI no.')}
                                {field('bank_name', 'Bank ka naam')}
                                {field('bank_account_no', 'Bank account no.')}
                            </div>
                        </>
                    )}

                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 md:h-9"
                            onClick={onClose}
                        >
                            Wapas
                        </Button>
                        <Button
                            type="submit"
                            className="h-11 md:h-9"
                            disabled={form.processing}
                        >
                            {editingExisting
                                ? 'Badlav Save Karein'
                                : 'Mulazim Save Karein'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
