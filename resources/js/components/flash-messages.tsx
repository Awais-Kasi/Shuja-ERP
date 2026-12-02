import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from '@/components/ui/sonner';
import type { Flash } from '@/types/tenant';

/**
 * Shows a toast for the server's flash message (`flash.success` / `flash.error`
 * set by controllers via `->with(...)`). Rendered INSIDE the Inertia page tree so
 * `usePage()` works here — unlike the global sonner <Toaster/>, which sits outside
 * the page context. This is what makes every save say "ho gaya" instead of looking
 * silent. Renders nothing itself.
 */
export function FlashMessages() {
    const flash = usePage().props.flash as Flash | undefined;

    useEffect(() => {
        if (flash?.success) {
            toast.success(flash.success);
        }
    }, [flash?.success]);

    useEffect(() => {
        if (flash?.error) {
            toast.error(flash.error);
        }
    }, [flash?.error]);

    return null;
}
