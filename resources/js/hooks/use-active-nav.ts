import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { useAppMode } from '@/hooks/use-app-mode';
import { usePermissions } from '@/hooks/use-permissions';
import {
    buildNav,
    findActiveKey,
    normalizePath,
    type NavEntry,
    type NavGroupDef,
} from '@/lib/nav';

/** The menu this user may see in the current Aasaan / Poora mode. */
export function useVisibleNav(): {
    groups: NavGroupDef[];
    items: NavEntry[];
    simple: boolean;
} {
    const { can } = usePermissions();
    const { mode } = useAppMode();
    const groups = buildNav(mode, can);

    return {
        groups,
        items: groups.flatMap((g) => g.items),
        simple: mode === 'simple',
    };
}

/**
 * "You are here": the visible menu item that owns the current URL (longest
 * prefix wins, see findActiveKey) and the group it sits in.
 */
export function useActiveNav() {
    const { url } = usePage();
    const nav = useVisibleNav();
    const path = normalizePath(url);
    const activeKey = findActiveKey(path, nav.items);
    const activeGroupKey =
        nav.groups.find((g) => g.items.some((i) => i.key === activeKey))
            ?.key ?? null;

    return { ...nav, path, activeKey, activeGroupKey };
}

const STORAGE_PREFIX = 'erp-nav-open:';

function readSaved(storageKey: string): Record<string, boolean> {
    try {
        const parsed: unknown = JSON.parse(
            localStorage.getItem(storageKey) ?? '{}',
        );

        return parsed && typeof parsed === 'object'
            ? (parsed as Record<string, boolean>)
            : {};
    } catch {
        return {};
    }
}

/**
 * Open / closed state of the collapsible menu groups. Groups start closed;
 * the group holding the current page opens by itself; the user's own taps are
 * remembered per user in localStorage ('erp-nav-open:<userId>').
 */
export function useNavGroupOpen(
    userId: number | string | undefined,
    activeGroupKey: string | null,
    path: string,
) {
    const storageKey = STORAGE_PREFIX + String(userId ?? 'guest');
    const [saved, setSaved] = useState<Record<string, boolean>>({});
    // A tap on this page wins over the automatic "current group is open" rule,
    // so the current group can still be folded away until the next page.
    const [tapped, setTapped] = useState<{
        path: string;
        open: Record<string, boolean>;
    }>({ path: '', open: {} });

    useEffect(() => {
        setSaved(readSaved(storageKey));
    }, [storageKey]);

    const isOpen = (groupKey: string): boolean => {
        if (tapped.path === path && groupKey in tapped.open) {
            return tapped.open[groupKey];
        }
        if (groupKey === activeGroupKey) {
            return true;
        }

        return saved[groupKey] ?? false;
    };

    const setOpen = useCallback(
        (groupKey: string, open: boolean) => {
            const next = { ...saved, [groupKey]: open };
            setSaved(next);
            try {
                localStorage.setItem(storageKey, JSON.stringify(next));
            } catch {
                /* ignore — private window etc. */
            }
            setTapped((prev) => ({
                path,
                open: {
                    ...(prev.path === path ? prev.open : {}),
                    [groupKey]: open,
                },
            }));
        },
        [saved, storageKey, path],
    );

    return { isOpen, setOpen };
}
