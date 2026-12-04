import { Head, useForm } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { rupees } from '@/lib/format';

type Employee = { id: number; name: string; code: string; salary: number };
type AccountOpt = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};

type Props = {
    employees: Employee[];
    accounts: AccountOpt[];
    today: string;
    month: string;
    baseCurrency: string;
};

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

export default function TankhwaCreate({
    employees,
    accounts,
    today,
    month,
    baseCurrency,
}: Props) {
    const form = useForm<{
        employee_id: string;
        amount: string;
        account_id: string;
        pay_date: string;
        month: string;
    }>({
        employee_id: '',
        amount: '',
        account_id: accounts[0] ? String(accounts[0].id) : '',
        pay_date: today,
        month,
    });

    // Picking a mulazim pre-fills the amount from their saved monthly salary.
    const onEmployee = (id: string) => {
        const emp = employees.find((e) => String(e.id) === id);
        form.setData((d) => ({
            ...d,
            employee_id: id,
            amount: emp && emp.salary ? String(emp.salary) : d.amount,
        }));
    };

    const amount = parseFloat(form.data.amount || '0') || 0;
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/hr/tankhwa');
    };

    return (
        <>
            <Head title="Tankhwa Dein" />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-2xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex items-center gap-2">
                    <Wallet className="size-6 text-indigo-500" />
                    <h1 className="text-2xl font-bold tracking-tight">
                        Tankhwa Dein
                    </h1>
                </div>

                <ScreenHelp>
                    Mulazim chunein — uski tankhwa khud bhar jayegi. Cash ya Bank
                    chunein aur <b>"Tankhwa Dein"</b> dabayein. Accounting khud ho
                    jayegi aur "Aaj ka Hisaab" mein aa jayegi.
                </ScreenHelp>

                {errors.length > 0 && (
                    <div className="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
                        <p className="mb-1 font-semibold">
                            Yeh cheezein reh gayi hain:
                        </p>
                        <ul className="list-inside list-disc space-y-0.5">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="grid gap-1.5">
                    <Label htmlFor="employee_id">Mulazim</Label>
                    <select
                        id="employee_id"
                        className={selectClass}
                        value={form.data.employee_id}
                        onChange={(e) => onEmployee(e.target.value)}
                    >
                        <option value="">— Mulazim chunein —</option>
                        {employees.map((e) => (
                            <option key={e.id} value={String(e.id)}>
                                {e.name}
                                {e.salary ? ` — Rs ${e.salary}` : ''}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="amount">Kitni tankhwa? (Rs)</Label>
                        <Input
                            id="amount"
                            type="number"
                            min="0"
                            step="any"
                            inputMode="decimal"
                            placeholder="0"
                            className="h-11 text-lg font-semibold"
                            value={form.data.amount}
                            onChange={(e) =>
                                form.setData('amount', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="account_id">Kahan se di?</Label>
                        <select
                            id="account_id"
                            className={selectClass}
                            value={form.data.account_id}
                            onChange={(e) =>
                                form.setData('account_id', e.target.value)
                            }
                        >
                            {accounts.map((a) => (
                                <option key={a.id} value={String(a.id)}>
                                    {a.control_type === 'cash'
                                        ? 'Cash (Naqdi)'
                                        : a.name}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="month">Kis maheene ki?</Label>
                        <Input
                            id="month"
                            className="h-11"
                            placeholder="e.g. December 2026"
                            value={form.data.month}
                            onChange={(e) =>
                                form.setData('month', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="pay_date">Tareekh</Label>
                        <Input
                            id="pay_date"
                            type="date"
                            className="h-11"
                            value={form.data.pay_date}
                            onChange={(e) =>
                                form.setData('pay_date', e.target.value)
                            }
                        />
                    </div>
                </div>

                <div className="bg-card sticky bottom-0 mt-2 flex items-center justify-between gap-3 rounded-xl border p-3 shadow-sm">
                    <div>
                        <div className="text-muted-foreground text-xs">
                            Tankhwa
                        </div>
                        <div className="font-mono text-xl font-bold text-indigo-600 tabular-nums dark:text-indigo-400">
                            {rupees(amount)}{' '}
                            <span className="text-muted-foreground text-xs font-normal">
                                {baseCurrency}
                            </span>
                        </div>
                    </div>
                    <Button
                        type="submit"
                        size="lg"
                        disabled={form.processing}
                        className="h-12 gap-2 bg-indigo-600 hover:bg-indigo-700"
                    >
                        <Wallet className="size-4" />{' '}
                        {form.processing ? 'Save ho rahi hai…' : 'Tankhwa Dein'}
                    </Button>
                </div>
            </form>
        </>
    );
}
