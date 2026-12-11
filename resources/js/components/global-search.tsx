import { router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useVisibleNav } from '@/hooks/use-active-nav';
import { usePermissions } from '@/hooks/use-permissions';
import { accountNav, searchScreens, type NavEntry } from '@/lib/nav';
import { cn } from '@/lib/utils';

/** One row. `type` is shown as-is (the server sends e.g. 'Gahak', 'Maal'). */
type Result = {
    type: string;
    label: string;
    sub: string | null;
    href: string;
    icon?: LucideIcon;
};

const SCREEN = 'Screen';

/** Menu screens the user can see now, then account-menu ones (no repeats). */
function screenPool(
    menu: readonly NavEntry[],
    can: (ability: string) => boolean,
): NavEntry[] {
    const { personal, admin } = accountNav(can);
    const seen = new Set<string>();

    return [...menu, ...admin, ...personal].filter((item) => {
        if (seen.has(item.key)) {
            return false;
        }
        seen.add(item.key);

        return true;
    });
}

const typeColor: Record<string, string> = {
    [SCREEN]: 'text-indigo-600 dark:text-indigo-400',
    Gahak: 'text-violet-600 dark:text-violet-400',
    Customer: 'text-violet-600 dark:text-violet-400',
    Supplier: 'text-sky-600 dark:text-sky-400',
    Maal: 'text-amber-600 dark:text-amber-400',
    Item: 'text-amber-600 dark:text-amber-400',
    'Bikri Bill': 'text-emerald-600 dark:text-emerald-400',
    Invoice: 'text-emerald-600 dark:text-emerald-400',
    'Khareed Bill': 'text-rose-600 dark:text-rose-400',
    Bill: 'text-rose-600 dark:text-rose-400',
};

/**
 * Global "Dhoondo" search: type a screen name ("kharcha", "udhaar") or a
 * gahak / supplier / maal / bill, and jump straight to it. Screens come from
 * the menu and the account menu (lib/nav.ts, same permissions + mode) and are
 * listed first.
 */
export function GlobalSearch() {
    const [q, setQ] = useState('');
    const [records, setRecords] = useState<Result[]>([]);
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [highlight, setHighlight] = useState(0);
    const boxRef = useRef<HTMLDivElement>(null);
    const { items } = useVisibleNav();
    const { can } = usePermissions();

    const term = q.trim();
    const screens: Result[] =
        term.length >= 2
            ? searchScreens(term, screenPool(items, can), 5).map((s) => ({
                  type: SCREEN,
                  label: s.label,
                  sub: null,
                  href: s.href,
                  icon: s.icon,
              }))
            : [];
    const results = [...screens, ...records];

    // Debounced server search; a newer keystroke cancels the older request.
    useEffect(() => {
        const text = q.trim();
        setHighlight(0);
        if (text.length < 2) {
            setRecords([]);
            setLoading(false);

            return;
        }
        setLoading(true);
        const ctrl = new AbortController();
        const t = setTimeout(() => {
            fetch(`/search?q=${encodeURIComponent(text)}`, {
                headers: { Accept: 'application/json' },
                signal: ctrl.signal,
            })
                .then((r) => (r.ok ? r.json() : { results: [] }))
                .then((d: { results?: Result[] }) => {
                    setRecords(d.results ?? []);
                    setLoading(false);
                })
                .catch(() => {
                    if (!ctrl.signal.aborted) {
                        setLoading(false);
                    }
                });
        }, 250);

        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
    }, [q]);

    // Close on outside click.
    useEffect(() => {
        const onClick = (e: MouseEvent) => {
            if (boxRef.current && !boxRef.current.contains(e.target as Node)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);

        return () => document.removeEventListener('mousedown', onClick);
    }, []);

    const go = (href: string) => {
        setOpen(false);
        setQ('');
        setRecords([]);
        router.visit(href);
    };

    return (
        <div ref={boxRef} className="no-print relative w-full">
            <div className="relative">
                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                <input
                    type="text"
                    value={q}
                    onChange={(e) => {
                        setQ(e.target.value);
                        setOpen(true);
                    }}
                    onFocus={() => setOpen(true)}
                    onKeyDown={(e) => {
                        if (e.key === 'ArrowDown' && results.length > 0) {
                            e.preventDefault();
                            setOpen(true);
                            setHighlight((h) => (h + 1) % results.length);
                        } else if (e.key === 'ArrowUp' && results.length > 0) {
                            e.preventDefault();
                            setHighlight(
                                (h) => (h - 1 + results.length) % results.length,
                            );
                        } else if (e.key === 'Enter') {
                            const pick = results[highlight] ?? results[0];
                            if (pick) {
                                e.preventDefault();
                                go(pick.href);
                            }
                        } else if (e.key === 'Escape') {
                            setOpen(false);
                        }
                    }}
                    placeholder="Dhoondo: gahak, maal, bill, screen…"
                    aria-label="Dhoondo"
                    autoComplete="off"
                    enterKeyHint="search"
                    className="border-input bg-background focus-visible:ring-ring h-11 w-full rounded-lg border pr-9 pl-8 text-base shadow-sm focus-visible:ring-2 focus-visible:outline-none md:h-9 md:text-sm"
                />
                {q && (
                    <button
                        type="button"
                        onClick={() => {
                            setQ('');
                            setRecords([]);
                        }}
                        aria-label="Saaf karein"
                        className="text-muted-foreground hover:text-foreground absolute top-1/2 right-1 flex size-9 -translate-y-1/2 items-center justify-center md:size-7"
                    >
                        <X className="size-4" />
                    </button>
                )}
            </div>

            {open && term.length >= 2 && (
                <div className="bg-popover fixed inset-x-2 top-[4.25rem] z-50 max-h-[70vh] overflow-y-auto rounded-xl border shadow-lg md:absolute md:inset-x-auto md:top-auto md:right-0 md:mt-1 md:w-full md:min-w-80">
                    {results.map((r, i) => (
                        <button
                            key={`${r.type}-${r.href}-${i}`}
                            type="button"
                            onClick={() => go(r.href)}
                            onMouseEnter={() => setHighlight(i)}
                            className={cn(
                                'flex min-h-11 w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm md:min-h-0',
                                i === highlight ? 'bg-muted' : 'hover:bg-muted',
                            )}
                        >
                            <span className="flex min-w-0 items-center gap-2">
                                {r.icon && (
                                    <r.icon className="text-muted-foreground size-4 shrink-0" />
                                )}
                                <span className="min-w-0 truncate">
                                    <span className="font-medium">
                                        {r.label}
                                    </span>
                                    {r.sub && (
                                        <span className="text-muted-foreground ml-1.5 font-mono text-xs">
                                            {r.sub}
                                        </span>
                                    )}
                                </span>
                            </span>
                            <span
                                className={`shrink-0 text-xs font-medium ${typeColor[r.type] ?? 'text-muted-foreground'}`}
                            >
                                {r.type}
                            </span>
                        </button>
                    ))}
                    {loading && (
                        <div className="text-muted-foreground px-3 py-3 text-sm">
                            Dhoondh raha hai…
                        </div>
                    )}
                    {!loading && results.length === 0 && (
                        <div className="text-muted-foreground px-3 py-3 text-sm">
                            Kuch nahi mila.
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
