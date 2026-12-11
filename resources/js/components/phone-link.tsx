import { MessageCircle, Phone } from 'lucide-react';
import { whatsappUrl } from '@/lib/format';

/**
 * A phone number the owner can tap: the number itself dials (tel:), and a
 * small green WhatsApp button opens a chat. Shows a dash when there is no
 * number. Use it anywhere a customer, supplier or worker phone is shown.
 */
export function PhoneLink({
    phone,
    message = '',
    showWhatsapp = true,
    className = '',
}: {
    phone: string | null | undefined;
    /** Optional text pre-filled in the WhatsApp chat. */
    message?: string;
    showWhatsapp?: boolean;
    className?: string;
}) {
    const number = (phone ?? '').trim();
    if (!number) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span className={`inline-flex items-center gap-1.5 ${className}`}>
            <a
                href={`tel:${number.replace(/[^\d+]/g, '')}`}
                className="inline-flex min-h-9 items-center gap-1 text-primary underline-offset-2 hover:underline"
                title="Call karein"
            >
                <Phone className="size-3.5" />
                {number}
            </a>
            {showWhatsapp && (
                <a
                    href={whatsappUrl(number, message)}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex size-9 items-center justify-center rounded-md text-emerald-600 hover:bg-emerald-50 dark:hover:bg-emerald-950"
                    title="WhatsApp par baat karein"
                    aria-label="WhatsApp"
                >
                    <MessageCircle className="size-4" />
                </a>
            )}
        </span>
    );
}
