import { Head, Link, usePage } from '@inertiajs/react';
import BrandLogo from '@/components/BrandLogo';
import { useInstallPrompt } from '@/lib/installPrompt';
import type { PageProps } from '@/types';

const serif = { fontFamily: "Georgia, 'Times New Roman', serif" };

const phoneSteps = [
    {
        title: 'iPhone & iPad (Safari)',
        steps: [
            <>Open Simple Case Management in <strong>Safari</strong> (not inside another app&apos;s pop-up browser).</>,
            <>Tap the <strong>Share</strong> button (square with arrow pointing up).</>,
            <>Scroll down and tap <strong>Add to Home Screen</strong>.</>,
            <>Tap <strong>Add</strong> in the top right.</>,
        ],
    },
    {
        title: 'Android (Chrome)',
        steps: [
            <>Open Simple Case Management in <strong>Chrome</strong>.</>,
            <>Tap <strong>Install Simple Case Management app now</strong> above if you see that button — or tap the <strong>three dots (⋮)</strong> in the top right.</>,
            <>Tap <strong>Install app</strong> (or <strong>Add to Home screen</strong>).</>,
            <>Tap <strong>Install</strong> to confirm.</>,
        ],
    },
    {
        title: 'Windows or Mac (Chrome / Edge)',
        steps: [
            <>Open Simple Case Management in <strong>Chrome</strong> or <strong>Edge</strong>.</>,
            <>Click the <strong>Install</strong> icon in the right-hand side of the address bar.</>,
            <>Click <strong>Install</strong>.</>,
        ],
    },
];

const useSteps = [
    { title: 'Sign in', body: 'Use the email address and password your firm set up for you. Tick Remember me on your own device so you stay signed in.' },
    { title: 'Clients & matters', body: 'Open any client or matter file to view contacts, key dates, documents and notes from one screen.' },
    { title: 'Tasks & deadlines', body: 'Check upcoming limitation dates, overdue tasks and regular client update reminders at a glance.' },
    { title: 'Letters & invoices', body: 'Send pre-filled Client Care & Authority letters or raise draft invoices when assigned to a matter.' },
    { title: 'Time & compliance', body: 'Record billable time on the go and keep conflict, ID/AML and SRA records up to date.' },
];

export default function InstallApp() {
    const { auth } = usePage<PageProps>().props;
    const signedIn = Boolean(auth.user);
    const backHref = signedIn ? '/dashboard' : '/login';
    const { canInstall, installing, install } = useInstallPrompt();

    return (
        <div className="min-h-screen bg-[#F7F5EE] px-4 py-6 sm:px-6">
            <Head title="Install the app" />
            <div className="mx-auto flex max-w-5xl items-center justify-between gap-4">
                <BrandLogo compact />
                <Link
                    href={backHref}
                    className="rounded-full border border-[#E3E6EA] bg-white px-4 py-2 text-sm font-semibold text-[#132C33] shadow-sm hover:bg-white"
                >
                    Back to Sign in
                </Link>
            </div>

            <div className="mx-auto mt-6 max-w-5xl space-y-8">
                <section className="rounded-[16px] border border-[#E3E6EA] bg-white p-6 shadow-[0_8px_24px_rgba(19,44,51,0.06)] sm:p-8">
                    <h1 className="text-2xl font-normal tracking-tight text-[#132C33] sm:text-3xl" style={serif}>
                        Install & use the Simple Case Management app
                    </h1>
                    <p className="mt-3 max-w-3xl text-sm text-[#5C6B73]">
                        Add Simple Case Management to your phone or computer so you can check matters, log time and view key dates in one tap. You do not need an app store.
                    </p>
                    {canInstall && (
                        <button
                            type="button"
                            onClick={install}
                            disabled={installing}
                            className="mt-5 h-[46px] rounded-full bg-[#007A78] px-6 text-sm font-bold text-white hover:bg-[#006361] disabled:opacity-60"
                        >
                            {installing ? 'Installing…' : 'Install Simple Case Management app now'}
                        </button>
                    )}
                </section>

                <section>
                    <h2 className="text-xl font-normal text-[#132C33]" style={serif}>Install on your phone or computer</h2>
                    <p className="mt-1 text-sm text-[#5C6B73]">Choose the device you are using. The steps take about a minute.</p>
                    <div className="mt-4 grid gap-4 md:grid-cols-3">
                        {phoneSteps.map((card, index) => (
                            <article key={card.title} className="rounded-[16px] border border-[#E3E6EA] bg-white p-5 shadow-[0_8px_24px_rgba(19,44,51,0.06)]">
                                <div className="flex items-center gap-3">
                                    <span className="flex h-8 w-8 items-center justify-center rounded-full bg-[#007A78] text-sm font-bold text-white">{index + 1}</span>
                                    <h3 className="text-sm font-semibold text-[#132C33]">{card.title}</h3>
                                </div>
                                <ol className="mt-4 list-decimal space-y-2 pl-5 text-sm text-[#5C6B73]">
                                    {card.steps.map((step, stepIndex) => (
                                        <li key={stepIndex}>{step}</li>
                                    ))}
                                </ol>
                            </article>
                        ))}
                    </div>
                </section>

                <section>
                    <h2 className="text-xl font-normal text-[#132C33]" style={serif}>How to use the Simple Case Management app</h2>
                    <p className="mt-1 text-sm text-[#5C6B73]">A short guide for everyday work across your firm.</p>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        {useSteps.map((card, index) => (
                            <article key={card.title} className="rounded-[16px] border border-[#E3E6EA] bg-white p-5 shadow-[0_8px_24px_rgba(19,44,51,0.06)]">
                                <div className="flex items-start gap-3">
                                    <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#007A78] text-sm font-bold text-white">{index + 1}</span>
                                    <div>
                                        <h3 className="text-sm font-semibold text-[#132C33]">{card.title}</h3>
                                        <p className="mt-1 text-sm text-[#5C6B73]">{card.body}</p>
                                    </div>
                                </div>
                            </article>
                        ))}
                    </div>
                </section>

                <div className="flex flex-col items-center gap-4 pb-6">
                    <Link
                        href={backHref}
                        className="rounded-full border border-[#E3E6EA] bg-white px-5 py-2.5 text-sm font-semibold text-[#132C33] shadow-sm"
                    >
                        Back to Sign in
                    </Link>
                    <p className="text-center text-xs text-[#6B7780]">
                        Simple Case Management · Case management for UK law firms.
                    </p>
                </div>
            </div>
        </div>
    );
}
