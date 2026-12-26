import { cn } from '@/lib/utils';

type BrandLogoProps = {
    /** Dark surfaces use the light ring colours so the mark stays readable. */
    variant?: 'light' | 'dark';
    /** Compact lockup for the sidebar header. */
    compact?: boolean;
    className?: string;
};

export function BrandMark({
    variant = 'light',
    className,
}: {
    variant?: 'light' | 'dark';
    className?: string;
}) {
    const left = variant === 'dark' ? '#14B8A6' : '#007A78';
    const right = variant === 'dark' ? '#FFFFFF' : '#132C33';

    return (
        <svg
            xmlns="http://www.w3.org/2000/svg"
            viewBox="8 28 144 104"
            aria-hidden="true"
            className={cn('shrink-0', className)}
        >
            <circle cx="58" cy="80" r="40" fill="none" stroke={left} strokeWidth="13" />
            <circle cx="102" cy="80" r="40" fill="none" stroke={right} strokeWidth="13" />
            <path d="M58 40 A40 40 0 0 1 98 80" fill="none" stroke={left} strokeWidth="13" />
        </svg>
    );
}

export default function BrandLogo({ variant = 'light', compact = false, className }: BrandLogoProps) {
    const simpleColor = variant === 'dark' ? '#FFFFFF' : '#007A78';
    const subtitleColor = variant === 'dark' ? 'rgba(255,255,255,0.72)' : '#2B3A42';

    return (
        <span
            className={cn('inline-flex min-w-0 items-center', compact ? 'gap-2.5' : 'gap-3', className)}
            role="img"
            aria-label="SIMPLE Case Management"
        >
            <BrandMark
                variant={variant}
                className={compact ? 'h-9 w-auto aspect-[144/104]' : 'h-12 w-auto aspect-[144/104] sm:h-[3.25rem]'}
            />
            <span className="min-w-0 leading-none">
                <span
                    className={cn(
                        'block font-bold uppercase tracking-tight',
                        compact ? 'text-lg' : 'text-2xl sm:text-3xl',
                    )}
                    style={{ color: simpleColor }}
                >
                    SIMPLE
                </span>
                <span
                    className={cn(
                        'mt-0.5 block truncate font-medium',
                        compact ? 'text-xs' : 'text-sm sm:text-base',
                    )}
                    style={{ color: subtitleColor }}
                >
                    Case Management
                </span>
            </span>
        </span>
    );
}
