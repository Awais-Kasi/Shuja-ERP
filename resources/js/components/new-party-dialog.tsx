import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/hooks/use-permissions';

export type Party = { id: number; code: string; name: string };

/** The server's reason a save failed, in words the owner understands. */
async function failureMessage(res: Response, label: string): Promise<string> {
    if (res.status === 403) {
        return `Aap ko naya ${label} banane ki ijazat nahi.`;
    }
    if (res.status === 419) {
        return 'Page purana ho gaya — page refresh karke dobara koshish karein.';
    }
    if (res.status === 422) {
        try {
            const body = (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            const first = Object.values(body.errors ?? {})[0]?.[0];
            if (first || body.message) {
                return (first ?? body.message) as string;
            }
        } catch {
            // Not JSON — fall through to the general message.
        }
    }
    return 'Nahi ban saka. Dobara koshish karein.';
}

/** Read a cookie value (used for the XSRF token on the fetch POST). */
function readCookie(name: string): string {
    const m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * "+ Naya Gahak / Supplier" — a tiny inline create (Naam + Phone only) that
 * posts to a JSON endpoint and hands the new party back via onCreated, WITHOUT an
 * Inertia visit — so a half-filled Quick Sale/Purchase is never lost. Auto-coded
 * on the server.
 */
export function NewPartyDialog({
    kind,
    onCreated,
}: {
    kind: 'customer' | 'supplier';
    onCreated: (party: Party) => void;
}) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const { can } = usePermissions();

    const label = kind === 'customer' ? 'Gahak' : 'Supplier';
    const url =
        kind === 'customer'
            ? '/sales/customers/quick'
            : '/purchase/suppliers/quick';

    const submit = async () => {
        if (!name.trim()) {
            setError('Naam likhein.');
            return;
        }
        setSaving(true);
        setError('');
        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    name: name.trim(),
                    phone: phone.trim(),
                }),
            });
            if (!res.ok) {
                setError(await failureMessage(res, label));
                setSaving(false);
                return;
            }
            const party = (await res.json()) as Party;
            onCreated(party);
            setName('');
            setPhone('');
            setSaving(false);
            setOpen(false);
        } catch {
            setError('Nahi ban saka. Internet check karein.');
            setSaving(false);
        }
    };

    // No "+ Naya" button for a login that may not add one (the server says no anyway).
    if (
        !can(
            kind === 'customer'
                ? 'sales.customer.manage'
                : 'purchase.supplier.manage',
        )
    ) {
        return null;
    }

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-11 gap-1 px-3 text-sm md:h-9"
                    aria-label={`Naya ${label}`}
                >
                    <Plus className="size-4" /> Naya
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>Naya {label}</DialogTitle>
                </DialogHeader>
                <div className="grid gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="np-name">Naam</Label>
                        <Input
                            id="np-name"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    void submit();
                                }
                            }}
                            placeholder="Naam likhein"
                            autoFocus
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="np-phone">
                            Phone{' '}
                            <span className="text-muted-foreground font-normal">
                                (zaroori nahi)
                            </span>
                        </Label>
                        <Input
                            id="np-phone"
                            value={phone}
                            onChange={(e) => setPhone(e.target.value)}
                            placeholder="0300-1234567"
                        />
                    </div>
                    {error && (
                        <p className="text-destructive text-xs">{error}</p>
                    )}
                </div>
                <DialogFooter className="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        className="h-11 md:h-9"
                        onClick={() => setOpen(false)}
                    >
                        Nahi
                    </Button>
                    <Button
                        type="button"
                        className="h-11 md:h-9"
                        onClick={submit}
                        disabled={saving}
                    >
                        {saving ? 'Save ho raha hai…' : 'Save Karein'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
