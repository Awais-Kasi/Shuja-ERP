import { LifeBuoy, Menu, Printer } from 'lucide-react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { GlobalSearch } from '@/components/global-search';
import { openHelp } from '@/components/help-center';
import { Button } from '@/components/ui/button';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { setOpenMobile } = useSidebar();

    return (
        <header className="border-sidebar-border/50 no-print flex h-16 shrink-0 items-center gap-2 border-b px-3 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-6">
            {/* Phone: a big, clearly labelled menu button. */}
            <Button
                type="button"
                variant="outline"
                className="h-11 shrink-0 gap-1.5 px-3 text-[15px] md:hidden"
                onClick={() => setOpenMobile(true)}
                aria-label="Menu kholein"
            >
                <Menu className="size-5" />
                Menu
            </Button>
            {/* Desktop: fold / unfold the side menu. */}
            <SidebarTrigger
                className="-ml-1 hidden shrink-0 md:inline-flex"
                title="Menu chhota / bara karein"
                aria-label="Menu chhota / bara karein"
            />
            <div className="hidden min-w-0 md:block">
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="ml-auto flex min-w-0 flex-1 items-center justify-end gap-2">
                <div data-tour="search" className="min-w-0 flex-1 sm:max-w-xs">
                    <GlobalSearch />
                </div>
                <div data-tour="madad" className="shrink-0">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-11 min-w-11 gap-1.5 border-indigo-300 text-indigo-700 hover:bg-indigo-50 md:h-8 md:min-w-0 dark:border-indigo-800 dark:text-indigo-300 dark:hover:bg-indigo-950/40"
                        onClick={openHelp}
                        title="Madad — is screen ki madad dekhein"
                    >
                        <LifeBuoy className="size-4" />
                        <span className="hidden sm:inline">Madad</span>
                    </Button>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-11 min-w-11 shrink-0 gap-1.5 md:h-8 md:min-w-0"
                    onClick={() => window.print()}
                    title="Print karein ya PDF banayein"
                >
                    <Printer className="size-4" />
                    <span className="hidden sm:inline">Print / PDF</span>
                </Button>
            </div>
        </header>
    );
}
