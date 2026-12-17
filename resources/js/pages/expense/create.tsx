import { Head, Link, useForm } from '@inertiajs/react';
import {
    Factory,
    Home,
    Landmark,
    List,
    MoreHorizontal,
    Pencil,
    Plus,
    Tag,
    Truck,
    Users,
    UtensilsCrossed,
    Wallet,
    Wrench,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';
import {
    MoneyAccountPicker,
    type MoneyAccount,
} from '@/components/money-account-picker';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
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
import { rupees } from '@/lib/format';

type Category = {
    key: string;
    label: string;
    hint?: string | null;
    icon: string;
};

/** The kharcha being changed with "Badlein" (null on Nai Kharcha). */
type Editing = {
    id: number;
    number: string;
    /** Null when its old qism is no longer offered (then pick one again). */
    category: string | null;
    old_category: string | null;
    amount: number;
    account_id: number;
    expense_date: string;
    paid_to: string;
    note: string;
};

type Props = {
    categories: Category[];
    accounts: MoneyAccount[];
    today: string;
    baseCurrency: string;
    editing?: Editing | null;
};

const ICONS: Record<string, LucideIcon> = {
    home: Home,
    zap: Zap,
    truck: Truck,
    users: Users,
    wallet: Wallet,
    landmark: Landmark,
    factory: Factory,
    wrench: Wrench,
    utensils: UtensilsCrossed,
    tag: Tag,
    more: MoreHorizontal,
};

export default function ExpenseCreate({
    categories,
    accounts,
    today,
    baseCurrency,
    editing = null,
}: Props) {
    const form = useForm<{
        category: string;
        amount: string;
        account_id: string;
        expense_date: string;
        paid_to: string;
        note: string;
    }>(
        editing
            ? {
                  category: editing.category ?? '',
                  amount: String(editing.amount),
                  account_id: String(editing.account_id),
                  expense_date: editing.expense_date,
                  paid_to: editing.paid_to,
                  note: editing.note,
              }
            : {
                  category: '',
                  amount: '',
                  account_id: String(
                      (
                          accounts.find((a) => a.control_type === 'cash') ??
                          accounts[0]
                      )?.id ?? '',
                  ),
                  expense_date: today,
                  paid_to: '',
                  note: '',
              },
    );

    // Heads added with "+ Nayi Qism" on this visit (the server list comes back
    // with them on the next visit).
    const [ownHeads, setOwnHeads] = useState<Category[]>([]);
    const [addingHead, setAddingHead] = useState(false);
    const allCategories = [
        ...categories,
        ...ownHeads.filter((h) => !categories.some((c) => c.key === h.key)),
    ];

    const amount = parseFloat(form.data.amount || '0') || 0;
    const errors = Object.values(form.errors).filter(Boolean) as string[];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (editing) {
            form.put(`/expenses/${editing.id}`);
        } else {
            form.post('/expense');
        }
    };

    const heading = editing
        ? `Kharcha Badlein — ${editing.number}`
        : 'Nai Kharcha';

    return (
        <>
            <Head title={editing ? 'Kharcha Badlein' : 'Nai Kharcha'} />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-2xl flex-1 flex-col gap-4 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        {editing ? (
                            <Pencil className="size-6 text-rose-500" />
                        ) : (
                            <Wallet className="size-6 text-rose-500" />
                        )}
                        <h1 className="text-2xl font-bold tracking-tight">
                            {heading}
                        </h1>
                    </div>
                    <Button asChild variant="outline" className="h-11 md:h-9">
                        <Link href="/expenses">
                            <List className="size-4" /> Saare Kharchay
                        </Link>
                    </Button>
                </div>

                {editing ? (
                    <ScreenHelp>
                        Jo ghalat hai woh theek karein — raqam, qism, Cash/Bank,
                        tareekh ya note — aur &quot;Tabdeeli Pakki Karein&quot;
                        dabayein. Purana kharcha {editing.number} us ke apne din
                        se hat jayega aur theek kiya hua kharcha us ki jagah
                        likha jayega. <b>Record mehfooz rahega</b> — Saare
                        Kharchay mein purana kata hua dikhega.
                    </ScreenHelp>
                ) : (
                    <ScreenHelp>
                        Business ka kharcha (kiraya, bijli, transport, mazdoori,
                        chai-paani) yahan likhein. Niche se qism chunein, raqam
                        likhein, aur Cash ya Bank chunein —{' '}
                        <b>accounting khud</b> ho jayegi aur &quot;Aaj ka
                        Hisaab&quot; mein shaamil ho jayega.
                    </ScreenHelp>
                )}

                {editing?.old_category && !form.data.category && (
                    <div className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                        Pehle qism thi: <b>{editing.old_category}</b> — yeh qism
                        ab list mein nahi. Niche se qism dobara chunein.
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

                {/* Category picker */}
                <div className="grid gap-2">
                    <Label>Kharcha kis cheez ka?</Label>
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        {allCategories.map((c) => {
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
                                        {c.hint && (
                                            <span className="text-muted-foreground block text-xs font-normal">
                                                {c.hint}
                                            </span>
                                        )}
                                    </span>
                                </button>
                            );
                        })}
                        <button
                            type="button"
                            onClick={() => setAddingHead(true)}
                            className="text-muted-foreground hover:bg-muted hover:text-foreground flex items-center gap-2 rounded-xl border border-dashed p-3 text-left text-sm font-medium"
                        >
                            <Plus className="size-5 shrink-0" />
                            <span className="leading-tight">Nayi Qism</span>
                        </button>
                    </div>
                </div>

                {addingHead && (
                    <NewHeadDialog
                        onClose={() => setAddingHead(false)}
                        onCreated={(head) => {
                            setOwnHeads((list) => [...list, head]);
                            form.setData('category', head.key);
                            setAddingHead(false);
                        }}
                    />
                )}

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
                    <MoneyAccountPicker
                        accounts={accounts}
                        value={form.data.account_id}
                        onChange={(v) => form.setData('account_id', v)}
                        label="Kahan se diya?"
                    />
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
                            : editing
                              ? 'Tabdeeli Pakki Karein'
                              : 'Kharcha Pakka Karein'}
                    </Button>
                </div>
            </form>
        </>
    );
}

function readCookie(name: string): string {
    const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));

    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * "+ Nayi Qism" — the owner names a new kind of kharcha (e.g. "Generator ka
 * diesel"); it is saved at once (JSON, so this half-filled form stays) and
 * shows up here every time from now on.
 */
function NewHeadDialog({
    onClose,
    onCreated,
}: {
    onClose: () => void;
    onCreated: (head: Category) => void;
}) {
    const [name, setName] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    const submit = async () => {
        if (!name.trim()) {
            setError('Qism ka naam likhein.');

            return;
        }

        setSaving(true);
        setError('');

        try {
            const res = await fetch('/expense/heads', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ name: name.trim() }),
            });

            if (res.status === 422) {
                const body = (await res.json()) as {
                    errors?: Record<string, string[]>;
                };
                setError(body.errors?.name?.[0] ?? 'Yeh naam theek nahi.');
                setSaving(false);

                return;
            }

            if (!res.ok) {
                setError('Nahi ban saki. Dobara koshish karein.');
                setSaving(false);

                return;
            }

            onCreated((await res.json()) as Category);
        } catch {
            setError('Nahi ban saki. Internet check karein.');
            setSaving(false);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>Kharche ki nayi qism</DialogTitle>
                    <DialogDescription>
                        Maslan: "Generator ka diesel", "Safai", "Mehmaan". Yeh
                        qism aage se hamesha yahan nazar aayegi.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-1.5">
                    <Label htmlFor="head-name">Qism ka naam</Label>
                    <Input
                        id="head-name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                void submit();
                            }
                        }}
                        className="h-11 md:h-9"
                        autoFocus
                    />
                    {error && (
                        <p className="text-destructive text-xs">{error}</p>
                    )}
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
                        type="button"
                        className="h-11 md:h-9"
                        onClick={submit}
                        disabled={saving}
                    >
                        {saving ? 'Save ho raha hai…' : 'Save Karein'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
