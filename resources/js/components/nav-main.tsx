import { Link } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import type { NavEntry } from '@/lib/nav';
import { cn } from '@/lib/utils';

type Props = {
    /** Group heading; omit for the top block (Ghar). */
    label?: string;
    /** Small Roman-Urdu line beside a collapsible heading (e.g. "Aur"). */
    subtitle?: string;
    /** Tooltip on the heading. */
    hint?: string;
    items: NavEntry[];
    /** Key of the "you are here" item (see useActiveNav). */
    activeKey: string | null;
    collapsible?: boolean;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
    /** Poora mode: show each item's English hint after its name. */
    showHints?: boolean;
};

const HEADING =
    'text-sidebar-foreground/80 h-9 text-[13px] font-semibold md:h-8';

/**
 * One menu group. Rows are finger-sized on the phone menu (44px, 15px text)
 * and normal on the desktop sidebar. Tapping a row closes the phone menu.
 */
export function NavMain({
    label,
    subtitle,
    hint,
    items,
    activeKey,
    collapsible = false,
    open = true,
    onOpenChange,
    showHints = false,
}: Props) {
    const { isMobile, state, setOpenMobile } = useSidebar();
    // Desktop sidebar folded to icons: no headings, every icon shown flat.
    const iconRail = !isMobile && state === 'collapsed';

    if (items.length === 0) {
        return null;
    }

    const menu = (
        <SidebarMenu>
            {items.map((item) => {
                const active = item.key === activeKey;

                return (
                    <SidebarMenuItem key={item.key}>
                        <SidebarMenuButton
                            asChild
                            isActive={active}
                            tooltip={{ children: item.label }}
                            className="data-[active=true]:bg-primary/10 data-[active=true]:text-primary data-[active=true]:hover:bg-primary/15 data-[active=true]:hover:text-primary h-11 text-[15px] data-[active=true]:font-semibold md:h-8 md:text-sm [&>svg]:size-5 md:[&>svg]:size-4"
                        >
                            <Link
                                href={item.href}
                                prefetch
                                aria-current={active ? 'page' : undefined}
                                title={iconRail ? undefined : item.hint}
                                onClick={() => {
                                    if (isMobile) {
                                        setOpenMobile(false);
                                    }
                                }}
                            >
                                <item.icon />
                                <span>
                                    {item.label}
                                    {showHints && item.hint && (
                                        <span className="text-muted-foreground ml-1.5 text-xs font-normal">
                                            · {item.hint}
                                        </span>
                                    )}
                                </span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                );
            })}
        </SidebarMenu>
    );

    if (!label) {
        return <SidebarGroup className="px-2 py-0">{menu}</SidebarGroup>;
    }

    if (!collapsible) {
        return (
            <SidebarGroup className="px-2 py-0">
                <SidebarGroupLabel className={HEADING} title={hint}>
                    {label}
                </SidebarGroupLabel>
                {menu}
            </SidebarGroup>
        );
    }

    return (
        <Collapsible
            open={iconRail || open}
            onOpenChange={(next) => {
                if (!iconRail) {
                    onOpenChange?.(next);
                }
            }}
            className="group/collapsible"
        >
            <SidebarGroup className="px-2 py-0">
                <SidebarGroupLabel
                    asChild
                    className={cn(
                        HEADING,
                        'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground h-11 w-full cursor-pointer gap-2 text-left md:h-8',
                    )}
                >
                    <CollapsibleTrigger title={hint}>
                        <span className="shrink-0">{label}</span>
                        {subtitle && (
                            <span className="text-sidebar-foreground/60 min-w-0 truncate text-xs font-normal">
                                {subtitle}
                            </span>
                        )}
                        <span className="bg-sidebar-accent text-sidebar-foreground/70 ml-auto shrink-0 rounded-full px-1.5 text-xs font-medium tabular-nums">
                            {items.length}
                        </span>
                        <ChevronDown className="shrink-0 transition-transform group-data-[state=open]/collapsible:rotate-180" />
                    </CollapsibleTrigger>
                </SidebarGroupLabel>
                <CollapsibleContent>{menu}</CollapsibleContent>
            </SidebarGroup>
        </Collapsible>
    );
}
