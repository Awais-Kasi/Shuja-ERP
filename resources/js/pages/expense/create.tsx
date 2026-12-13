import { Head, Link, useForm } from '@inertiajs/react';
import {
    Home,
    Landmark,
    List,
    MoreHorizontal,
    Truck,
    Users,
    Wallet,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { rupees } from '@/lib/format';

type Category = { key: string; label: string; icon: string };
type AccountOpt = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};

type Props = {
    categories: Category[];
    accounts: AccountOpt[];
    today: string;
    baseCurrency: string;
};

const ICONS: Record<string, LucideIcon> = {
    home: Home,
    zap: Zap,
    truck: Truck,
    users: Users,
    wallet: Wallet,
    landmark: Landmark,
    more: MoreHorizontal,
};

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

export default function ExpenseCreate({
    categories,
    accounts,
    today,
    baseCurrency,
}: Props) {
    const form = useForm<{
        category: string;
        amount: string;
        account_id: string;
        expense_date: string;
        paid_to: string;
        note: string;
    }>({
        category: '',
        amount: '',
        account_id: accounts[0] ? String(accounts[0].id) : '',
        expense_date: today,
        paid_to: '',
        note: '',
    });

    const amount = parseFloat(form.data.amount || '0') || 0;
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/expense');
    };

    return (
        <>
            <Head title="Nai Kharcha" />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-2xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Wallet className="size-6 text-rose-500" />
                        <h1 className="text-2xl font-bold tracking-tight">
                            Nai Kharcha
                        </h1>
                    </div>
                    <Button asChild variant="outline" className="h-11 md:h-9">
                        <Link href="/expenses">
                            <List className="size-4" /> Saare Kharchay
                        </Link>
                    </Button>
                </div>

                <ScreenHelp>
                    Business ka kharcha (kiraya, bijli, transport, mazdoori,
                    chai-paani) yahan likhein. Niche se qism chunein, raqam
                    likhein, aur Cash ya Bank chunein — <b>accounting khud</b>{' '}
                    ho jayegi aur "Aaj ka Hisaab" mein shaamil ho jayega.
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

                {/* Category picker */}
                <div className="grid gap-2">
                    <Label>Kharcha kis cheez ka?</Label>
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        {categories.map((c) => {
                            const Icon = ICONS[c.icon] ?? MoreHorizontal;
                            const active = form.data.category === c.key;
                            return (
                                <button
                                    key={c.key}
                                    type="button"
                                    onClick={() =>
                                        form.setData('category', c.key)
                                    }
                                    aria-pressed={active}
                                    className={`flex items-center gap-2 rounded-xl border p-3 text-left text-sm font-medium transition-colors ${
                                        active
                                            ? 'border-rose-500 bg-rose-50 text-rose-800 ring-2 ring-rose-300 dark:bg-rose-950/40 dark:text-rose-200'
                                            : 'hover:bg-muted'
                                    }`}
                                >
                                    <Icon className="size-5 shrink-0 text-rose-500" />
                                    <span className="leading-tight">
                                        {c.label}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Amount + account */}
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="amount">Kitna kharcha? (Rs)</Label>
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
                        <Label htmlFor="account_id">Kahan se diya?</Label>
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

                {/* Date + paid to */}
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="expense_date">Tareekh</Label>
                        <Input
                            id="expense_date"
                            type="date"
                            className="h-11"
                            value={form.data.expense_date}
                            onChange={(e) =>
                                form.setData('expense_date', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="paid_to">
                            Kis ko diya?{' '}
                            <span className="text-muted-foreground font-normal">
                                (optional)
                            </span>
                        </Label>
                        <Input
                            id="paid_to"
                            className="h-11"
                            placeholder="Naam (agar likhna ho)"
                            value={form.data.paid_to}
                            onChange={(e) =>
                                form.setData('paid_to', e.target.value)
                            }
                        />
                    </div>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="note">
                        Note{' '}
                        <span className="text-muted-foreground font-normal">
                            (optional)
                        </span>
                    </Label>
                    <Input
                        id="note"
                        className="h-11"
                        placeholder="Tafseel (agar koi ho)"
                        value={form.data.note}
                        onChange={(e) => form.setData('note', e.target.value)}
                    />
                </div>

                {/* Sticky total + submit */}
                <div className="bg-card sticky bottom-0 mt-2 flex items-center justify-between gap-3 rounded-xl border p-3 shadow-sm">
                    <div>
                        <div className="text-muted-foreground text-xs">
                            Kul Kharcha
                        </div>
                        <div className="font-mono text-xl font-bold text-rose-600 tabular-nums dark:text-rose-400">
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
                        className="h-12 gap-2 bg-rose-600 hover:bg-rose-700"
                    >
                        <Wallet className="size-4" />{' '}
                        {form.processing
                            ? 'Save ho raha hai…'
                            : 'Kharcha Pakka Karein'}
                    </Button>
                </div>
            </form>
        </>
    );
}
