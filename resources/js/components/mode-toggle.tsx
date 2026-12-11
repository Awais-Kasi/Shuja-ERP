import { Eye, Wrench } from 'lucide-react';
import { useConfirm } from '@/components/confirm-dialog';
import { useAppMode, type AppMode } from '@/hooks/use-app-mode';
import { cn } from '@/lib/utils';

/**
 * Segmented "Aasaan Mode / Poora Mode" switch, at the bottom of the menu.
 * Aasaan shows only the everyday screens; Poora adds the accountant screens.
 */
export function ModeToggle() {
    const { mode, setMode } = useAppMode();
    const confirm = useConfirm();

    const choose = async (value: AppMode) => {
        if (value === mode) {
            return;
        }
        // Poora mode brings the heavy accountant screens. Ask once (in Urdu) so
        // a non-technical user doesn't land there by accident. Going back to
        // Aasaan needs no question.
        if (value === 'full') {
            const ok = await confirm({
                title: 'Poora Mode kholein?',
                body: 'Is mein accountant wale sab screen nazar aayenge. Wapas Aasaan mode kabhi bhi.',
                confirmLabel: 'Haan, kholein',
                cancelLabel: 'Nahi',
            });
            if (!ok) {
                return;
            }
        }
        setMode(value);
    };

    const option = (
        value: AppMode,
        label: string,
        help: string,
        Icon: typeof Eye,
    ) => {
        const active = mode === value;

        return (
            <button
                type="button"
                onClick={() => void choose(value)}
                aria-pressed={active}
                title={help}
                className={cn(
                    'flex h-11 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-md px-2 text-sm font-medium whitespace-nowrap transition-colors md:h-9 md:text-xs',
                    active
                        ? 'bg-background text-foreground shadow-sm'
                        : 'text-muted-foreground hover:text-foreground',
                )}
            >
                <Icon className="size-4" />
                {label}
            </button>
        );
    };

    return (
        <div
            role="group"
            aria-label="Menu ka andaaz"
            className="bg-muted/60 flex items-center gap-1 rounded-lg p-1 group-data-[collapsible=icon]:hidden"
        >
            {option(
                'simple',
                'Aasaan',
                'Aasaan Mode: sirf rozana ke kaam ki screens',
                Eye,
            )}
            {option(
                'full',
                'Poora',
                'Poora Mode: accountant wali saari screens bhi',
                Wrench,
            )}
        </div>
    );
}
