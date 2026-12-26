import { useRef } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { formatUkDate } from '@/lib/utils';
import type { ConflictCheckView } from '@/types';

interface Props {
    check: ConflictCheckView;
    canClearConflicts: boolean;
}

export default function ConflictCheckShow({ check, canClearConflicts }: Props) {
    const decisionRef = useRef<'reviewed_and_cleared' | 'conflict_confirmed'>('reviewed_and_cleared');
    const { data, setData, post, processing, errors, transform } = useForm({
        decision: 'reviewed_and_cleared',
        reason: '',
    });
    transform((form) => ({ ...form, decision: decisionRef.current }));

    const submit = (decision: 'reviewed_and_cleared' | 'conflict_confirmed') => {
        decisionRef.current = decision;
        post(`/conflict-checks/${check.id}/review`);
    };

    return (
        <AppLayout title="Conflict check">
            <Head title="Conflict check" />
            <div className="max-w-3xl mx-auto space-y-6">
                <Button asChild variant="ghost" size="sm" className="text-muted-foreground">
                    <Link href="/conflict-checks">
                        <ArrowLeft className="h-4 w-4 mr-2" />
                        Conflict checks
                    </Link>
                </Button>

                <h1 className="text-2xl font-extrabold tracking-tight">Conflict check</h1>
                <Card className="surface-card">
                    <CardHeader>
                        <CardTitle className="text-xl tracking-tight">{check.result_label}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4 text-sm">
                        <p><span className="text-muted-foreground">Searched for:</span> {check.search_term}</p>
                        <p><span className="text-muted-foreground">Run by:</span> {check.performed_by ?? 'Unknown'} on {formatUkDate(check.performed_at)}</p>
                        {check.matter?.matter_number && (
                            <p>
                                <span className="text-muted-foreground">Matter:</span>{' '}
                                <Link href={`/matters/${check.matter.id}`} className="text-primary hover:underline">
                                    {check.matter.matter_number} · {check.matter.name}
                                </Link>
                            </p>
                        )}
                        {check.matches?.length === 0 && <p>Nothing in this firm’s records matched.</p>}
                        {check.matches?.map((match) => (
                            <div key={`${match.kind}-${match.record_id}`} className="rounded-lg border border-border/60 p-3">
                                <p className="font-medium">{match.label}{match.detail ? ` · ${match.detail}` : ''}</p>
                                <ul className="mt-2 list-disc pl-4 text-muted-foreground">
                                    {match.reasons.map((reason) => <li key={reason}>{reason}</li>)}
                                </ul>
                            </div>
                        ))}
                        {check.review_reason && (
                            <div className="rounded-lg border border-border/60 p-3">
                                <p className="text-muted-foreground">Decision by {check.reviewed_by ?? 'a partner'} on {formatUkDate(check.reviewed_at)}</p>
                                <p className="mt-1">{check.review_reason}</p>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {check.result === 'conflict_found' && canClearConflicts && (
                    <Card className="surface-card">
                        <CardHeader>
                            <CardTitle className="text-base">Record a decision</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <p className="text-sm text-muted-foreground">The reason is kept with the check. It cannot be deleted.</p>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Written reason</Label>
                                <Textarea value={data.reason} onChange={(event) => setData('reason', event.target.value)} rows={4} />
                                {errors.reason && <p className="text-xs text-destructive">{errors.reason}</p>}
                                {errors.decision && <p className="text-xs text-destructive">{errors.decision}</p>}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" disabled={processing} onClick={() => submit('reviewed_and_cleared')}>
                                    Reviewed and cleared
                                </Button>
                                <Button type="button" variant="outline" disabled={processing} onClick={() => submit('conflict_confirmed')}>
                                    Conflict confirmed — do not act
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {check.result === 'conflict_found' && !canClearConflicts && (
                    <p className="text-sm text-muted-foreground">A partner, or someone allowed to clear conflicts, must decide this check.</p>
                )}
            </div>
        </AppLayout>
    );
}
