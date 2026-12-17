import { Link, router } from '@inertiajs/react';
import { Pencil, Plus, Undo2, type LucideIcon } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { EmptyState } from '@/components/empty-state';
import { Pagination, type Paginated } from '@/components/pagination';
import { ScreenHelp } from '@/components/screen-help';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { money } from '@/lib/format';

/** One Nai Kharcha / Tankhwa Dein entry, as MoneyEntries sends it. */
export type MoneyEntryRow = {
    id: number;
    number: string;
    date: string;
    amount: number;
    paid_from: string | null;
    reversed_by: string | null;
    /** Main line ("Kiraya (Rent)" / the mulazim's name). */
    title: string;
    /** Smaller second line (who it was paid to / which month). */
    subtitle?: string | null;
    /** Changed with "Badlein": the number of the corrected entry. */
    replaced_by?: string | null;
    /** This entry is the corrected one: the number it replaced. */
    replaces?: string | null;
};

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

/**
 * The shared list behind "Saare Kharchay" and "Di gayi Tankhwa": a date range
 * (this month by default), the total that still stands, every entry with
 * "Galti? Wapas karein" (and "Badlein" where the screen offers it), and a big
 * button to add a new one.
 */
export function MoneyEntryList({
    heading,
    kicker,
    help,
    icon: Icon,
    colors,
    path,
    rows,
    total,
    filters,
    titleHeader,
    newHref,
    newLabel,
    emptyTitle,
    emptyHint,
    canUndo,
    undoUrl,
    undoTitle,
    undoBody,
    editUrl,
}: {
    heading: string;
    kicker: string;
    help: string;
    icon: LucideIcon;
    colors: [string, string];
    /** This screen's URL, for the date filter. */
    path: string;
    rows: Paginated<MoneyEntryRow>;
    total: number;
    filters: { from: string; to: string };
    titleHeader: string;
    newHref: string;
    newLabel: string;
    emptyTitle: string;
    emptyHint: string;
    canUndo: boolean;
    undoUrl: (row: MoneyEntryRow) => string;
    undoTitle: (row: MoneyEntryRow) => string;
    undoBody: (row: MoneyEntryRow) => string;
    /** Where "Badlein" opens an entry; omit when entries can only be undone. */
    editUrl?: (row: MoneyEntryRow) => string;
}) {
    const confirm = useConfirm();
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);

    const apply = (e: FormEvent) => {
        e.preventDefault();
        router.get(path, { from, to }, { preserveState: true });
    };

    const undo = async (row: MoneyEntryRow) => {
        if (
            await confirm({
                title: undoTitle(row),
                body: undoBody(row),
                confirmLabel: 'Haan, wapas karein',
                cancelLabel: 'Nahi',
                destructive: true,
            })
        ) {
            router.post(undoUrl(row), {}, { preserveScroll: true });
        }
    };

    return (
        <div className="flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6">
            <div
                className="relative overflow-hidden rounded-2xl p-5 text-white shadow-lg md:p-6"
                style={gradient(colors[0], colors[1])}
            >
                <Icon className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                <div className="relative flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="text-xs font-medium tracking-widest text-white/75 uppercase">
                            {kicker}
                        </div>
                        <h1 className="mt-1 text-3xl font-bold tracking-tight">
                            {heading}
                        </h1>
                        <p className="mt-1 text-sm text-white/80">
                            Is muddat ka kul:{' '}
                            <span className="font-mono text-lg font-semibold tabular-nums">
                                Rs {money(total)}
                            </span>
                        </p>
                    </div>
                    <Button
                        asChild
                        className="h-11 bg-white text-slate-800 hover:bg-white/90"
                    >
                        <Link href={newHref}>
                            <Plus className="size-4" /> {newLabel}
                        </Link>
                    </Button>
                </div>
            </div>

            <ScreenHelp>{help}</ScreenHelp>

            <form
                onSubmit={apply}
                className="flex flex-wrap items-end gap-3 rounded-xl border p-3"
            >
                <div className="grid gap-1">
                    <Label htmlFor="from">Is tareekh se</Label>
                    <Input
                        id="from"
                        type="date"
                        className="h-11 md:h-9"
                        value={from}
                        onChange={(e) => setFrom(e.target.value)}
                    />
                </div>
                <div className="grid gap-1">
                    <Label htmlFor="to">Is tareekh tak</Label>
                    <Input
                        id="to"
                        type="date"
                        className="h-11 md:h-9"
                        value={to}
                        onChange={(e) => setTo(e.target.value)}
                    />
                </div>
                <Button type="submit" variant="outline" className="h-11 md:h-9">
                    Dikhayein
                </Button>
            </form>

            <div className="overflow-x-auto rounded-xl border">
                <table className="w-full text-sm" data-phone-cards>
                    <thead className="bg-muted/50 text-muted-foreground">
                        <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                            <th className="w-28">Tareekh</th>
                            <th>{titleHeader}</th>
                            <th className="w-36">Kahan se diya</th>
                            <th className="w-36 text-right">Raqam</th>
                            <th className="w-28">Voucher</th>
                            <th
                                className={`${editUrl ? 'w-48' : 'w-32'} text-right`}
                            >
                                <span className="sr-only">Galti?</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {rows.data.length === 0 && (
                            <tr>
                                <td colSpan={6}>
                                    <EmptyState
                                        icon={Icon}
                                        title={emptyTitle}
                                        hint={emptyHint}
                                        actionLabel={newLabel}
                                        actionHref={newHref}
                                    />
                                </td>
                            </tr>
                        )}
                        {rows.data.map((r) => (
                            <tr
                                key={r.id}
                                className={`[&>td]:px-4 [&>td]:py-2.5 ${r.reversed_by ? 'text-muted-foreground' : 'hover:bg-muted/40'}`}
                            >
                                <td className="tabular-nums">{r.date}</td>
                                <td>
                                    <span
                                        className={`font-medium ${r.reversed_by ? 'line-through' : ''}`}
                                    >
                                        {r.title}
                                    </span>
                                    {r.reversed_by && r.replaced_by && (
                                        <Badge
                                            variant="secondary"
                                            className="ml-2 bg-amber-500/15 text-amber-700 dark:text-amber-400"
                                        >
                                            Badal diya → {r.replaced_by}
                                        </Badge>
                                    )}
                                    {r.reversed_by && !r.replaced_by && (
                                        <Badge
                                            variant="secondary"
                                            className="ml-2 bg-rose-500/15 text-rose-600 dark:text-rose-400"
                                        >
                                            Wapas ({r.reversed_by})
                                        </Badge>
                                    )}
                                    {!r.reversed_by && r.replaces && (
                                        <Badge
                                            variant="secondary"
                                            className="ml-2 bg-emerald-500/15 text-emerald-700 dark:text-emerald-400"
                                        >
                                            Theek kiya ({r.replaces} ki jagah)
                                        </Badge>
                                    )}
                                    {r.subtitle && (
                                        <span className="text-muted-foreground block text-xs">
                                            {r.subtitle}
                                        </span>
                                    )}
                                </td>
                                <td>{r.paid_from ?? '—'}</td>
                                <td
                                    className={`text-right font-mono font-semibold tabular-nums ${r.reversed_by ? 'line-through' : ''}`}
                                >
                                    {money(r.amount)}
                                </td>
                                <td className="font-mono text-xs">
                                    {r.number}
                                </td>
                                <td className="text-right whitespace-nowrap">
                                    {canUndo && !r.reversed_by && editUrl && (
                                        <Button
                                            asChild
                                            variant="ghost"
                                            size="sm"
                                            title="Raqam, qism, tareekh ya note badlein"
                                        >
                                            <Link href={editUrl(r)}>
                                                <Pencil className="size-3.5" />{' '}
                                                Badlein
                                            </Link>
                                        </Button>
                                    )}
                                    {canUndo && !r.reversed_by && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => undo(r)}
                                            className="text-rose-600 hover:text-rose-700"
                                            title="Galti? Wapas karein"
                                        >
                                            <Undo2 className="size-3.5" /> Wapas
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <Pagination page={rows} />
        </div>
    );
}
