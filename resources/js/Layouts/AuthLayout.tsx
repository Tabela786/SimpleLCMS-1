import { useEffect } from 'react';
import { usePage } from '@inertiajs/react';
import type { PageProps } from '@/types';
import { applyTheme } from '@/lib/theme';
import BrandLogo from '@/components/BrandLogo';

interface AuthLayoutProps {
    children: React.ReactNode;
    title: string;
    description?: string;
    /** Kept so existing auth pages can pass it. The split marketing layout is no longer used. */
    split?: boolean;
    brandHeadline?: string;
    brandSubheadline?: string;
    belowCard?: React.ReactNode;
}

export default function AuthLayout({ children, title, description, belowCard }: AuthLayoutProps) {
    const { flash, theme } = usePage<PageProps>().props;

    useEffect(() => {
        applyTheme(theme);
    }, [theme]);

    return (
        <div className="flex min-h-screen items-center justify-center bg-[#F7F5EE] px-4 py-10">
            <div className="w-full max-w-[420px]">
                <div className="overflow-hidden rounded-[16px] border border-[#E3E6EA] bg-white shadow-[0_8px_24px_rgba(19,44,51,0.06)]">
                    <div className="flex justify-center px-7 py-7">
                        <BrandLogo />
                    </div>
                    <div className="border-t border-[#E3E6EA]" />
                    <div className="px-7 py-7">
                        <div className="mb-6 text-center">
                            <h1
                                className="text-2xl font-normal tracking-tight text-[#132C33]"
                                style={{ fontFamily: "Georgia, 'Times New Roman', serif" }}
                            >
                                {title}
                            </h1>
                            {description && (
                                <p className="mt-2 text-sm text-[#5C6B73]">{description}</p>
                            )}
                        </div>

                        {flash.success && (
                            <div className="flash-success mb-4">
                                {flash.success}
                            </div>
                        )}
                        {flash.error && (
                            <div className="flash-error mb-4">
                                {flash.error}
                            </div>
                        )}

                        {children}
                    </div>
                </div>

                {belowCard}

                <p className="mt-5 text-center text-xs text-[#6B7780]">
                    Simple Case Management · Case management for UK law firms.
                </p>
            </div>
        </div>
    );
}
