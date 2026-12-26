import { Head, Link, useForm } from '@inertiajs/react';
import AuthLayout from '@/Layouts/AuthLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Props {
    status?: string;
}

export default function ForgotPassword({ status }: Props) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/forgot-password');
    };

    return (
        <AuthLayout title="Reset your password" description="Enter your email and we'll send you a reset link">
            <Head title="Forgot Password" />

            {status && (
                <div className="mb-4 rounded-md bg-green-50 border border-green-200 px-4 py-3 text-sm text-green-800">
                    {status}
                </div>
            )}

            <form onSubmit={submit} className="space-y-5">
                <div className="space-y-2">
                    <Label htmlFor="email">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        autoFocus
                        autoComplete="email"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        placeholder="you@lawfirm.co.uk"
                        className="h-11 rounded-[8px] border-[#D5DCE0] bg-white px-3 text-sm shadow-none focus-visible:ring-2 focus-visible:ring-[#007A78] focus-visible:ring-offset-0"
                    />
                    {errors.email && <p className="text-xs text-destructive">{errors.email}</p>}
                </div>

                <Button type="submit" className="h-[46px] w-full rounded-full bg-[#007A78] font-bold text-white hover:bg-[#006361]" disabled={processing}>
                    {processing ? 'Sending…' : 'Send reset link'}
                </Button>
            </form>

            <p className="mt-4 text-center text-sm text-muted-foreground">
                <Link href="/login" className="font-medium text-[#007A78] underline underline-offset-2 hover:text-[#006361]">
                    Back to sign in
                </Link>
            </p>
        </AuthLayout>
    );
}
