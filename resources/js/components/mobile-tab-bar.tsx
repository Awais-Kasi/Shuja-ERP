import { Link } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import { useSidebar } from '@/components/ui/sidebar';
import { useActiveNav } from '@/hooks/use-active-nav';
import { usePermissions } from '@/hooks/use-permissions';
import { navItem, type NavEntry } from '@/lib/nav';
import { cn } from '@/lib/utils';

type Tab = { item: NavEntry; label: string; primary?: boolean };

/** The 4 daily screens, with the short names that fit a phone tab. */
const MAIN_TABS: { key: string; label: string; primary?: boolean }[] = [
    { key: 'ghar', label: 'Ghar' },
    { key: 'udhaar', label: 'Udhaar' },
    { key: 'bikri.nai', label: 'Nai Bikri', primary: true },
    { key: 'aaj', label: 'Hisaab' },
];

/** Fill-ins (in this order) for a tab the user has no permission for. */
const SPARE_TABS: { key: string; label: string }[] = [
    { key: 'khareed.nai', label: 'Nai Khareed' },
    { key: 'paisa.aaya', label: 'Paisa Aaya' },
    { key: 'stock', label: 'Stock' },
];

function pickTabs(can: (ability: string) => boolean): Tab[] {
    const allowed = (item: NavEntry | undefined): item is NavEntry =>
        !!item && (!item.perm || can(item.perm));
    const spares: Tab[] = SPARE_TABS.flatMap(({ key, label }) => {
        const item = navItem(key);

        return allowed(item) ? [{ item, label }] : [];
    });

    return MAIN_TABS.flatMap(({ key, label, primary }) => {
        const item = navItem(key);
        if (allowed(item)) {
            return [{ item, label, primary }];
        }
        const spare = spares.shift();

        return spare ? [{ ...spare, primary }] : [];
    });
}

/**
 * Phone-only bottom bar: Ghar | Udhaar | Nai Bikri | Hisaab | Menu.
 * The daily screens are one tap away from anywhere; "Menu" opens the full
 * menu. Hidden on desktop and when printing.
 */
export function MobileTabBar() {
    const { can } = usePermissions();
    const { activeKey } = useActiveNav();
    const { openMobile, setOpenMobile } = useSidebar();
    const tabs = pickTabs(can);

    return (
        <nav
            data-tour="tab-bar"
            aria-label="Jaldi menu"
            className="no-print bg-background/95 supports-[backdrop-filter]:bg-background/85 fixed inset-x-0 bottom-0 z-40 border-t pb-[env(safe-area-inset-bottom)] shadow-[0_-2px_10px_rgba(0,0,0,0.06)] backdrop-blur md:hidden"
        >
            <ul className="mx-auto flex max-w-lg items-stretch">
                {tabs.map(({ item, label, primary }) => {
                    const active = item.key === activeKey;
                    const Icon = item.icon;

                    if (primary) {
                        return (
                            <li key={item.key} className="flex-1">
                                <Link
                                    href={item.href}
                                    prefetch
                                    data-tour={`tab-${item.key}`}
                                    aria-current={active ? 'page' : undefined}
                                    className="flex min-h-14 flex-col items-center justify-end gap-0.5 pb-1.5"
                                >
                                    <span
                                        className={cn(
                                            'ring-background -mt-5 flex size-13 items-center justify-center rounded-full bg-gradient-to-br from-emerald-500 to-teal-700 text-white shadow-lg ring-4 transition-transform active:scale-95',
                                            active && 'ring-emerald-200',
                                        )}
                                    >
                                        <Icon className="size-6" />
                                    </span>
                                    <span className="text-xs font-semibold text-emerald-700 dark:text-emerald-400">
                                        {label}
                                    </span>
                                </Link>
                            </li>
                        );
                    }

                    return (
                        <li key={item.key} className="flex-1">
                            <Link
                                href={item.href}
                                prefetch
                                data-tour={`tab-${item.key}`}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'relative flex min-h-14 flex-col items-center justify-center gap-0.5 px-1 text-xs',
                                    active
                                        ? 'text-primary font-bold'
                                        : 'text-muted-foreground font-medium',
                                )}
                            >
                                {active && (
                                    <span className="bg-primary absolute inset-x-4 top-0 h-0.5 rounded-full" />
                                )}
                                <Icon className="size-6" />
                                <span className="max-w-full truncate">
                                    {label}
                                </span>
                            </Link>
                        </li>
                    );
                })}
                <li className="flex-1">
                    <button
                        type="button"
                        data-tour="tab-menu"
                        onClick={() => setOpenMobile(true)}
                        aria-expanded={openMobile}
                        className={cn(
                            'flex min-h-14 w-full flex-col items-center justify-center gap-0.5 px-1 text-xs',
                            openMobile
                                ? 'text-primary font-bold'
                                : 'text-muted-foreground font-medium',
                        )}
                    >
                        <Menu className="size-6" />
                        <span>Menu</span>
                    </button>
                </li>
            </ul>
        </nav>
    );
}
