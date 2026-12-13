import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { ConfirmProvider } from '@/components/confirm-dialog';
import { FlashMessages } from '@/components/flash-messages';
import { GuidedTour } from '@/components/guided-tour';
import { HelpCenter } from '@/components/help-center';
import { MobileTabBar } from '@/components/mobile-tab-bar';
import { PrintHeader } from '@/components/print-header';
import { Toaster } from '@/components/ui/sonner';
import { WelcomeGuide } from '@/components/welcome-guide';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePhoneCards } from '@/hooks/use-phone-cards';
import type { AppLayoutProps } from '@/types';

/** Room for the phone tab bar (bar + raised Nai Bikri + iPhone home strip). */
const TAB_BAR_SPACE = 'calc(5rem + env(safe-area-inset-bottom))';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    // The tab bar shows below 768px, but the toaster's own phone layout only
    // starts below 600px, so lift toasts above the bar for the whole range.
    const isMobile = useIsMobile();
    // <table data-phone-cards> → stacked cards on phones (labels per cell).
    usePhoneCards();

    return (
        <ConfirmProvider>
            <AppShell variant="sidebar">
                <AppSidebar />
                {/*
                 * Phone: bottom padding so the last buttons of a page are never
                 * hidden behind the tab bar, and pages' sticky "save" bars
                 * (sticky bottom-0) stop just above it instead of under it.
                 */}
                <AppContent
                    variant="sidebar"
                    className="min-w-0 overflow-x-clip pb-[calc(5rem+env(safe-area-inset-bottom))] md:pb-0 print:pb-0 max-md:[&_.sticky.bottom-0]:bottom-[calc(5rem+env(safe-area-inset-bottom))]"
                >
                    <AppSidebarHeader breadcrumbs={breadcrumbs} />
                    {/* Company letterhead — appears only on printouts / PDFs, on every screen. */}
                    <div className="px-4 md:px-6">
                        <PrintHeader />
                    </div>
                    {children}
                </AppContent>

                {/* Phone-only bottom bar: Ghar | Udhaar | Nai Bikri | Hisaab | Menu. */}
                <MobileTabBar />

                {/* Non-technical-user helpers (render once, globally). */}
                <Toaster
                    offset={isMobile ? { bottom: TAB_BAR_SPACE } : undefined}
                    mobileOffset={{ bottom: TAB_BAR_SPACE }}
                />
                <FlashMessages />
                <WelcomeGuide />
                <GuidedTour />
                <HelpCenter />
            </AppShell>
        </ConfirmProvider>
    );
}
