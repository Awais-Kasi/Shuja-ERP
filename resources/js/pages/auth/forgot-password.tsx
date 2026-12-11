// Components
import { Form, Head } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    return (
        <>
            <Head title="Password bhool gaye" />

            {status && (
                <div className="mb-4 text-center text-sm font-medium text-green-600">
                    {status}
                </div>
            )}

            <div className="space-y-6">
                <Form {...email.form()}>
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    autoComplete="off"
                                    autoFocus
                                    placeholder="email@example.com"
                                />

                                <InputError message={errors.email} />
                            </div>

                            <div className="my-6 flex items-center justify-start">
                                <Button
                                    className="auth-btn w-full border-0 text-white transition-transform hover:-translate-y-0.5"
                                    style={{
                                        backgroundImage:
                                            'linear-gradient(90deg,#4f46e5,#7c3aed,#4f46e5)',
                                    }}
                                    disabled={processing}
                                    data-test="email-password-reset-link-button"
                                >
                                    <span className="sheen" />
                                    {processing && (
                                        <LoaderCircle className="h-4 w-4 animate-spin" />
                                    )}
                                    Naya Password ka Link Bhejein
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <div className="text-muted-foreground space-x-1 text-center text-sm">
                    <span>Ya wapas</span>
                    <TextLink href={login()}>login</TextLink>
                    <span>par jayein</span>
                </div>
            </div>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Password bhool gaye?',
    description:
        'Apna email likhein — naya password banane ka link email par aa jayega',
};
