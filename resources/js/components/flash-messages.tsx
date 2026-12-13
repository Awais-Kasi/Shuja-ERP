import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { toast } from '@/components/ui/sonner';
import type { Flash } from '@/types/tenant';

/**
 * Shows a toast for the server's flash message (`flash.success` / `flash.error`
 * set by controllers via `->with(...)`). Rendered INSIDE the Inertia page tree so
 * `usePage()` works here — unlike the global sonner <Toaster/>, which sits outside
 * the page context. This is what makes every save say "ho gaya" instead of looking
 * silent. Renders nothing itself.
 *
 * Keyed on `flash.id` (new for every message), not the text: the layout stays
 * mounted between visits, so the same text twice in a row — two Dihari payments,
 * say — must still show its toast the second time.
 */
export function FlashMessages() {
    const flash = usePage().props.flash as
        | (Flash & { id?: string | null })
        | undefined;
    const shown = useRef<string | null>(null);

    useEffect(() => {
        const key =
            flash?.id ?? `${flash?.success ?? ''}|${flash?.error ?? ''}`;

        if (
            !flash ||
            (!flash.success && !flash.error) ||
            shown.current === key
        ) {
            return;
        }

        shown.current = key;

        if (flash.success) {
            toast.success(flash.success);
        }

        if (flash.error) {
            toast.error(flash.error);
        }
    }, [flash]);

    return null;
}
