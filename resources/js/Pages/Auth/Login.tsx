import { Head, Link, useForm } from '@inertiajs/react';
import AuthLayout from '@/Layouts/AuthLayout';
import LoginInstallCard from '@/components/LoginInstallCard';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Props {
    canResetPassword: boolean;
    status?: string;
}

const fieldClass =
    'h-11 rounded-[8px] border-[#D5DCE0] bg-white px-3 text-sm text-[#132C33] shadow-none focus-visible:ring-2 focus-visible:ring-[#007A78] focus-visible:ring-offset-0';

export default function Login({ canResetPassword, status }: Props) {
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/login');
    };

    return (
        <AuthLayout
            title="Sign in"
            description="Welcome back. Please sign in to continue."
            belowCard={<LoginInstallCard />}
        >
            <Head title="Sign In" />

            {status && (
                <div className="mb-4 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                    {status}
                </div>
            )}

            <form onSubmit={submit} className="space-y-5">
                <div className="space-y-1.5">
                    <Label htmlFor="email" className="text-xs font-bold text-[#132C33]">
                        Email address
                    </Label>
                    <Input
                        id="email"
                        type="email"
                        autoComplete="email"
                        autoFocus
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        placeholder="you@lawfirm.co.uk"
                        className={fieldClass}
                    />
                    {errors.email && <p className="text-xs text-destructive">{errors.email}</p>}
                </div>

                <div className="space-y-1.5">
                    <Label htmlFor="password" className="text-xs font-bold text-[#132C33]">
                        Password
                    </Label>
                    <Input
                        id="password"
                        type="password"
                        autoComplete="current-password"
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        className={fieldClass}
                    />
                    {errors.password && <p className="text-xs text-destructive">{errors.password}</p>}
                </div>

                <div className="flex items-center justify-between gap-3">
                    <label className="flex items-center gap-2">
                        <input
                            id="remember"
                            type="checkbox"
                            className="h-4 w-4 rounded-sm border-[#D5DCE0] accent-[#007A78]"
                            checked={data.remember}
                            onChange={(e) => setData('remember', e.target.checked)}
                        />
                        <span className="text-sm text-[#5C6B73]">Remember me</span>
                    </label>
                    {canResetPassword && (
                        <Link href="/forgot-password" className="text-sm text-[#007A78] underline underline-offset-2 hover:text-[#006361]">
                            Forgotten your password?
                        </Link>
                    )}
                </div>

                <button
                    type="submit"
                    disabled={processing}
                    className="h-[46px] w-full rounded-full bg-[#007A78] text-sm font-bold text-white transition-colors hover:bg-[#006361] disabled:opacity-60"
                >
                    {processing ? 'Signing in…' : 'Sign in'}
                </button>
            </form>
        </AuthLayout>
    );
}
