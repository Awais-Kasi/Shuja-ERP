import { Banknote, Landmark, Plus } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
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
import { usePermissions } from '@/hooks/use-permissions';

export type MoneyAccount = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};

const selectClass =
    'border-input bg-background h-11 w-full min-w-0 rounded-md border px-3 py-1 text-sm shadow-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:h-9';

function readCookie(name: string): string {
    const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));

    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * "Cash ya Bank?" — and when Bank, "kaunsa bank account?". Used on every screen
 * where money comes in or goes out (Nai Kharcha, Paisa Aaya / Diya, Nai Bikri,
 * Nai Khareed, Tankhwa, Dihari, Payroll). Two big buttons pick the kind; a
 * list then picks the exact bank account (or cash box, when there is more than
 * one). "+ Naya" adds a bank account on the spot without losing the form.
 */
export function MoneyAccountPicker({
    accounts,
    value,
    onChange,
    label = 'Cash ya Bank?',
    error,
    id = 'account_id',
    disabled = false,
}: {
    accounts: MoneyAccount[];
    value: string;
    onChange: (accountId: string) => void;
    label?: string;
    error?: string;
    id?: string;
    disabled?: boolean;
}) {
    const { can } = usePermissions();
    const canAdd = can('accounting.account.manage');
    const [added, setAdded] = useState<MoneyAccount[]>([]);
    const all = useMemo(
        () => [
            ...accounts,
            ...added.filter((a) => !accounts.some((b) => b.id === a.id)),
        ],
        [accounts, added],
    );
    const cash = all.filter((a) => a.control_type === 'cash');
    const banks = all.filter((a) => a.control_type === 'bank');
    const selected = all.find((a) => String(a.id) === value);

    // Nothing chosen yet (an empty form) → neither button is pressed, so the
    // screen never looks like Cash was picked when no account is set.
    const [kind, setKind] = useState<'cash' | 'bank' | null>(
        selected ? (selected.control_type === 'bank' ? 'bank' : 'cash') : null,
    );
    // The last bank chosen, so Cash → Bank → Cash → Bank comes back to it.
    const [lastBank, setLastBank] = useState<string>(
        selected?.control_type === 'bank' ? value : '',
    );
    const [adding, setAdding] = useState(false);

    // The form may set the account itself (a default, a reset after save).
    useEffect(() => {
        if (selected) {
            setKind(selected.control_type === 'bank' ? 'bank' : 'cash');

            if (selected.control_type === 'bank') {
                setLastBank(String(selected.id));
            }
        }
    }, [selected]);

    const chooseCash = () => {
        setKind('cash');

        if (selected?.control_type !== 'cash' && cash[0]) {
            onChange(String(cash[0].id));
        }
    };

    const chooseBank = () => {
        setKind('bank');

        if (selected?.control_type === 'bank') {
            return;
        }

        const back = banks.find((b) => String(b.id) === lastBank) ?? banks[0];

        if (back) {
            onChange(String(back.id));
        } else {
            onChange('');

            if (canAdd) {
                setAdding(true);
            }
        }
    };

    const toggle = (active: boolean) =>
        `flex h-11 items-center justify-center gap-2 rounded-lg border text-sm font-semibold transition-colors md:h-10 ${
            active
                ? 'border-indigo-500 bg-indigo-50 text-indigo-800 ring-2 ring-indigo-300 dark:bg-indigo-950/40 dark:text-indigo-200'
                : 'hover:bg-muted'
        }`;

    return (
        <div className="grid min-w-0 gap-1.5">
            <Label htmlFor={kind === 'bank' ? id : undefined}>{label}</Label>
            <div className="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    className={toggle(kind === 'cash')}
                    aria-pressed={kind === 'cash'}
                    onClick={chooseCash}
                    disabled={disabled || cash.length === 0}
                >
                    <Banknote className="size-4" /> Cash (Naqdi)
                </button>
                <button
                    type="button"
                    className={toggle(kind === 'bank')}
                    aria-pressed={kind === 'bank'}
                    onClick={chooseBank}
                    disabled={disabled || (banks.length === 0 && !canAdd)}
                >
                    <Landmark className="size-4" /> Bank
                </button>
            </div>

            {kind === 'bank' && (
                <div className="flex items-center gap-2">
                    {banks.length > 0 ? (
                        <select
                            id={id}
                            aria-label="Kaunsa bank account?"
                            className={selectClass}
                            value={
                                selected?.control_type === 'bank' ? value : ''
                            }
                            disabled={disabled}
                            onChange={(e) => {
                                setLastBank(e.target.value);
                                onChange(e.target.value);
                            }}
                        >
                            {selected?.control_type !== 'bank' && (
                                <option value="">Bank account chunein…</option>
                            )}
                            {banks.map((b) => (
                                <option key={b.id} value={String(b.id)}>
                                    {b.name}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <p className="text-muted-foreground flex-1 text-sm">
                            Abhi koi bank account nahi bana.
                        </p>
                    )}
                    {canAdd && (
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 shrink-0 gap-1 px-3 md:h-9"
                            onClick={() => setAdding(true)}
                            disabled={disabled}
                        >
                            <Plus className="size-4" /> Naya
                        </Button>
                    )}
                </div>
            )}

            {kind === 'cash' && cash.length > 1 && (
                <select
                    id={id}
                    aria-label="Kaunsa cash khata?"
                    className={selectClass}
                    value={selected?.control_type === 'cash' ? value : ''}
                    disabled={disabled}
                    onChange={(e) => onChange(e.target.value)}
                >
                    {cash.map((c) => (
                        <option key={c.id} value={String(c.id)}>
                            {c.name}
                        </option>
                    ))}
                </select>
            )}

            {error && <p className="text-destructive text-xs">{error}</p>}

            {adding && (
                <NewBankDialog
                    onClose={() => setAdding(false)}
                    onCreated={(account) => {
                        setAdded((list) => [...list, account]);
                        setKind('bank');
                        setLastBank(String(account.id));
                        onChange(String(account.id));
                        setAdding(false);
                    }}
                />
            )}
        </div>
    );
}

/** "+ Naya bank account" — JSON create, so the half-filled form stays. */
function NewBankDialog({
    onClose,
    onCreated,
}: {
    onClose: () => void;
    onCreated: (account: MoneyAccount) => void;
}) {
    const [name, setName] = useState('');
    const [accountNo, setAccountNo] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    const submit = async () => {
        if (!name.trim()) {
            setError('Bank ka naam likhein.');

            return;
        }

        setSaving(true);
        setError('');

        try {
            const res = await fetch('/bank-accounts/quick', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    kind: 'bank',
                    name: name.trim(),
                    account_no: accountNo.trim(),
                }),
            });

            if (res.status === 422) {
                const body = (await res.json()) as {
                    errors?: Record<string, string[]>;
                };
                setError(
                    Object.values(body.errors ?? {})[0]?.[0] ??
                        'Yeh naam theek nahi.',
                );
                setSaving(false);

                return;
            }

            if (!res.ok) {
                setError('Nahi ban saka. Dobara koshish karein.');
                setSaving(false);

                return;
            }

            onCreated((await res.json()) as MoneyAccount);
        } catch {
            setError('Nahi ban saka. Internet check karein.');
            setSaving(false);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>Naya bank account</DialogTitle>
                    <DialogDescription>
                        Jis bank mein aap ka account hai us ka naam likhein —
                        phir har jagah yeh chuna ja sakega.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="nb-name">Bank ka naam</Label>
                        <Input
                            id="nb-name"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    void submit();
                                }
                            }}
                            placeholder="Maslan: HBL, Meezan Bank"
                            className="h-11 md:h-9"
                            autoFocus
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="nb-no">
                            Account number{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="nb-no"
                            value={accountNo}
                            onChange={(e) => setAccountNo(e.target.value)}
                            placeholder="Aakhri 4 hindse kaafi hain"
                            className="h-11 md:h-9"
                        />
                    </div>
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
