import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';

/** The shape Laravel's ->paginate() sends to the page. */
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url?: string | null;
    next_page_url?: string | null;
    links?: { url: string | null; label: string; active: boolean }[];
};

/**
 * Simple Urdu pager for any paginated list: « Pichle · Safha 2 / 5 · Agle ».
 * Big (44px) buttons on phones. Renders nothing when everything fits on one
 * page. Keeps the current filters because Laravel's withQueryString() already
 * puts them in the prev/next URLs.
 */
export function Pagination({
    page,
    className = '',
}: {
    page: Pick<
        Paginated<unknown>,
        | 'current_page'
        | 'last_page'
        | 'total'
        | 'prev_page_url'
        | 'next_page_url'
    >;
    className?: string;
}) {
    if (!page || page.last_page <= 1) {
        return null;
    }

    const go = (url?: string | null) => {
        if (url) {
            router.visit(url, { preserveScroll: false, preserveState: true });
        }
    };

    return (
        <nav
            aria-label="Safhe"
            className={`no-print flex items-center justify-between gap-2 ${className}`}
        >
            <Button
                type="button"
                variant="outline"
                className="h-11 md:h-9"
                disabled={!page.prev_page_url}
                onClick={() => go(page.prev_page_url)}
            >
                <ChevronLeft className="size-4" /> Pichle
            </Button>
            <span className="text-sm text-muted-foreground">
                Safha {page.current_page} / {page.last_page}
                <span className="hidden sm:inline">
                    {' '}
                    · Kul {page.total}
                </span>
            </span>
            <Button
                type="button"
                variant="outline"
                className="h-11 md:h-9"
                disabled={!page.next_page_url}
                onClick={() => go(page.next_page_url)}
            >
                Agle <ChevronRight className="size-4" />
            </Button>
        </nav>
    );
}
