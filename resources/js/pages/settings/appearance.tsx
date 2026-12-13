import { Head } from '@inertiajs/react';
import { Check } from 'lucide-react';
import AppearanceTabs from '@/components/appearance-tabs';
import Heading from '@/components/heading';
import type { FontSize } from '@/hooks/use-font-size';
import { FONT_SIZES, useFontSize } from '@/hooks/use-font-size';
import { cn } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';

/** How big each button's "A" is drawn, so the choice explains itself. */
const GLYPH_CLASS: Record<FontSize, string> = {
    normal: 'text-lg',
    large: 'text-2xl',
    xlarge: 'text-3xl',
};

export default function Appearance() {
    const { fontSize, updateFontSize } = useFontSize();

    return (
        <>
            <Head title="Rang aur Likhai" />

            <h1 className="sr-only">Rang aur Likhai</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Rang"
                    description="Screen ka rang chunein — din (safed) ya raat (kaala)"
                />
                <AppearanceTabs />
            </div>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Likhai ka size"
                    description="Likhai choti lagti hai? Bara chunein — poori app ki likhai aur button bare ho jayenge."
                />

                <div
                    role="radiogroup"
                    aria-label="Likhai ka size"
                    className="grid grid-cols-3 gap-3"
                >
                    {FONT_SIZES.map((s) => {
                        const active = fontSize === s.value;

                        return (
                            <button
                                key={s.value}
                                type="button"
                                role="radio"
                                aria-checked={active}
                                onClick={() => updateFontSize(s.value)}
                                className={cn(
                                    'relative flex min-h-24 flex-col items-center justify-center gap-1 rounded-xl border-2 px-2 py-3 transition-colors',
                                    active
                                        ? 'border-primary bg-primary/10 text-primary'
                                        : 'border-border hover:bg-muted',
                                )}
                            >
                                {active && (
                                    <Check className="absolute top-2 right-2 size-4" />
                                )}
                                <span
                                    className={cn(
                                        'leading-none font-bold',
                                        GLYPH_CLASS[s.value],
                                    )}
                                >
                                    {s.glyph}
                                </span>
                                <span className="text-sm font-medium">
                                    {s.label}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <p className="text-muted-foreground rounded-lg border border-dashed p-3 text-sm">
                    Namoona: Ali Traders — Rs 12,500 baqi. Yeh size isi phone /
                    computer par yaad rahega.
                </p>
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Rang aur Likhai',
            href: editAppearance(),
        },
    ],
};
