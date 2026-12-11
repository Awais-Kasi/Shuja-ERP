import { router, usePage } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useEffect } from 'react';
import { CompanySwitcher } from '@/components/company-switcher';
import { ModeToggle } from '@/components/mode-toggle';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Button } from '@/components/ui/button';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    useSidebar,
} from '@/components/ui/sidebar';
import { useActiveNav, useNavGroupOpen } from '@/hooks/use-active-nav';

/**
 * The menu. Everything it lists comes from lib/nav.ts (labels, icons, links,
 * permissions, Aasaan / Poora placement). Aasaan: Ghar + "Kaam Karein" +
 * "Hisaab Dekhein" + a closed "Aur" group. Poora adds the module groups.
 */
export function AppSidebar() {
    const page = usePage();
    const { auth } = page.props;
    const version = (page.props as { version?: string }).version;
    const { isMobile, setOpenMobile } = useSidebar();
    const { groups, activeKey, activeGroupKey, path, simple } = useActiveNav();
    const { isOpen, setOpen } = useNavGroupOpen(
        auth.user?.id,
        activeGroupKey,
        path,
    );

    // Phone: close the menu after any page change (menu row, search result,
    // a link inside the page, back button…), so the new screen is visible.
    useEffect(
        () => router.on('navigate', () => setOpenMobile(false)),
        [setOpenMobile],
    );

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                {isMobile && (
                    <div className="flex items-center justify-between gap-2 pl-2">
                        <span className="text-base font-semibold">Menu</span>
                        <Button
                            type="button"
                            variant="outline"
                            className="h-11 gap-1.5 px-3 text-[15px]"
                            onClick={() => setOpenMobile(false)}
                        >
                            <X className="size-5" />
                            Band karein
                        </Button>
                    </div>
                )}
                <CompanySwitcher />
            </SidebarHeader>

            {/*
             * Folded to icons, every item is shown flat: let the icon strip
             * scroll (the base style clips it), with no scrollbar eating width.
             */}
            <SidebarContent className="gap-1 pb-2 group-data-[collapsible=icon]:overflow-x-hidden! group-data-[collapsible=icon]:overflow-y-auto! group-data-[collapsible=icon]:[scrollbar-width:none]">
                {groups.map((group) => (
                    <NavMain
                        key={group.key}
                        label={group.label || undefined}
                        hint={group.hint}
                        subtitle={group.key === 'aur' ? group.hint : undefined}
                        items={group.items}
                        activeKey={activeKey}
                        collapsible={group.collapsible}
                        open={isOpen(group.key)}
                        onOpenChange={(open) => setOpen(group.key, open)}
                        showHints={!simple && group.collapsible}
                    />
                ))}
            </SidebarContent>

            <SidebarFooter>
                <ModeToggle />
                <NavUser />
                {version && (
                    <span
                        className="text-muted-foreground/70 px-2 pb-1 text-center text-xs tracking-wide group-data-[collapsible=icon]:hidden"
                        title="Software ka version"
                    >
                        Shuja ERP v{version}
                    </span>
                )}
            </SidebarFooter>
        </Sidebar>
    );
}
