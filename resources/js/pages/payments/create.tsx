import { Head, router, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    Banknote,
    ChevronDown,
    ChevronUp,
    HandCoins,
    Wand2,
} from 'lucide-react';
import { type FormEvent, useMemo, useState } from 'react';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAppMode } from '@/hooks/use-app-mode';
import { money } from '@/lib/format';

type Party = { id: number; code: string; name: string; is_active?: boolean };
type CashAccount = {
    id: number;
    code: string;
    name: string;
    control_type: string;
};
type Doc = {
    id: number;
    party_id: number;
    number: string;
    date: string;
    currency: string;
    total: number;
    outstanding: number;
};

const selectClass =
    'border-input bg-background h-11 w-full rounded-md border px-3 py-1 text-base shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:h-9 md:text-sm';

const round4 = (n: number) => Math.round(n * 10000) / 10000;

/** Fields shown with their own error line; anything else goes in the red box. */
const FIELD_KEYS = [
    'party_id',
    'account_id',
    'payment_date',
    'amount',
    'currency',
    'fx_rate',
    'reference',
    'memo',
];

export default function CreatePayment({
    direction,
    parties,
    accounts,
    openDocuments,
    partyBalances,
    today,
    baseCurrency,
    currencies,
    rates,
    preselectParty,
}: {
    direction: string;
    parties: Party[];
    accounts: CashAccount[];
    openDocuments: Doc[];
    partyBalances: Record<string, number>;
    today: string;
    baseCurrency: string;
    currencies: string[];
    rates: Record<string, number>;
    preselectParty: number | null;
}) {
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const receipt = direction === 'receive';
    const base = receipt ? '/sales/receipts' : '/purchase/payments';
    const cfg = receipt
        ? {
              screen: 'Paisa Aaya',
              title: 'Gahak se Paisa Aaya',
              party: 'Gahak',
              pick: 'Gahak chunein',
              account: 'Paisa kahan aaya?',
              due: 'Is gahak se lena baqi',
              pickFirst: 'Pehle gahak chunein — us ke baqi bill yahan aayenge.',
              Icon: HandCoins,
              color: 'text-emerald-600',
          }
        : {
              screen: 'Paisa Diya',
              title: 'Supplier ko Paisa Diya',
              party: 'Supplier',
              pick: 'Supplier chunein',
              account: 'Paisa kahan se diya?',
              due: 'Is supplier ko dena baqi',
              pickFirst:
                  'Pehle supplier chunein — us ke baqi bill yahan aayenge.',
              Icon: Banknote,
              color: 'text-rose-600',
          };

    // Cash is the everyday default; fall back to the first bank account.
    const defaultAccount =
        accounts.find((a) => a.control_type === 'cash') ?? accounts[0];

    const [alloc, setAlloc] = useState<Record<number, string>>({});
    // Untouched table = the server settles the oldest bills first by itself.
    const [touched, setTouched] = useState(false);
    // Closed by default in Simple mode, open in Full — until the user toggles it.
    const [openChoice, setOpenChoice] = useState<boolean | null>(null);
    const allocOpen = openChoice ?? !simple;

    const form = useForm({
        party_id: preselectParty ? String(preselectParty) : '',
        account_id: defaultAccount ? String(defaultAccount.id) : '',
        payment_date: today,
        amount: '',
        currency: baseCurrency,
        fx_rate: '1',
        reference: '',
        memo: '',
    });

    // Simple mode never shows the currency / rate fields: like a one-currency
    // business, everything is in the base currency at rate 1.
    const multiCurrency = !simple && currencies.length > 1;
    const currency = multiCurrency ? form.data.currency : baseCurrency;
    const isForeign = currency !== baseCurrency;
    const fxRate = parseFloat(form.data.fx_rate) || 0;
    const amount = parseFloat(form.data.amount) || 0;
    const sym = (c: string) => (c === baseCurrency ? 'Rs' : c);

    // Two parties with the same name get their code added so the right one is picked.
    const duplicateNames = useMemo(() => {
        const seen = new Set<string>();
        const dup = new Set<string>();
        for (const p of parties) {
            const key = p.name.trim().toLowerCase();
            if (seen.has(key)) dup.add(key);
            seen.add(key);
        }
        return dup;
    }, [parties]);
    // A switched-off party still shows when money is still due, marked "(band)".
    const partyLabel = (p: Party) =>
        (!simple
            ? `${p.code} — ${p.name}`
            : duplicateNames.has(p.name.trim().toLowerCase())
              ? `${p.name} (${p.code})`
              : p.name) + (p.is_active === false ? ' (band)' : '');
    const accountLabel = (a: CashAccount) =>
        simple
            ? `${a.name} (${a.control_type === 'cash' ? 'Cash' : 'Bank'})`
            : `${a.code} — ${a.name}`;

    const partyDocs = useMemo(
        () =>
            openDocuments.filter(
                (d) => String(d.party_id) === form.data.party_id,
            ),
        [openDocuments, form.data.party_id],
    );
    // Only documents in the payment currency can be settled (each clears at its own booking rate).
    const docs = useMemo(
        () => partyDocs.filter((d) => d.currency === currency),
        [partyDocs, currency],
    );
    // What the party still owes / is owed, per currency (just Rs for most businesses).
    const dueByCurrency = useMemo(() => {
        const m = new Map<string, { sum: number; count: number }>();
        for (const d of partyDocs) {
            const cur = m.get(d.currency) ?? { sum: 0, count: 0 };
            m.set(d.currency, {
                sum: round4(cur.sum + d.outstanding),
                count: cur.count + 1,
            });
        }
        return [...m.entries()];
    }, [partyDocs]);
    const dueInCurrency = round4(docs.reduce((s, d) => s + d.outstanding, 0));
    // The Khata balance (same as Udhaar) in the base currency: positive = baqi,
    // negative = advance. Returns/advances lower it without touching the bills.
    const khata = form.data.party_id
        ? (partyBalances[form.data.party_id] ?? 0)
        : 0;
    const hasForeignBills = dueByCurrency.some(([cur]) => cur !== baseCurrency);
    // "Poora baqi" fills what the Khata says is due; for a foreign-currency
    // payment only that currency's open bills can be settled.
    const fullDue = isForeign ? dueInCurrency : round4(Math.max(0, khata));

    // The same oldest-first split the server makes when the table is untouched.
    const autoPlan = useMemo(() => {
        let left = amount;
        const next: Record<number, number> = {};
        for (const d of docs) {
            if (left <= 0.0001) break;
            const take = round4(Math.min(left, d.outstanding));
            if (take <= 0.0001) continue;
            next[d.id] = take;
            left = round4(left - take);
        }
        return next;
    }, [docs, amount]);

    const manualTotal = Object.values(alloc).reduce(
        (s, v) => s + (parseFloat(v) || 0),
        0,
    );
    const autoTotal = Object.values(autoPlan).reduce((s, v) => s + v, 0);
    const allocated = round4(touched ? manualTotal : autoTotal);
    const unapplied = round4(amount - allocated);
    const overAllocated = unapplied < -0.0001;

    const setParty = (v: string) => {
        form.setData('party_id', v);
        setAlloc({});
        setTouched(false);
    };
    const pickCurrency = (c: string) => {
        form.setData((d) => ({
            ...d,
            currency: c,
            fx_rate: c === baseCurrency ? '1' : String(rates[c] ?? ''),
        }));
        setAlloc({});
        setTouched(false);
    };
    const setDoc = (id: number, v: string) => {
        setAlloc((a) => ({ ...a, [id]: v }));
        setTouched(true);
    };
    const fillOldestFirst = () => {
        const next: Record<number, string> = {};
        for (const [id, take] of Object.entries(autoPlan)) {
            next[Number(id)] = String(take);
        }
        setAlloc(next);
        setTouched(true);
    };
    const keepAsAdvance = () => {
        setAlloc({});
        setTouched(true);
    };
    const backToAuto = () => {
        setAlloc({});
        setTouched(false);
    };

    const goBack = () => {
        if (window.history.length > 1) {
            window.history.back();
        } else {
            router.visit(base);
        }
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const auto = !touched;
        // transform() returns nothing here — call it on its own, then post.
        form.transform((data) => ({
            ...data,
            // No currency fields on screen (Simple mode) = base currency, rate 1.
            ...(multiCurrency ? {} : { currency: baseCurrency, fx_rate: '1' }),
            auto_allocate: auto,
            allocations: auto
                ? []
                : Object.entries(alloc)
                      .map(([id, a]) => ({
                          id: Number(id),
                          amount: parseFloat(a) || 0,
                      }))
                      .filter((x) => x.amount > 0),
        }));
        form.post(base);
    };

    const errors = form.errors as Record<string, string>;
    const boxErrors = Object.entries(errors)
        .filter(([key, msg]) => msg && !FIELD_KEYS.includes(key))
        .map(([, msg]) => msg);
    const fieldError = (key: string) =>
        errors[key] ? (
            <p className="text-destructive text-xs">{errors[key]}</p>
        ) : null;

    const allocInput = (d: Doc) => (
        <Input
            inputMode="decimal"
            value={alloc[d.id] ?? ''}
            onChange={(e) => setDoc(d.id, e.target.value)}
            className="h-11 text-right font-mono tabular-nums md:h-9"
            placeholder={
                !touched && autoPlan[d.id] ? money(autoPlan[d.id]) : '0.00'
            }
            aria-label={`${d.number} — is bill mein`}
        />
    );

    return (
        <>
            <Head title={cfg.screen} />
            <form
                onSubmit={submit}
                className="mx-auto flex h-full w-full max-w-4xl flex-1 flex-col gap-5 p-4 md:p-6"
            >
                <div>
                    <Button
                        type="button"
                        variant="ghost"
                        className="mb-2 -ml-2 h-11 md:h-9"
                        onClick={goBack}
                    >
                        <ArrowLeft className="size-4" /> Wapas
                    </Button>
                    <div className="flex items-center gap-2">
                        <cfg.Icon className={`size-6 ${cfg.color}`} />
                        <h1 className="text-2xl font-bold tracking-tight">
                            {cfg.title}
                        </h1>
                    </div>
                </div>

                <ScreenHelp>
                    {receipt ? (
                        <>
                            Gahak ne paisa diya? Gahak chunein, raqam likhein
                            aur batayein paisa <b>Cash</b> mein aaya ya{' '}
                            <b>Bank</b> mein — phir{' '}
                            <b>&quot;Paisa Pakka Karein&quot;</b> dabayein.
                            Raqam khud us ke <b>purane bill pehle</b> chukayegi;
                            jo bache woh advance (peshgi) mein jama ho jayega.
                        </>
                    ) : (
                        <>
                            Supplier ko paisa diya? Supplier chunein, raqam
                            likhein aur batayein paisa <b>Cash</b> se diya ya{' '}
                            <b>Bank</b> se — phir{' '}
                            <b>&quot;Paisa Pakka Karein&quot;</b> dabayein.
                            Raqam khud us ke <b>purane bill pehle</b> chukayegi;
                            jo bache woh advance (peshgi) mein jama ho jayega.
                        </>
                    )}
                </ScreenHelp>

                {boxErrors.length > 0 && (
                    <div className="rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
                        <ul className="list-inside list-disc space-y-0.5">
                            {boxErrors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="bg-card grid gap-4 rounded-2xl border p-4 shadow-sm sm:grid-cols-2">
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label htmlFor="party_id">{cfg.party}</Label>
                        <select
                            id="party_id"
                            className={selectClass}
                            value={form.data.party_id}
                            onChange={(e) => setParty(e.target.value)}
                        >
                            <option value="">{cfg.pick}</option>
                            {parties.map((p) => (
                                <option key={p.id} value={String(p.id)}>
                                    {partyLabel(p)}
                                </option>
                            ))}
                        </select>
                        {fieldError('party_id')}
                        {form.data.party_id && (
                            <div className="text-muted-foreground grid gap-0.5 text-sm">
                                <p>
                                    {khata > 0.004 ? (
                                        <>
                                            {cfg.due}:{' '}
                                            <b className="text-foreground font-mono tabular-nums">
                                                {sym(baseCurrency)}{' '}
                                                {money(khata)}
                                            </b>
                                            {partyDocs.length > 0 &&
                                                ` (${partyDocs.length} bill khule)`}
                                        </>
                                    ) : (
                                        <>
                                            {receipt
                                                ? 'Is gahak ka kuch baqi nahi'
                                                : 'Is supplier ka kuch baqi nahi'}
                                            {khata < -0.004 && (
                                                <>
                                                    {' '}
                                                    — pehle se advance (peshgi):{' '}
                                                    <b className="text-foreground font-mono tabular-nums">
                                                        {sym(baseCurrency)}{' '}
                                                        {money(-khata)}
                                                    </b>
                                                </>
                                            )}
                                            {docs.length === 0 &&
                                                '. Yeh raqam advance (peshgi) mein jama hogi.'}
                                        </>
                                    )}
                                </p>
                                {(!simple || hasForeignBills) &&
                                    dueByCurrency.length > 0 && (
                                        <p className="text-xs">
                                            Khule bill:{' '}
                                            {dueByCurrency.map(
                                                ([cur, v], i) => (
                                                    <span key={cur}>
                                                        {i > 0 && ' · '}
                                                        <span className="font-mono tabular-nums">
                                                            {sym(cur)}{' '}
                                                            {money(v.sum)}
                                                        </span>{' '}
                                                        ({v.count} bill)
                                                    </span>
                                                ),
                                            )}
                                        </p>
                                    )}
                            </div>
                        )}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="amount">Raqam ({sym(currency)})</Label>
                        <div className="flex gap-2">
                            <Input
                                id="amount"
                                inputMode="decimal"
                                value={form.data.amount}
                                onChange={(e) =>
                                    form.setData('amount', e.target.value)
                                }
                                className="h-11 text-right font-mono text-lg font-semibold tabular-nums md:h-10"
                                placeholder="0"
                            />
                            {fullDue > 0 && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="h-11 md:h-10"
                                    title="Poori baqi raqam likh dein"
                                    onClick={() =>
                                        form.setData('amount', String(fullDue))
                                    }
                                >
                                    Poora baqi
                                </Button>
                            )}
                        </div>
                        {fieldError('amount')}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="account_id">{cfg.account}</Label>
                        <select
                            id="account_id"
                            className={selectClass}
                            value={form.data.account_id}
                            onChange={(e) =>
                                form.setData('account_id', e.target.value)
                            }
                        >
                            {accounts.length === 0 && (
                                <option value="">
                                    Koi Cash / Bank khata nahi
                                </option>
                            )}
                            {accounts.map((a) => (
                                <option key={a.id} value={String(a.id)}>
                                    {accountLabel(a)}
                                </option>
                            ))}
                        </select>
                        {fieldError('account_id')}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="payment_date">Tareekh</Label>
                        <Input
                            id="payment_date"
                            type="date"
                            value={form.data.payment_date}
                            onChange={(e) =>
                                form.setData('payment_date', e.target.value)
                            }
                            className="h-11 md:h-9"
                        />
                        {fieldError('payment_date')}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="reference">
                            Cheque / Parchi No.{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="reference"
                            value={form.data.reference}
                            onChange={(e) =>
                                form.setData('reference', e.target.value)
                            }
                            className="h-11 md:h-9"
                            placeholder="Cheque ya transfer number (agar ho)"
                        />
                        {fieldError('reference')}
                    </div>

                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label htmlFor="memo">
                            Note{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="memo"
                            value={form.data.memo}
                            onChange={(e) =>
                                form.setData('memo', e.target.value)
                            }
                            className="h-11 md:h-9"
                            placeholder="Koi baat yaad rakhni ho to likhein"
                        />
                        {fieldError('memo')}
                    </div>

                    {multiCurrency && (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="currency">Currency</Label>
                                <select
                                    id="currency"
                                    className={selectClass}
                                    value={form.data.currency}
                                    onChange={(e) =>
                                        pickCurrency(e.target.value)
                                    }
                                >
                                    {currencies.map((c) => (
                                        <option key={c} value={c}>
                                            {c}
                                        </option>
                                    ))}
                                </select>
                                {fieldError('currency')}
                            </div>
                            {isForeign ? (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="fx">
                                        Rate (1 {form.data.currency} ={' '}
                                        {baseCurrency})
                                    </Label>
                                    <Input
                                        id="fx"
                                        inputMode="decimal"
                                        value={form.data.fx_rate}
                                        onChange={(e) =>
                                            form.setData(
                                                'fx_rate',
                                                e.target.value,
                                            )
                                        }
                                        className="h-11 text-right font-mono tabular-nums md:h-9"
                                        placeholder="0.0000"
                                    />
                                    {fieldError('fx_rate')}
                                </div>
                            ) : (
                                <div className="hidden sm:block" />
                            )}
                        </>
                    )}
                </div>

                {/* Which bills — optional; untouched means oldest bills first. */}
                <div className="rounded-2xl border">
                    <button
                        type="button"
                        onClick={() => setOpenChoice(!allocOpen)}
                        aria-expanded={allocOpen}
                        className="hover:bg-muted/40 flex min-h-11 w-full items-center justify-between gap-3 rounded-2xl px-4 py-3 text-left text-sm font-semibold"
                    >
                        <span>
                            Kis bill ka paisa hai?{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </span>
                        {allocOpen ? (
                            <ChevronUp className="size-4" />
                        ) : (
                            <ChevronDown className="size-4" />
                        )}
                    </button>

                    {allocOpen && (
                        <div className="space-y-3 border-t p-4">
                            <p className="text-muted-foreground text-sm">
                                {touched
                                    ? 'Aap khud bata rahe hain kis bill mein kitna lagana hai. Jo raqam kisi bill mein na lage woh advance (peshgi) mein jayegi.'
                                    : 'Kuch na badlein to raqam khud purane bill pehle chukayegi (halki likhi raqam dekhein); jo bache woh advance (peshgi) mein jayegi.'}
                            </p>

                            {form.data.party_id && docs.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="h-11 md:h-9"
                                        disabled={amount <= 0}
                                        onClick={fillOldestFirst}
                                    >
                                        <Wand2 className="size-4" /> Purane bill
                                        pehle chukayein
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="h-11 md:h-9"
                                        onClick={keepAsAdvance}
                                    >
                                        Sab advance mein rakhein
                                    </Button>
                                    {touched && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            className="h-11 md:h-9"
                                            onClick={backToAuto}
                                        >
                                            Khud baantne dein
                                        </Button>
                                    )}
                                </div>
                            )}

                            {!form.data.party_id ? (
                                <p className="text-muted-foreground rounded-xl border border-dashed px-4 py-6 text-center text-sm">
                                    {cfg.pickFirst}
                                </p>
                            ) : docs.length === 0 ? (
                                <p className="text-muted-foreground rounded-xl border border-dashed px-4 py-6 text-center text-sm">
                                    Koi bill baqi nahi — raqam advance (peshgi)
                                    mein jama hogi.
                                </p>
                            ) : (
                                <>
                                    {/* Phone: one card per bill */}
                                    <div className="space-y-2 md:hidden print:hidden">
                                        {docs.map((d) => (
                                            <div
                                                key={d.id}
                                                className="rounded-xl border p-3"
                                            >
                                                <div className="flex items-center justify-between gap-2 text-sm">
                                                    <span className="font-mono font-medium">
                                                        {d.number}
                                                    </span>
                                                    <span className="text-muted-foreground tabular-nums">
                                                        {d.date}
                                                    </span>
                                                </div>
                                                <div className="text-muted-foreground mt-1 flex justify-between text-sm">
                                                    <span>
                                                        Kul:{' '}
                                                        <span className="font-mono tabular-nums">
                                                            {money(d.total)}
                                                        </span>
                                                    </span>
                                                    <span>
                                                        Baqi:{' '}
                                                        <span className="text-foreground font-mono font-semibold tabular-nums">
                                                            {money(
                                                                d.outstanding,
                                                            )}
                                                        </span>
                                                    </span>
                                                </div>
                                                <div className="mt-2 grid gap-1">
                                                    <span className="text-muted-foreground text-xs">
                                                        Is bill mein
                                                    </span>
                                                    {allocInput(d)}
                                                </div>
                                            </div>
                                        ))}
                                    </div>

                                    {/* Computer: table */}
                                    <div className="hidden overflow-x-auto rounded-xl border md:block print:block">
                                        <table className="w-full text-sm">
                                            <thead className="bg-muted/50 text-muted-foreground">
                                                <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                                    <th className="text-left">
                                                        Bill No.
                                                    </th>
                                                    <th className="text-left">
                                                        Tareekh
                                                    </th>
                                                    <th className="text-right">
                                                        Kul
                                                    </th>
                                                    <th className="text-right">
                                                        Baqi
                                                    </th>
                                                    <th className="w-44 text-right">
                                                        Is bill mein
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y">
                                                {docs.map((d) => (
                                                    <tr
                                                        key={d.id}
                                                        className="[&>td]:px-4 [&>td]:py-2"
                                                    >
                                                        <td className="font-mono text-xs">
                                                            {d.number}
                                                        </td>
                                                        <td className="text-xs tabular-nums">
                                                            {d.date}
                                                        </td>
                                                        <td className="text-right font-mono tabular-nums">
                                                            {money(d.total)}
                                                        </td>
                                                        <td className="text-right font-mono tabular-nums">
                                                            {money(
                                                                d.outstanding,
                                                            )}
                                                        </td>
                                                        <td>{allocInput(d)}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </>
                            )}
                        </div>
                    )}
                </div>

                {isForeign && (
                    <p className="text-muted-foreground -mt-2 text-xs">
                        Bill ke din aur aaj ke rate ka farq (nafa ya nuksan)
                        khud hisaab mein lag jayega.
                    </p>
                )}

                {/* Sticky total + the one big button */}
                <div className="bg-card sticky bottom-0 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 shadow-sm">
                    <div className="space-y-0.5 text-sm">
                        <div className="flex items-baseline gap-2">
                            <span className="text-muted-foreground">Raqam</span>
                            <span
                                className={`font-mono text-xl font-bold tabular-nums ${cfg.color}`}
                            >
                                {sym(currency)} {money(amount)}
                            </span>
                        </div>
                        {amount > 0 && form.data.party_id && (
                            <div className="text-muted-foreground text-xs">
                                Billon mein lagi:{' '}
                                <span className="font-mono tabular-nums">
                                    {money(allocated)}
                                </span>{' '}
                                ·{' '}
                                {overAllocated ? (
                                    <span className="font-semibold text-rose-600">
                                        Raqam se zyada baant di!{' '}
                                        <span className="font-mono tabular-nums">
                                            {money(-unapplied)}
                                        </span>
                                    </span>
                                ) : (
                                    <>
                                        Advance (peshgi):{' '}
                                        <span className="font-mono tabular-nums">
                                            {money(unapplied)}
                                        </span>
                                    </>
                                )}
                            </div>
                        )}
                        {isForeign && fxRate > 0 && amount > 0 && (
                            <div className="text-muted-foreground text-xs">
                                ≈ {baseCurrency} mein:{' '}
                                <span className="font-mono tabular-nums">
                                    {money(amount * fxRate)}
                                </span>
                            </div>
                        )}
                    </div>
                    <Button
                        type="submit"
                        className="h-11 gap-2 md:h-9"
                        disabled={
                            form.processing ||
                            !form.data.party_id ||
                            !form.data.account_id ||
                            amount <= 0 ||
                            overAllocated
                        }
                    >
                        <cfg.Icon className="size-4" />
                        {form.processing
                            ? 'Save ho raha hai…'
                            : 'Paisa Pakka Karein'}
                    </Button>
                </div>
            </form>
        </>
    );
}
