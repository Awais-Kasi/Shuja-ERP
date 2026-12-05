import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

/**
 * A friendly, actionable empty state in plain Urdu, instead of a bare English
 * dead-end ("No invoices yet."). Shows an icon, a line, an optional hint, and an
 * optional next-step button — so a new user always knows what to do. Drop it
 * inside a table's empty <td colSpan>, or anywhere.
 */
export function EmptyState({
    icon: Icon,
    title,
    hint,
    actionLabel,
    actionHref,
}: {
    icon?: LucideIcon;
    title: string;
    hint?: string;
    actionLabel?: string;
    actionHref?: string;
}) {
    return (
        <div className="flex flex-col items-center gap-2 px-4 py-10 text-center">
            {Icon && (
                <div className="bg-muted text-muted-foreground mb-1 flex size-12 items-center justify-center rounded-full">
                    <Icon className="size-6" />
                </div>
            )}
            <p className="font-medium">{title}</p>
            {hint && (
                <p className="text-muted-foreground max-w-sm text-sm leading-relaxed">
                    {hint}
                </p>
            )}
            {actionLabel && actionHref && (
                <Link
                    href={actionHref}
                    className="mt-2 inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-indigo-700"
                >
                    {actionLabel}
                </Link>
            )}
        </div>
    );
}
