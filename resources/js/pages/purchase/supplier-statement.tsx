import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, MessageCircle } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { PhoneLink } from '@/components/phone-link';
import { ScreenHelp } from '@/components/screen-help';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAppMode } from '@/hooks/use-app-mode';
import { money, whatsappUrl } from '@/lib/format';
import { journalTypeLabel } from '@/lib/labels';

type Party = { id: number; code: string; name: string; phone?: string | null };
type Row = {
    date: string;
    journal_id: number;
    voucher: string | null;
    type: string | null;
    detail: string;
    /** The bill / payment / return this row came from (null = nothing to open). */
    url: string | null;
    debit: number;
    credit: number;
    balance: number;
};

export default function SupplierStatement({
    party,
    opening,
    rows,
    closing,
    totalDebit,
    totalCredit,
    from,
    to,
}: {
    party: Party;
    opening: number;
    rows: Row[];
    closing: number;
    totalDebit: number;
    totalCredit: number;
    from: string | null;
    to: string | null;
}) {
    const [f, setF] = useState(from ?? '');
    const [t, setT] = useState(to ?? '');
    const { mode } = useAppMode();
    const simple = mode === 'simple';
    const company =
        (usePage().props as { tenant?: { current?: { name?: string } } }).tenant
            ?.current?.name ?? '';
    const self = `/purchase/supplier-ledger/${party.id}`;

    const apply = (e: FormEvent) => {
        e.preventDefault();
        router.get(
            self,
            { from: f || undefined, to: t || undefined },
            { preserveState: true },
        );
    };

    // Simple mode opens the bill / payment itself; Full mode keeps the voucher.
    const target = (r: Row) =>
        simple ? r.url : `/accounting/journals/${r.journal_id}`;
    const detailText = (r: Row) => {
        const label = journalTypeLabel(r.type);
        if (!r.detail) return label;
        return r.type === 'reversal' ? `${label} — ${r.detail}` : r.detail;
    };

    // Debit = we paid (or returned goods); credit = their bill.
    const closingLine =
        closing > 0.005
            ? `Ab tak humne aap ko dena hai: Rs ${money(closing)}`
            : closing < -0.005
              ? `Humara advance (peshgi) aap ke paas: Rs ${money(-closing)}`
              : 'Hisaab barabar hai — koi baqaya nahi.';
    const waText = [
        `Assalam o Alaikum ${party.name},`,
        `Humare khate ka hisaab${from || to ? ` (${from ?? 'shuru'} se ${to ?? 'aaj'} tak)` : ''}:`,
        from ? `Pichla baqaya: Rs ${money(opening)}` : '',
        closingLine,
        `Shukriya.${company ? ` — ${company}` : ''}`,
    ]
        .filter(Boolean)
        .join('\n');

    return (
        <>
            <Head title={`${party.name} ka Khata`} />
            <div className="flex h-full flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        asChild
                        variant="ghost"
                        size="icon"
                        className="size-11 md:size-9"
                    >
                        <Link
                            href="/purchase/supplier-ledger"
                            aria-label="Wapas"
                            title="Wapas"
                        >
                            <ArrowLeft className="size-4" />
                        </Link>
                    </Button>
                    <div className="min-w-0">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {party.name} ka Khata
                        </h1>
                        <p className="text-muted-foreground flex flex-wrap items-center gap-x-2 text-sm">
                            <span>
                                Supplier ka Khata{' '}
                                <span className="font-mono text-xs">
                                    {party.code}
                                </span>
                            </span>
                            <span className="no-print">
                                <PhoneLink
                                    phone={party.phone}
                                    showWhatsapp={false}
                                />
                            </span>
                        </p>
                    </div>
                    <a
                        href={whatsappUrl(party.phone, waText)}
                        target="_blank"
                        rel="noopener noreferrer"
                        title="Yeh hisaab supplier ko WhatsApp par bhejein"
                        className="no-print inline-flex min-h-11 items-center gap-1.5 rounded-lg bg-emerald-500/10 px-3 py-2 text-sm font-medium text-emerald-700 hover:bg-emerald-500/20 sm:ml-auto md:min-h-9 dark:text-emerald-400"
                    >
                        <MessageCircle className="size-4" /> Khata bhejein
                    </a>
                </div>

                <ScreenHelp>
                    Yeh is supplier ka poora <b>khata</b> hai — har bill aur har
                    paisa jo aap ne diya, sath mein chalta hua baqaya.{' '}
                    <b>Khata bhejein</b> se yeh hisaab supplier ko WhatsApp par
                    bhej dein.{' '}
                    {simple
                        ? 'Kisi row par click karein to us ka bill ya raseed khul jati hai.'
                        : 'Kisi row par click karein to us ka voucher khul jata hai.'}
                </ScreenHelp>

                <form
                    onSubmit={apply}
                    className="no-print flex flex-wrap items-end gap-3"
                >
                    <div className="grid gap-1.5">
                        <Label htmlFor="from" className="text-xs">
                            Se
                        </Label>
                        <Input
                            id="from"
                            type="date"
                            value={f}
                            onChange={(e) => setF(e.target.value)}
                            className="h-11 w-40 md:h-9"
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="to" className="text-xs">
                            Tak
                        </Label>
                        <Input
                            id="to"
                            type="date"
                            value={t}
                            onChange={(e) => setT(e.target.value)}
                            className="h-11 w-40 md:h-9"
                        />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        className="h-11 md:h-9"
                    >
                        Dikhayein
                    </Button>
                    {(from || to) && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="h-11 md:h-9"
                            onClick={() => router.get(self)}
                        >
                            Saaf karein
                        </Button>
                    )}
                </form>

                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs">
                            Pichla Baqaya
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {money(opening)}
                        </div>
                    </div>
                    <div className="rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs">
                            Lain-dain
                        </div>
                        <div className="mt-1 font-mono text-lg tabular-nums">
                            {rows.length}
                        </div>
                    </div>
                    <div className="bg-muted/30 rounded-xl border p-4">
                        <div className="text-muted-foreground text-xs">
                            {closing < -0.005
                                ? 'Humara Advance (peshgi)'
                                : 'Ab tak Dena hai'}
                        </div>
                        <div
                            className={`mt-1 font-mono text-lg font-semibold tabular-nums ${closing < -0.005 ? 'text-emerald-600 dark:text-emerald-400' : ''}`}
                        >
                            {money(Math.abs(closing))}
                        </div>
                    </div>
                </div>

                {/* Phone: one card per entry */}
                <div className="space-y-2 md:hidden print:hidden">
                    <div className="bg-muted/20 flex justify-between rounded-xl border px-3 py-2 text-sm">
                        <span className="text-muted-foreground">
                            Pichla Baqaya
                        </span>
                        <span className="font-mono tabular-nums">
                            {money(opening)}
                        </span>
                    </div>
                    {rows.length === 0 && (
                        <div className="text-muted-foreground rounded-xl border px-4 py-8 text-center text-sm">
                            In tareekhon mein koi lain-dain nahi.
                        </div>
                    )}
                    {rows.map((r, i) => {
                        const href = target(r);
                        const body = (
                            <>
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <div className="truncate text-sm font-medium">
                                            {detailText(r)}
                                        </div>
                                        <div className="text-muted-foreground text-xs tabular-nums">
                                            {r.date} · {r.voucher ?? '—'}
                                        </div>
                                    </div>
                                    <div className="text-right">
                                        <div className="text-muted-foreground text-xs">
                                            Baqaya
                                        </div>
                                        <div className="font-mono font-semibold tabular-nums">
                                            {money(r.balance)}
                                        </div>
                                    </div>
                                </div>
                                <div className="mt-1 flex justify-between gap-3 text-xs">
                                    {r.debit ? (
                                        <span className="text-emerald-700 dark:text-emerald-400">
                                            Paisa diya:{' '}
                                            <span className="font-mono tabular-nums">
                                                {money(r.debit)}
                                            </span>
                                        </span>
                                    ) : (
                                        <span />
                                    )}
                                    {r.credit ? (
                                        <span>
                                            Maal liya (Bill):{' '}
                                            <span className="font-mono tabular-nums">
                                                {money(r.credit)}
                                            </span>
                                        </span>
                                    ) : null}
                                </div>
                            </>
                        );
                        return href ? (
                            <Link
                                key={i}
                                href={href}
                                className="bg-card hover:bg-muted/40 block rounded-xl border p-3"
                            >
                                {body}
                            </Link>
                        ) : (
                            <div
                                key={i}
                                className="bg-card rounded-xl border p-3"
                            >
                                {body}
                            </div>
                        );
                    })}
                    <div className="bg-muted/40 space-y-1 rounded-xl border px-3 py-2 text-sm font-semibold">
                        <div className="flex justify-between">
                            <span>Kul Paisa diya</span>
                            <span className="font-mono tabular-nums">
                                {money(totalDebit)}
                            </span>
                        </div>
                        <div className="flex justify-between">
                            <span>Kul Maal liya (Bill)</span>
                            <span className="font-mono tabular-nums">
                                {money(totalCredit)}
                            </span>
                        </div>
                        <div className="flex justify-between border-t pt-1">
                            <span>Baqaya</span>
                            <span className="font-mono tabular-nums">
                                {money(closing)}
                            </span>
                        </div>
                    </div>
                </div>

                {/* Computer: table */}
                <div className="hidden overflow-x-auto rounded-xl border md:block print:block">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:font-medium">
                                <th className="w-28 text-left">Tareekh</th>
                                <th className="w-28 text-left">Voucher</th>
                                <th className="text-left">Tafseel</th>
                                <th className="w-32 text-right">Paisa diya</th>
                                <th className="w-36 text-right">
                                    Maal liya (Bill)
                                </th>
                                <th className="w-36 text-right">Baqaya</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            <tr className="bg-muted/20 font-medium [&>td]:px-4 [&>td]:py-2">
                                <td
                                    colSpan={5}
                                    className="text-muted-foreground"
                                >
                                    Pichla Baqaya
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(opening)}
                                </td>
                            </tr>
                            {rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        In tareekhon mein koi lain-dain nahi.
                                    </td>
                                </tr>
                            )}
                            {rows.map((r, i) => {
                                const href = target(r);
                                return (
                                    <tr
                                        key={i}
                                        onClick={
                                            href
                                                ? () => router.visit(href)
                                                : undefined
                                        }
                                        className={`[&>td]:px-4 [&>td]:py-2 ${href ? 'hover:bg-muted/40 cursor-pointer' : ''}`}
                                    >
                                        <td className="tabular-nums">
                                            {r.date}
                                        </td>
                                        <td className="font-mono text-xs">
                                            {r.voucher ?? '—'}
                                        </td>
                                        <td>{detailText(r)}</td>
                                        <td className="text-right font-mono tabular-nums">
                                            {r.debit ? money(r.debit) : '—'}
                                        </td>
                                        <td className="text-right font-mono tabular-nums">
                                            {r.credit ? money(r.credit) : '—'}
                                        </td>
                                        <td className="text-right font-mono tabular-nums">
                                            {money(r.balance)}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                        <tfoot className="border-t-2 font-semibold">
                            <tr className="[&>td]:px-4 [&>td]:py-3">
                                <td colSpan={3} className="text-right">
                                    Kul
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalDebit)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(totalCredit)}
                                </td>
                                <td className="text-right font-mono tabular-nums">
                                    {money(closing)}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p className="text-muted-foreground text-xs">
                    Baqaya = jo aap ne supplier ko abhi dena hai. Minus (−) ka
                    matlab aap ka advance (peshgi) supplier ke paas jama hai.{' '}
                    {simple
                        ? 'Kisi row par click karein to us ka bill ya raseed khul jati hai.'
                        : 'Kisi row par click karein to us ka voucher khul jata hai.'}
                </p>
            </div>
        </>
    );
}
