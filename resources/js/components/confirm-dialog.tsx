import {
    createContext,
    useCallback,
    useContext,
    useState,
    type ReactNode,
} from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type ConfirmOptions = {
    title: string;
    body?: string;
    confirmLabel?: string;
    cancelLabel?: string;
    destructive?: boolean;
};

type ConfirmFn = (opts: ConfirmOptions) => Promise<boolean>;

const ConfirmContext = createContext<ConfirmFn>(() => Promise.resolve(false));

/**
 * Plain-Urdu confirmation instead of the browser's raw English confirm().
 * Mounted once in the app layout; call `useConfirm()` in any page and
 * `if (await confirm({ title, body, destructive: true })) { ...do it... }`.
 * Context-based (no module singleton) so there is only ever one dialog.
 */
export function ConfirmProvider({ children }: { children: ReactNode }) {
    const [state, setState] = useState<{
        opts: ConfirmOptions;
        resolve: (ok: boolean) => void;
    } | null>(null);

    const confirm = useCallback<ConfirmFn>(
        (opts) => new Promise<boolean>((resolve) => setState({ opts, resolve })),
        [],
    );

    const close = (ok: boolean) => {
        setState((s) => {
            s?.resolve(ok);
            return null;
        });
    };

    return (
        <ConfirmContext.Provider value={confirm}>
            {children}
            <Dialog
                open={!!state}
                onOpenChange={(open) => {
                    if (!open) close(false);
                }}
            >
                {state && (
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>{state.opts.title}</DialogTitle>
                        </DialogHeader>
                        {state.opts.body && (
                            <p className="text-muted-foreground text-sm leading-relaxed">
                                {state.opts.body}
                            </p>
                        )}
                        <DialogFooter className="gap-2 sm:gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => close(false)}
                            >
                                {state.opts.cancelLabel ?? 'Nahi, rehne dein'}
                            </Button>
                            <Button
                                type="button"
                                variant={
                                    state.opts.destructive
                                        ? 'destructive'
                                        : 'default'
                                }
                                onClick={() => close(true)}
                            >
                                {state.opts.confirmLabel ?? 'Haan'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </ConfirmContext.Provider>
    );
}

export function useConfirm(): ConfirmFn {
    return useContext(ConfirmContext);
}
