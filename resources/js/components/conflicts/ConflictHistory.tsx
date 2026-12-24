import { Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { formatUkDate } from '@/lib/utils';
import type { ConflictCheckView } from '@/types';

const tone: Record<string, string> = {
    clear: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    reviewed_and_cleared: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    conflict_found: 'bg-amber-50 text-amber-900 border-amber-200',
    conflict_confirmed: 'bg-red-50 text-red-800 border-red-200',
};

export default function ConflictHistory({
    checks,
    emptyLabel = 'No conflict check recorded',
}: {
    checks: ConflictCheckView[];
    emptyLabel?: string;
}) {
    if (checks.length === 0) {
        return <p className="px-6 py-4 text-sm text-muted-foreground">{emptyLabel}</p>;
    }

    return (
        <div className="divide-y divide-border/40">
            {checks.map((check) => (
                <div key={check.id} className="px-6 py-4 space-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline" className={`rounded-full text-xs font-medium ${tone[check.result] ?? ''}`}>
                            {check.result_label}
                        </Badge>
                        <span className="text-xs text-muted-foreground">
                            {formatUkDate(check.performed_at)}
                            {check.performed_by ? ` · ${check.performed_by}` : ''}
                        </span>
                        <Link href={`/conflict-checks/${check.id}`} className="ml-auto text-xs font-medium text-primary hover:underline">
                            View
                        </Link>
                    </div>
                    <p className="text-sm text-foreground">{check.search_term}</p>
                    {check.matches?.length > 0 && (
                        <ul className="space-y-1">
                            {check.matches.slice(0, 4).map((match) => (
                                <li key={`${match.kind}-${match.record_id}`} className="text-xs text-muted-foreground">
                                    <span className="font-medium text-foreground">{match.label}</span>
                                    {' — '}
                                    {match.reasons.join('. ')}
                                </li>
                            ))}
                        </ul>
                    )}
                    {check.notes && (
                        <p className="text-xs text-muted-foreground">Note: {check.notes}</p>
                    )}
                    {check.review_reason && (
                        <p className="text-xs text-muted-foreground">
                            {check.reviewed_by ? `${check.reviewed_by}: ` : ''}
                            {check.review_reason}
                            {check.reviewed_at ? ` (${formatUkDate(check.reviewed_at)})` : ''}
                        </p>
                    )}
                    {check.matter?.matter_number && (
                        <p className="text-xs text-muted-foreground">
                            Matter {check.matter.matter_number}
                            {check.matter.name ? ` · ${check.matter.name}` : ''}
                        </p>
                    )}
                </div>
            ))}
        </div>
    );
}
