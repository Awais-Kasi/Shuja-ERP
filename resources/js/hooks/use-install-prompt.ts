import { useSyncExternalStore } from 'react';

/**
 * "App install karein" — Android / desktop Chrome and Edge fire
 * `beforeinstallprompt` once, early, when the site can be installed. We catch
 * it globally at start-up (initializeInstallPrompt() in app.tsx) and keep it
 * until the user taps the button in the Madad dialog. iPhone Safari never
 * fires it — there the user adds the app from the Share menu instead.
 */
type BeforeInstallPromptEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
};

const listeners = new Set<() => void>();
let deferred: BeforeInstallPromptEvent | null = null;
let started = false;

const notify = (): void => listeners.forEach((listener) => listener());

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

export function initializeInstallPrompt(): void {
    if (typeof window === 'undefined' || started) {
        return;
    }

    started = true;

    window.addEventListener('beforeinstallprompt', (e) => {
        // Stop the browser's own mini-bar; we offer it from the Madad dialog.
        e.preventDefault();
        deferred = e as BeforeInstallPromptEvent;
        notify();
    });

    window.addEventListener('appinstalled', () => {
        deferred = null;
        notify();
    });
}

/** Already opened from the home screen (no browser bar)? */
export function isStandalone(): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    return (
        window.matchMedia('(display-mode: standalone)').matches ||
        (navigator as Navigator & { standalone?: boolean }).standalone === true
    );
}

/** iPhone / iPad Safari — never fires beforeinstallprompt. */
export function isIos(): boolean {
    if (typeof navigator === 'undefined') {
        return false;
    }

    return (
        /iPhone|iPad|iPod/.test(navigator.userAgent) ||
        // iPadOS reports itself as a Mac with a touch screen.
        (navigator.userAgent.includes('Macintosh') &&
            navigator.maxTouchPoints > 1)
    );
}

export function useInstallPrompt() {
    const canInstall = useSyncExternalStore(
        subscribe,
        () => deferred !== null,
        () => false,
    );

    /** Opens the browser's install box; the saved event works only once. */
    const install = async (): Promise<boolean> => {
        const event = deferred;

        if (!event) {
            return false;
        }

        deferred = null;
        notify();
        await event.prompt();
        const { outcome } = await event.userChoice;

        return outcome === 'accepted';
    };

    return { canInstall, install } as const;
}
