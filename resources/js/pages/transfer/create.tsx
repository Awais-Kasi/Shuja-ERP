import { Head, Link, useForm } from '@inertiajs/react';
import {
    ArrowDownUp,
    ArrowLeftRight,
    ArrowRightLeft,
    Banknote,
    Landmark,
    List,
    type LucideIcon,
} from 'lucide-react';
import {
    MoneyAccountPicker,
    type MoneyAccount,
} from '@/components/money-account-picker';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money, rupees } from '@/lib/format';

type Account = MoneyAccount & { balance: number };

type Props = {
    accounts: Account[];
    today: string;
    baseCurrency: string;
};

type Form = {
    from_account_id: string;
    to_account_id: string;
    amount: string;
    transfer_date: string;
    note: string;
};

/** The three everyday moves, one tap each. */
const QUICK: {
    key: string;
    label: string;
    hint: string;
    from: 'cash' | 'bank';
    to: 'cash' | 'bank';
    icons: [LucideIcon, LucideIcon];
}[] = [
    {
        key: 'deposit',
        label: 'Cash bank mein jama',
        hint: 'Galle ka paisa bank mein dala',
        from: 'cash',
        to: 'bank',
        icons: [Banknote, Landmark],
    },
    {
        key: 'withdraw',
        label: 'Bank se cash nikala',
        hint: 'Cheque / ATM se paisa nikala',
        from: 'bank',
        to: 'cash',
        icons: [Landmark, Banknote],
    },
    {
        key: 'bank',
        label: 'Ek bank se doosre mein',
        hint: 'Maslan HBL se Meezan',
        from: 'bank',
        to: 'bank',
        icons: [Landmark, Landmark],
    },
];

/**
 * "Paisa ek khate se doosre mein" — cash deposited, cash withdrawn, or bank to
 * bank. Not income and not kharcha: the money only changed place.
 */
export default function TransferCreate({
    accounts,
    today,
    baseCurrency,
}: Props) {
    const cash = accounts.filter((a) => a.control_type === 'cash');
    const banks = accounts.filter((a) => a.control_type === 'bank');

    const form = useForm<Form>({
        from_account_id: String(cash[0]?.id ?? ''),
        to_account_id: String(banks[0]?.id ?? ''),
        amount: '',
        transfer_date: today,
        note: '',
    });

    const balanceOf = (id: string) =>
        accounts.find((a) => String(a.id) === id)?.balance;
    const nameOf = (id: string) =>
        accounts.find((a) => String(a.id) === id)?.name ?? '';

    const amount = parseFloat(form.data.amount || '0') || 0;
    const fromBalance = balanceOf(form.data.from_account_id);
    const short =
        fromBalance !== undefined && amount > 0 && amount > fromBalance + 0.005;
    const same =
        form.data.from_account_id !== '' &&
        form.data.from_account_id === form.data.to_account_id;
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    // A quick choice fills both sides; bank → bank takes two different banks.
    const pick = (q: (typeof QUICK)[number]) => {
        const fromList = q.from === 'cash' ? cash : banks;
        const toList = q.to === 'cash' ? cash : banks;
        const from = fromList[0];
        const to = toList.find((a) => a.id !== from?.id) ?? toList[0];
        form.setData((d) => ({
            ...d,
            from_account_id: String(from?.id ?? ''),
            to_account_id: String(to?.id ?? ''),
        }));
    };
    const activeQuick = QUICK.find((q) => {
        const f = accounts.find(
            (a) => String(a.id) === form.data.from_account_id,
        );
        const t = accounts.find(
            (a) => String(a.id) === form.data.to_account_id,
        );

        return f?.control_type === q.from && t?.control_type === q.to;
    })?.key;

    const swap = () =>
        form.setData((d) => ({
            ...d,
            from_account_id: d.to_account_id,
            to_account_id: d.from_account_id,
        }));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/transfer', {
            preserveScroll: true,
            onSuccess: () => form.reset('amount', 'note'),
        });
    };

    const balanceLine = (id: string) => {
        const b = balanceOf(id);

        if (b === undefined) {
            return null;
        }

        return (
            <p className="text-muted-foreground text-xs">
                Is mein abhi:{' '}
                <span
                    className={`font-mono font-semibold tabular-nums ${b < 0 ? 'text-rose-600' : 'text-foreground'}`}
                >
                    Rs {money(b)}
                </span>
            </p>
        );
    };

    return (
        <>
            <Head title="Paisa ek khate se doosre mein" />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-2xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <ArrowRightLeft className="size-6 text-sky-600" />
                        <h1 className="text-2xl font-bold tracking-tight">
                            Paisa ek khate se doosre mein
                        </h1>
                    </div>
                    <Button asChild variant="outline" className="h-11 md:h-9">
                        <Link href="/transfers">
                            <List className="size-4" /> Pichhli Entries
                        </Link>
                    </Button>
                </div>

                <ScreenHelp>
                    Cash bank mein jama karwaya, bank se cash nikala, ya ek bank
                    se doosre bank mein bheja — yahan likhein. Yeh{' '}
                    <b>na kamai hai na kharcha</b>: paisa sirf ek jagah se
                    doosri jagah gaya, is liye Aaj ka Hisaab ki aamdani /
                    kharche mein nahi aata.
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

                {/* One-tap choices */}
                <div className="grid gap-2">
                    <Label>Kya hua?</Label>
                    <div className="grid gap-2 sm:grid-cols-3">
                        {QUICK.map((q) => {
                            const [A, B] = q.icons;
                            const active = activeQuick === q.key;
                            const possible =
                                (q.from === 'cash' ? cash : banks).length > 0 &&
                                (q.to === 'cash' ? cash : banks).length >
                                    (q.from === q.to ? 1 : 0);

                            return (
                                <button
                                    key={q.key}
                                    type="button"
                                    onClick={() => pick(q)}
                                    disabled={!possible}
                                    aria-pressed={active}
                                    className={`flex flex-col items-start gap-1 rounded-xl border p-3 text-left text-sm font-medium transition-colors disabled:opacity-50 ${
                                        active
                                            ? 'border-sky-500 bg-sky-50 text-sky-900 ring-2 ring-sky-300 dark:bg-sky-950/40 dark:text-sky-100'
                                            : 'hover:bg-muted'
                                    }`}
                                >
                                    <span className="flex items-center gap-1 text-sky-600">
                                        <A className="size-4" />
                                        <ArrowLeftRight className="size-3" />
                                        <B className="size-4" />
                                    </span>
                                    <span className="leading-tight">
                                        {q.label}
                                        <span className="text-muted-foreground block text-xs font-normal">
                                            {possible
                                                ? q.hint
                                                : 'Pehle doosra bank account banayein'}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* From → To */}
                <div className="grid gap-2 rounded-xl border p-3">
                    <div className="grid gap-1">
                        <MoneyAccountPicker
                            id="from_account_id"
                            accounts={accounts}
                            value={form.data.from_account_id}
                            onChange={(v) => form.setData('from_account_id', v)}
                            label="Kahan se nikla?"
                            error={form.errors.from_account_id}
                        />
                        {balanceLine(form.data.from_account_id)}
                    </div>

                    <div className="flex justify-center">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={swap}
                            className="h-9 gap-1 text-xs"
                            title="Ulta karein"
                        >
                            <ArrowDownUp className="size-4" /> Ulta karein
                        </Button>
                    </div>

                    <div className="grid gap-1">
                        <MoneyAccountPicker
                            id="to_account_id"
                            accounts={accounts}
                            value={form.data.to_account_id}
                            onChange={(v) => form.setData('to_account_id', v)}
                            label="Kahan mein gaya?"
                            error={form.errors.to_account_id}
                        />
                        {balanceLine(form.data.to_account_id)}
                    </div>

                    {same && (
                        <p className="text-xs font-medium text-rose-600">
                            Dono taraf ek hi khata chuna hai — alag khate
                            chunein.
                        </p>
                    )}
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="amount">Kitna paisa? (Rs)</Label>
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
                        {short && (
                            <p className="text-xs text-amber-700 dark:text-amber-400">
                                Dhyan: {nameOf(form.data.from_account_id)} mein
                                abhi sirf Rs {money(fromBalance ?? 0)} hain.
                                Agar pehle ka baqaya likha nahi gaya to theek
                                hai.
                            </p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="transfer_date">Tareekh</Label>
                        <Input
                            id="transfer_date"
                            type="date"
                            className="h-11"
                            value={form.data.transfer_date}
                            onChange={(e) =>
                                form.setData('transfer_date', e.target.value)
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
                        placeholder="Maslan: deposit slip no., cheque no."
                        value={form.data.note}
                        onChange={(e) => form.setData('note', e.target.value)}
                    />
                </div>

                <div className="bg-card sticky bottom-0 mt-2 flex items-center justify-between gap-3 rounded-xl border p-3 shadow-sm">
                    <div className="min-w-0">
                        <div className="text-muted-foreground truncate text-xs">
                            {nameOf(form.data.from_account_id) || '…'} →{' '}
                            {nameOf(form.data.to_account_id) || '…'}
                        </div>
                        <div className="font-mono text-xl font-bold text-sky-700 tabular-nums dark:text-sky-400">
                            {rupees(amount)}{' '}
                            <span className="text-muted-foreground text-xs font-normal">
                                {baseCurrency}
                            </span>
                        </div>
                    </div>
                    <Button
                        type="submit"
                        size="lg"
                        disabled={form.processing || same}
                        className="h-12 gap-2 bg-sky-600 hover:bg-sky-700"
                    >
                        <ArrowRightLeft className="size-4" />{' '}
                        {form.processing ? 'Save ho raha hai…' : 'Pakka Karein'}
                    </Button>
                </div>
            </form>
        </>
    );
}
