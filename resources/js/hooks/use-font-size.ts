import { useSyncExternalStore } from 'react';

/**
 * "Likhai ka size" — scales the whole app. Tailwind v4 sizes everything in
 * rem, so changing the root font size makes text, buttons and spacing grow
 * together. Stored per browser; resources/views/app.blade.php applies the
 * saved size before the first paint so the page never jumps.
 */
export type FontSize = 'normal' | 'large' | 'xlarge';

export const FONT_SIZE_KEY = 'erp-font-size';

export const FONT_SIZES: readonly {
    value: FontSize;
    label: string;
    glyph: string;
    px: number;
}[] = [
    { value: 'normal', label: 'Aam', glyph: 'A', px: 16 },
    { value: 'large', label: 'Bara', glyph: 'A+', px: 18 },
    { value: 'xlarge', label: 'Bohat Bara', glyph: 'A++', px: 20 },
];

const listeners = new Set<() => void>();
let current: FontSize = 'normal';

const isFontSize = (v: unknown): v is FontSize =>
    FONT_SIZES.some((s) => s.value === v);

const readStored = (): FontSize => {
    try {
        const v = localStorage.getItem(FONT_SIZE_KEY);
        return isFontSize(v) ? v : 'normal';
    } catch {
        return 'normal';
    }
};

const apply = (size: FontSize): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const px = FONT_SIZES.find((s) => s.value === size)?.px ?? 16;
    // 16px is the browser default — clear the override instead of pinning it,
    // so a phone's own accessibility text size still applies.
    document.documentElement.style.fontSize = px === 16 ? '' : `${px}px`;
};

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

const notify = (): void => listeners.forEach((listener) => listener());

export function initializeFontSize(): void {
    if (typeof window === 'undefined') {
        return;
    }

    current = readStored();
    apply(current);

    // Another tab changed it — follow along.
    window.addEventListener('storage', (e) => {
        if (e.key === FONT_SIZE_KEY) {
            current = readStored();
            apply(current);
            notify();
        }
    });
}

export function useFontSize() {
    const fontSize = useSyncExternalStore(
        subscribe,
        () => current,
        () => 'normal' as FontSize,
    );

    const updateFontSize = (size: FontSize): void => {
        current = size;

        try {
            localStorage.setItem(FONT_SIZE_KEY, size);
        } catch {
            /* ignore — private window etc. */
        }

        apply(size);
        notify();
    };

    /** Aam → Bara → Bohat Bara → Aam (the quick toggle in the user menu). */
    const cycleFontSize = (): void => {
        const i = FONT_SIZES.findIndex((s) => s.value === current);
        updateFontSize(FONT_SIZES[(i + 1) % FONT_SIZES.length].value);
    };

    const option =
        FONT_SIZES.find((s) => s.value === fontSize) ?? FONT_SIZES[0];

    return { fontSize, option, updateFontSize, cycleFontSize } as const;
}
