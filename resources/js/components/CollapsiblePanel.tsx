import { useState } from 'react';
import { ChevronDown } from 'lucide-react';
import { cn } from '@/lib/utils';

interface CollapsiblePanelProps {
    children: React.ReactNode;
    /** Label while the panel is closed. */
    showLabel?: string;
    /** Label while the panel is open. */
    hideLabel?: string;
    className?: string;
}

/**
 * A small toggle that keeps a summary block on the page, closed until asked for.
 * Nothing inside is removed — it is only hidden until the button is pressed.
 */
export function CollapsiblePanel({
    children,
    showLabel = 'Show overview',
    hideLabel = 'Hide overview',
    className,
}: CollapsiblePanelProps) {
    const [open, setOpen] = useState(false);

    return (
        <div className={cn('mb-4', className)}>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className="inline-flex items-center gap-1.5 rounded-lg border border-border/70 bg-card px-3 py-1.5 text-sm font-medium text-foreground shadow-sm transition-colors hover:bg-muted/50"
            >
                <ChevronDown
                    className={cn('h-4 w-4 shrink-0 text-muted-foreground transition-transform duration-200', !open && '-rotate-90')}
                    aria-hidden
                />
                {open ? hideLabel : showLabel}
            </button>
            {open && <div className="mt-3">{children}</div>}
        </div>
    );
}
