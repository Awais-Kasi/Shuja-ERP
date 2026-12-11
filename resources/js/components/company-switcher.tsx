import { Link, router, usePage } from '@inertiajs/react';
import { Building2, Check, ChevronsUpDown } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';

/**
 * The "Kaarobar" box at the top of the menu. One company: plain name that
 * takes you to Ghar. More than one: a dropdown to switch between them.
 */
export function CompanySwitcher() {
    const { tenant } = usePage().props;
    const { state, isMobile, setOpenMobile } = useSidebar();

    const current = tenant?.current;
    const companies = tenant?.companies ?? [];

    if (!current) {
        return null;
    }

    const box = (
        <>
            <div className="bg-sidebar-primary text-sidebar-primary-foreground flex aspect-square size-8 items-center justify-center rounded-md">
                <Building2 className="size-4" />
            </div>
            <div className="grid flex-1 text-left leading-tight">
                <span className="text-sidebar-foreground/60 text-xs">
                    Kaarobar
                </span>
                <span className="truncate text-sm font-semibold">
                    {current.name}
                </span>
            </div>
        </>
    );

    if (companies.length <= 1) {
        return (
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        asChild
                        size="lg"
                        tooltip={{ children: current.name }}
                    >
                        <Link
                            href="/dashboard"
                            prefetch
                            onClick={() => {
                                if (isMobile) {
                                    setOpenMobile(false);
                                }
                            }}
                        >
                            {box}
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        );
    }

    const switchTo = (companyId: number) => {
        if (companyId === current.id) {
            return;
        }
        router.post(
            '/companies/switch',
            { company_id: companyId },
            { preserveScroll: true },
        );
    };

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            size="lg"
                            className="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground"
                            title="Kaarobar badlein"
                        >
                            {box}
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-60 rounded-lg"
                        align="start"
                        side={
                            isMobile
                                ? 'bottom'
                                : state === 'collapsed'
                                  ? 'right'
                                  : 'bottom'
                        }
                    >
                        <DropdownMenuLabel className="text-muted-foreground text-xs">
                            Kaarobar badlein
                        </DropdownMenuLabel>
                        {companies.map((company) => (
                            <DropdownMenuItem
                                key={company.id}
                                onClick={() => switchTo(company.id)}
                                className="min-h-11 gap-2 md:min-h-8"
                            >
                                <div className="bg-muted flex size-6 items-center justify-center rounded-sm">
                                    <Building2 className="size-3.5 shrink-0" />
                                </div>
                                <span className="flex-1 truncate">
                                    {company.name}
                                </span>
                                {company.id === current.id && (
                                    <Check className="size-4" />
                                )}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
