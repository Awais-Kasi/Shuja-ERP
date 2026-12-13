import { router } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

export type CancelOption = {
    /** Field sent to the server as true / false. */
    key: string;
    label: string;
    hint?: string;
    defaultChecked?: boolean;
};

/**
 * "Galti? Cancel karein" for a pakka document (bill, maal-aamad, stock
 * durusti). Explains in plain Urdu what will happen, offers the few choices
 * that matter (e.g. "is ki raseed bhi wapas karein") and posts to the cancel
 * URL. When something must be undone first, `blocker` says what, and the
 * button stays off.
 */
export function CancelDialog({
    url,
    title,
    body,
    options = [],
    blocker,
    buttonLabel = 'Galti? Cancel karein',
    confirmLabel = 'Haan, cancel karein',
}: {
    url: string;
    title: string;
    body: ReactNode;
    options?: CancelOption[];
    blocker?: ReactNode;
    buttonLabel?: string;
    confirmLabel?: string;
}) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [choices, setChoices] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(options.map((o) => [o.key, !!o.defaultChecked])),
    );

    const submit = () => {
        setBusy(true);
        router.post(url, choices, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setOpen(false);
            },
        });
    };

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => setOpen(true)}
                className="h-11 text-rose-600 hover:text-rose-700 md:h-9"
            >
                <Ban className="size-4" /> {buttonLabel}
            </Button>
            <Dialog open={open} onOpenChange={(o) => !busy && setOpen(o)}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                    </DialogHeader>
                    <div className="text-muted-foreground space-y-2 text-sm leading-relaxed">
                        {body}
                    </div>

                    {blocker ? (
                        <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                            {blocker}
                        </div>
                    ) : (
                        options.length > 0 && (
                            <div className="space-y-2">
                                {options.map((o) => (
                                    <label
                                        key={o.key}
                                        className="hover:bg-muted/50 flex cursor-pointer items-start gap-3 rounded-lg border p-3"
                                    >
                                        <Checkbox
                                            className="mt-0.5"
                                            checked={choices[o.key]}
                                            onCheckedChange={(v) =>
                                                setChoices((c) => ({
                                                    ...c,
                                                    [o.key]: v === true,
                                                }))
                                            }
                                        />
                                        <span className="text-sm">
                                            <span className="font-medium">
                                                {o.label}
                                            </span>
                                            {o.hint && (
                                                <span className="text-muted-foreground block text-xs">
                                                    {o.hint}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                ))}
                            </div>
                        )
                    )}

                    <p className="text-muted-foreground text-xs">
                        Record mitega nahi — "Cancel" likha rahega aur ek ulta
                        voucher ban jayega.
                    </p>

                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setOpen(false)}
                        >
                            Nahi, rehne dein
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={busy || !!blocker}
                            onClick={submit}
                        >
                            {busy ? 'Cancel ho raha hai…' : confirmLabel}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** The red "this was cancelled" strip at the top of a cancelled document. */
export function CancelledBanner({
    message,
    date,
    voucher,
    voucherId,
    showVoucher,
}: {
    /** e.g. "Yeh bill cancel ho chuka hai" / "Yeh maal-aamad cancel ho chuki hai". */
    message: string;
    date?: string | null;
    voucher?: string | null;
    voucherId?: number | null;
    showVoucher?: boolean;
}) {
    return (
        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
            <Ban className="size-4 shrink-0" />
            <span>
                <b>{message}</b>
                {date ? ` (${date})` : ''} — is ka koi asar hisaab ya stock par
                baqi nahi.
            </span>
            {showVoucher && voucher && voucherId && (
                <a
                    href={`/accounting/journals/${voucherId}`}
                    className="font-medium underline underline-offset-2"
                >
                    Ulta voucher {voucher}
                </a>
            )}
        </div>
    );
}
