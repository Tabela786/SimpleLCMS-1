import { Link } from '@inertiajs/react';
import { useInstallPrompt } from '@/lib/installPrompt';

export default function LoginInstallCard() {
    const { canInstall, installing, standalone, install } = useInstallPrompt();

    if (standalone) {
        return (
            <p className="mt-4 text-center text-xs text-[#6B7780]">
                <Link href="/install-app" className="underline underline-offset-2 hover:text-[#132C33]">
                    How to use the app
                </Link>
            </p>
        );
    }

    return (
        <div className="mt-4 rounded-[16px] border border-[#E3E6EA] bg-white p-5 shadow-[0_8px_24px_rgba(19,44,51,0.06)]">
            <div className="flex items-start gap-3">
                <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#E6F4F3] text-[#007A78]">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                        <rect x="7" y="2.5" width="10" height="19" rx="2" />
                        <path d="M12 8v6" />
                        <path d="M9.5 12.5 12 15l2.5-2.5" />
                        <path d="M10.5 18.5h3" />
                    </svg>
                </span>
                <div className="min-w-0">
                    <h2
                        className="text-base font-normal tracking-tight text-[#132C33]"
                        style={{ fontFamily: "Georgia, 'Times New Roman', serif" }}
                    >
                        Use Simple Case Management as an app
                    </h2>
                    <p className="mt-1 text-sm text-[#5C6B73]">
                        Add Simple Case Management to your phone home screen for quicker access to your matters, tasks and key dates.
                    </p>
                </div>
            </div>
            <div className="mt-4 space-y-2">
                {canInstall && (
                    <button
                        type="button"
                        onClick={install}
                        disabled={installing}
                        className="h-[46px] w-full rounded-full bg-[#007A78] text-sm font-bold text-white transition-colors hover:bg-[#006361] disabled:opacity-60"
                    >
                        {installing ? 'Installing…' : 'Install app'}
                    </button>
                )}
                <Link
                    href="/install-app"
                    className="flex h-[46px] w-full items-center justify-center rounded-full border border-[#D5DCE0] text-sm font-bold text-[#132C33] hover:bg-[#F7F5EE]"
                >
                    How to install & use the app
                </Link>
            </div>
        </div>
    );
}
