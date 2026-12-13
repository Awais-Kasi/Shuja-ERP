import { createInertiaApp } from '@inertiajs/react';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import { initializeFontSize } from '@/hooks/use-font-size';
import { initializeInstallPrompt } from '@/hooks/use-install-prompt';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
                return null;
            case name === 'hr/payroll/payslip':
            case name === 'sales/invoices/print':
            case name === 'purchase/orders/print':
            case name === 'guide':
                return null; // standalone print documents — no app chrome
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return <TooltipProvider delayDuration={0}>{app}</TooltipProvider>;
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
// ...and the "Likhai ka size" (normal / bara / bohat bara) choice.
initializeFontSize();
// Catch the browser's "install this app" offer for the Madad dialog button.
initializeInstallPrompt();

// Phone app (PWA): the service worker only caches the hashed build files and
// icons, never pages or data. Production builds only — in `vite dev` a cached
// file would hide your latest change.
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {
            /* not fatal — the app works the same without it */
        });
    });
}
