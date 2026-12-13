import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRightLeft, Banknote, Landmark, Pencil, Plus } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { ScreenHelp } from '@/components/screen-help';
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
import { usePermissions } from '@/hooks/use-permissions';
import { money } from '@/lib/format';

type MoneyAccountRow = {
    id: number;
    code: string;
    name: string;
    kind: 'cash' | 'bank';
    account_no: string | null;
    is_active: boolean;
    balance: number;
};

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

export default function BankAccounts({
    accounts,
    totals,
}: {
    accounts: MoneyAccountRow[];
    totals: { cash: number; bank: number };
}) {
    const { can } = usePermissions();
    const canManage = can('accounting.account.manage');
    const [adding, setAdding] = useState<'cash' | 'bank' | null>(null);
    const [editing, setEditing] = useState<MoneyAccountRow | null>(null);

    const section = (kind: 'cash' | 'bank') => {
        const rows = accounts.filter((a) => a.kind === kind);
        const Icon = kind === 'cash' ? Banknote : Landmark;

        return (
            <div className="grid gap-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="flex items-center gap-2 text-lg font-semibold">
                        <Icon className="size-5 text-indigo-500" />
                        {kind === 'cash' ? 'Cash (Naqdi)' : 'Bank Accounts'}
                    </h2>
                    {canManage && (
                        <Button
                            variant="outline"
                            className="h-11 md:h-9"
                            onClick={() => setAdding(kind)}
                        >
                            <Plus className="size-4" />{' '}
                            {kind === 'cash'
                                ? 'Naya Cash Khata'
                                : 'Naya Bank Account'}
                        </Button>
                    )}
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    {rows.length === 0 && (
                        <p className="text-muted-foreground text-sm">
                            Abhi koi{' '}
                            {kind === 'cash' ? 'cash khata' : 'bank account'}{' '}
                            nahi.
                        </p>
                    )}
                    {rows.map((a) => (
                        <div
                            key={a.id}
                            className={`bg-card flex items-start justify-between gap-3 rounded-2xl border p-4 shadow-sm ${a.is_active ? '' : 'opacity-60'}`}
                        >
                            <div className="min-w-0">
                                <div className="truncate font-semibold">
                                    {a.name}
                                </div>
                                <div className="text-muted-foreground text-xs">
                                    {a.account_no
                                        ? `A/C ${a.account_no}`
                                        : `Code ${a.code}`}
                                    {!a.is_active && ' · Band'}
                                </div>
                                <div
                                    className={`mt-2 font-mono text-xl font-bold tabular-nums ${a.balance < 0 ? 'text-rose-600' : ''}`}
                                >
                                    {money(a.balance)}
                                </div>
                            </div>
                            {canManage && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className="h-11 md:h-8"
                                    onClick={() => setEditing(a)}
                                >
                                    <Pencil className="size-4" /> Badlein
                                </Button>
                            )}
                        </div>
                    ))}
                </div>
            </div>
        );
    };

    return (
        <>
            <Head title="Bank aur Cash" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div
                    className="relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={gradient('#1e3a8a', '#4f46e5')}
                >
                    <Landmark className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative">
                        <h1 className="text-3xl font-bold tracking-tight">
                            Bank aur Cash
                        </h1>
                        <p className="mt-1 text-sm text-indigo-100/80">
                            Aap ke bank accounts aur cash — kis mein kitna paisa
                            hai.
                        </p>
                        <div className="mt-4 grid max-w-md grid-cols-2 gap-3">
                            <div className="rounded-xl bg-white/15 p-3">
                                <div className="text-xs text-white/80">
                                    Cash mein
                                </div>
                                <div className="font-mono text-xl font-bold tabular-nums">
                                    {money(totals.cash)}
                                </div>
                            </div>
                            <div className="rounded-xl bg-white/15 p-3">
                                <div className="text-xs text-white/80">
                                    Bank mein
                                </div>
                                <div className="font-mono text-xl font-bold tabular-nums">
                                    {money(totals.bank)}
                                </div>
                            </div>
                        </div>
                        {can('purchase.payment.manage') && (
                            <Button
                                asChild
                                className="mt-4 h-11 gap-2 bg-white text-indigo-900 hover:bg-indigo-50 md:h-10"
                            >
                                <Link href="/transfer">
                                    <ArrowRightLeft className="size-4" /> Cash
                                    bank mein jama / bank se nikala
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                <ScreenHelp>
                    Har bank account yahan alag likhein (maslan HBL, Meezan).
                    Phir Nai Kharcha, Paisa Aaya / Diya, Nai Bikri, Nai Khareed
                    aur Tankhwa par "Bank" dabane se poochha jayega ke{' '}
                    <b>kaunsa bank account</b>. Pehle se bana "Bank Accounts"
                    khata "Badlein" se apne bank ka naam de sakte hain.
                </ScreenHelp>

                {section('bank')}
                {section('cash')}
            </div>

            {adding && (
                <MoneyAccountDialog
                    key={`new-${adding}`}
                    kind={adding}
                    onClose={() => setAdding(null)}
                />
            )}
            {editing && (
                <MoneyAccountDialog
                    key={editing.id}
                    kind={editing.kind}
                    account={editing}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function MoneyAccountDialog({
    kind,
    account,
    onClose,
}: {
    kind: 'cash' | 'bank';
    account?: MoneyAccountRow;
    onClose: () => void;
}) {
    const form = useForm({
        kind,
        name: account?.name ?? '',
        account_no: account?.account_no ?? '',
        is_active: account?.is_active ?? true,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };

        if (account) {
            form.put(`/bank-accounts/${account.id}`, options);
        } else {
            form.post('/bank-accounts', options);
        }
    };

    const what = kind === 'cash' ? 'cash khata' : 'bank account';

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {account
                                ? `${account.name} — badlein`
                                : `Naya ${what}`}
                        </DialogTitle>
                        <DialogDescription>
                            {kind === 'cash'
                                ? 'Maslan: "Factory ka cash", "Office ka cash" — har gulla alag.'
                                : 'Jis bank mein account hai us ka naam — maslan "HBL", "Meezan Bank".'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-1.5">
                        <Label htmlFor="ma-name">Naam</Label>
                        <Input
                            id="ma-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            className="h-11 md:h-9"
                            autoFocus={!account}
                        />
                        {form.errors.name && (
                            <p className="text-destructive text-xs">
                                {form.errors.name}
                            </p>
                        )}
                    </div>
                    {kind === 'bank' && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="ma-no">
                                Account number{' '}
                                <span className="text-muted-foreground font-normal">
                                    (zaroori nahi)
                                </span>
                            </Label>
                            <Input
                                id="ma-no"
                                value={form.data.account_no}
                                onChange={(e) =>
                                    form.setData('account_no', e.target.value)
                                }
                                placeholder="Aakhri 4 hindse kaafi hain"
                                className="h-11 md:h-9"
                            />
                        </div>
                    )}
                    {account && (
                        <label className="flex min-h-11 items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.is_active}
                                onCheckedChange={(v) =>
                                    form.setData('is_active', v === true)
                                }
                            />
                            Chalu hai
                            <span className="text-muted-foreground text-xs">
                                (band karne par yeh chunne ki list se hat
                                jayega)
                            </span>
                        </label>
                    )}
                    {form.errors.is_active && (
                        <p className="text-destructive text-xs">
                            {form.errors.is_active}
                        </p>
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
                            Save Karein
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
