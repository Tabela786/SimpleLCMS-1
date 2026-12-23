import * as React from 'react';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * The standard data table.
 *
 * Every list and report view shares these components so tables read the same
 * everywhere: 14px body text, 12px quiet uppercase headers, and one row
 * height. Pass className for things that are genuinely per-column --
 * alignment, responsive hiding, widths -- but not for size, weight or
 * padding, which live here on purpose.
 */

const Table = React.forwardRef<HTMLTableElement, React.HTMLAttributes<HTMLTableElement>>(
    ({ className, ...props }, ref) => (
        <table
            ref={ref}
            className={cn('w-full caption-bottom border-collapse text-sm', className)}
            {...props}
        />
    ),
);
Table.displayName = 'Table';

const TableHeader = React.forwardRef<HTMLTableSectionElement, React.HTMLAttributes<HTMLTableSectionElement>>(
    ({ className, ...props }, ref) => (
        <thead ref={ref} className={cn('[&_tr]:border-b', className)} {...props} />
    ),
);
TableHeader.displayName = 'TableHeader';

const TableBody = React.forwardRef<HTMLTableSectionElement, React.HTMLAttributes<HTMLTableSectionElement>>(
    ({ className, ...props }, ref) => (
        <tbody ref={ref} className={cn('[&_tr:last-child]:border-0', className)} {...props} />
    ),
);
TableBody.displayName = 'TableBody';

const TableFooter = React.forwardRef<HTMLTableSectionElement, React.HTMLAttributes<HTMLTableSectionElement>>(
    ({ className, ...props }, ref) => (
        <tfoot
            ref={ref}
            className={cn('border-t border-border bg-muted/30 font-semibold [&>tr]:last:border-b-0', className)}
            {...props}
        />
    ),
);
TableFooter.displayName = 'TableFooter';

const TableRow = React.forwardRef<HTMLTableRowElement, React.HTMLAttributes<HTMLTableRowElement>>(
    ({ className, ...props }, ref) => (
        <tr
            ref={ref}
            className={cn(
                'border-b border-border/60 transition-colors hover:bg-muted/40 data-[state=selected]:bg-muted',
                className,
            )}
            {...props}
        />
    ),
);
TableRow.displayName = 'TableRow';

/**
 * Header cell. Quiet and small on purpose -- a header should label the column,
 * not compete with the data underneath it.
 */
const TableHead = React.forwardRef<HTMLTableCellElement, React.ThHTMLAttributes<HTMLTableCellElement>>(
    ({ className, ...props }, ref) => (
        <th
            ref={ref}
            className={cn(
                'h-9 px-4 text-left align-middle text-[11px] font-semibold uppercase tracking-wider text-muted-foreground',
                'whitespace-nowrap [&:has([role=checkbox])]:pr-0',
                className,
            )}
            {...props}
        />
    ),
);
TableHead.displayName = 'TableHead';

const TableCell = React.forwardRef<HTMLTableCellElement, React.TdHTMLAttributes<HTMLTableCellElement>>(
    ({ className, ...props }, ref) => (
        <td
            ref={ref}
            className={cn('px-4 py-2.5 align-middle [&:has([role=checkbox])]:pr-0', className)}
            {...props}
        />
    ),
);
TableCell.displayName = 'TableCell';

const TableCaption = React.forwardRef<HTMLTableCaptionElement, React.HTMLAttributes<HTMLTableCaptionElement>>(
    ({ className, ...props }, ref) => (
        <caption ref={ref} className={cn('mt-4 text-sm text-muted-foreground', className)} {...props} />
    ),
);
TableCaption.displayName = 'TableCaption';

/**
 * The tinted header row used by every list view. Kept here so the tint is
 * defined once rather than guessed at per page.
 */
const TableHeaderRow = React.forwardRef<HTMLTableRowElement, React.HTMLAttributes<HTMLTableRowElement>>(
    ({ className, ...props }, ref) => (
        <TableRow className={cn('bg-muted/40 hover:bg-muted/40', className)} ref={ref} {...props} />
    ),
);
TableHeaderRow.displayName = 'TableHeaderRow';

export {
    Table,
    TableHeader,
    TableHeaderRow,
    TableBody,
    TableFooter,
    TableRow,
    TableHead,
    TableCell,
    TableCaption,
    SortableTh,
};

/**
 * Clickable table header for server-side sorting. Renders the label plus a
 * direction arrow when active; otherwise a faint affordance. Cycle
 * none -> asc -> desc lives in the parent (it owns the URL state).
 */
function SortableTh({
    label,
    sortKey,
    activeKey,
    dir,
    onSort,
    className,
    children,
}: {
    label?: React.ReactNode;
    sortKey: string;
    activeKey: string | null;
    dir: 'asc' | 'desc';
    onSort: (key: string) => void;
    className?: string;
    children?: React.ReactNode;
}) {
    const active = activeKey === sortKey;
    return (
        <TableHead className={className}>
            <button
                type="button"
                onClick={() => onSort(sortKey)}
                title={active ? `Sorted ${dir === 'asc' ? 'ascending' : 'descending'} — click to change` : `Sort by ${typeof label === 'string' ? label : sortKey}`}
                aria-label={active ? `Sorted ${dir === 'asc' ? 'ascending' : 'descending'}` : `Sort by ${typeof label === 'string' ? label : sortKey}`}
                className="inline-flex items-center gap-1 transition-colors hover:text-foreground"
            >
                {children ?? label}
                {active ? (
                    dir === 'asc' ? (
                        <ArrowUp className="h-3.5 w-3.5 text-primary" />
                    ) : (
                        <ArrowDown className="h-3.5 w-3.5 text-primary" />
                    )
                ) : (
                    <ArrowUpDown className="h-3.5 w-3.5 opacity-40" />
                )}
            </button>
        </TableHead>
    );
}
