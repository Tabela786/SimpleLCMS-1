import { Head, useForm } from '@inertiajs/react';
import AuthLayout from '@/Layouts/AuthLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Props {
    token: string;
    email: string;
}

export default function ResetPassword({ token, email }: Props) {
    const { data, setData, post, processing, errors } = useForm({
        token,
        email,
        password: '',
        password_confirmation: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/reset-password');
    };

    return (
        <AuthLayout title="Set new password" description="Choose a strong password for your account">
            <Head title="Reset Password" />

            <form onSubmit={submit} className="space-y-5">
                <div className="space-y-2">
                    <Label htmlFor="email">Email address</Label>
                    <Input id="email" type="email" value={data.email} readOnly className="bg-muted" />
                </div>

                <div className="space-y-2">
                    <Label htmlFor="password">New password</Label>
                    <Input
                        id="password"
                        type="password"
                        autoFocus
                        autoComplete="new-password"
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        placeholder="Minimum 12 characters"
                        className="h-11 rounded-[8px] border-[#D5DCE0] bg-white px-3 text-sm shadow-none focus-visible:ring-2 focus-visible:ring-[#007A78] focus-visible:ring-offset-0"
                    />
                    {errors.password && <p className="text-xs text-destructive">{errors.password}</p>}
                </div>

                <div className="space-y-2">
                    <Label htmlFor="password_confirmation">Confirm new password</Label>
                    <Input
                        id="password_confirmation"
                        type="password"
                        autoComplete="new-password"
                        value={data.password_confirmation}
                        onChange={(e) => setData('password_confirmation', e.target.value)}
                        className="h-11 rounded-[8px] border-[#D5DCE0] bg-white px-3 text-sm shadow-none focus-visible:ring-2 focus-visible:ring-[#007A78] focus-visible:ring-offset-0"
                    />
                </div>

                <Button type="submit" className="h-[46px] w-full rounded-full bg-[#007A78] font-bold text-white hover:bg-[#006361]" disabled={processing}>
                    {processing ? 'Saving…' : 'Reset password'}
                </Button>
            </form>
        </AuthLayout>
    );
}
