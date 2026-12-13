import { Head, Link, useForm } from '@inertiajs/react';
import { List, TriangleAlert, Wallet } from 'lucide-react';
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
    /** This month, as Y-m. */
    month: string;
    months: { value: string; label: string }[];
    baseCurrency: string;
};

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

export default function TankhwaCreate({
    employees,
    accounts,
    today,
    month,
    months,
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
    const errorBag = form.errors as Record<string, string | undefined>;
    // Same month paid already — asked separately, not as a "mistake".
    const duplicate = errorBag.duplicate;
    const errors = Object.entries(errorBag)
        .filter(([k, v]) => k !== 'duplicate' && !!v)
        .map(([, v]) => v as string);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/hr/tankhwa');
    };

    // "Haan, phir bhi dein" — an advance / part payment for a month already paid.
    // transform() is set on its own (never chained) — see the form gotcha.
    const payAnyway = () => {
        form.transform((data) => ({ ...data, confirm_duplicate: true }));
        form.post('/hr/tankhwa', {
            onFinish: () => form.transform((data) => data),
        });
    };

    return (
        <>
            <Head title="Tankhwa Dein" />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-2xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Wallet className="size-6 text-indigo-500" />
                        <h1 className="text-2xl font-bold tracking-tight">
                            Tankhwa Dein
                        </h1>
                    </div>
                    <Button asChild variant="outline" className="h-11 md:h-9">
                        <Link href="/hr/tankhwa/list">
                            <List className="size-4" /> Di gayi Tankhwa
                        </Link>
                    </Button>
                </div>

                <ScreenHelp>
                    Mulazim chunein — uski tankhwa khud bhar jayegi. Cash ya
                    Bank chunein aur <b>"Tankhwa Dein"</b> dabayein. Accounting
                    khud ho jayegi aur "Aaj ka Hisaab" mein aa jayegi.
                </ScreenHelp>

                {duplicate && (
                    <div className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                        <p className="flex items-start gap-2">
                            <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                            <span>{duplicate}</span>
                        </p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            <Button
                                type="button"
                                onClick={payAnyway}
                                disabled={form.processing}
                                className="h-11 bg-amber-600 hover:bg-amber-700 md:h-9"
                            >
                                Haan, phir bhi dein
                            </Button>
                            <Button
                                asChild
                                variant="outline"
                                className="h-11 md:h-9"
                            >
                                <Link href="/hr/tankhwa/list">
                                    Pehle wali dekhein
                                </Link>
                            </Button>
                        </div>
                    </div>
                )}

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
                        <select
                            id="month"
                            className={selectClass}
                            value={form.data.month}
                            onChange={(e) =>
                                form.setData('month', e.target.value)
                            }
                        >
                            {months.map((m) => (
                                <option key={m.value} value={m.value}>
                                    {m.label}
                                    {m.value === month ? ' (yeh mahina)' : ''}
                                </option>
                            ))}
                        </select>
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
