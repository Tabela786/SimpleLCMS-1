import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { ConflictCheckView } from '@/types';

export interface ConflictSubjectInput {
    name: string;
    role?: string;
    type?: string;
    email?: string;
    phone?: string;
    date_of_birth?: string;
    postcode?: string;
    company_number?: string;
    contact_id?: string;
}

function csrfToken(): string {
    return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? '';
}

async function postJson(url: string, body: unknown): Promise<{ ok: boolean; status: number; payload: any }> {
    const res = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(body),
    });
    const payload = await res.json().catch(() => null);
    return { ok: res.ok, status: res.status, payload };
}

/**
 * Runs a conflict search and, when something matches, lets a partner
 * record the decision. The parent is told only when the result allows
 * the firm to go ahead (clear, or reviewed and cleared).
 */
export default function ConflictCheckPanel({
    subjects,
    contactId,
    matterId,
    canClear,
    onResolved,
    onRecorded,
}: {
    subjects: ConflictSubjectInput[];
    contactId?: string | null;
    matterId?: string | null;
    canClear: boolean;
    onResolved: (check: ConflictCheckView | null) => void;
    onRecorded?: (check: ConflictCheckView) => void;
}) {
    const signature = JSON.stringify({ subjects, contactId, matterId });
    const [check, setCheck] = useState<ConflictCheckView | null>(null);
    const [ranFor, setRanFor] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [reason, setReason] = useState('');

    useEffect(() => {
        if (ranFor !== null && ranFor !== signature) {
            setCheck(null);
            setRanFor(null);
            setReason('');
            onResolved(null);
        }
        // The parent callback is stable enough for this reset; including it
        // would clear a finished check on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [signature]);

    const usable = subjects.some((subject) => subject.name.trim().length >= 2);

    const run = async () => {
        setBusy(true);
        setError(null);
        try {
            const { ok, payload } = await postJson('/conflict-checks', {
                contact_id: contactId || null,
                matter_id: matterId || null,
                subjects: subjects.map((subject) => ({
                    ...subject,
                    name: subject.name.trim(),
                    contact_id: subject.contact_id || null,
                })),
            });
            if (!ok || !payload?.conflict_check) {
                const message = payload?.message
                    || payload?.errors?.subjects?.[0]
                    || 'The conflict check could not be run.';
                setError(message);
                return;
            }
            const next = payload.conflict_check as ConflictCheckView;
            setCheck(next);
            setRanFor(signature);
            onRecorded?.(next);
            onResolved(next.result === 'clear' || next.result === 'reviewed_and_cleared' ? next : null);
        } catch {
            setError('The conflict check could not be run. Please try again.');
        } finally {
            setBusy(false);
        }
    };

    const review = async (decision: 'reviewed_and_cleared' | 'conflict_confirmed') => {
        if (!check) return;
        if (reason.trim().length < 10) {
            setError('Write a short reason (at least a sentence) before deciding.');
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const { ok, payload } = await postJson(`/conflict-checks/${check.id}/review`, {
                decision,
                reason: reason.trim(),
            });
            if (!ok || !payload?.conflict_check) {
                setError(payload?.message || payload?.errors?.reason?.[0] || payload?.errors?.decision?.[0] || 'The decision could not be saved.');
                return;
            }
            const next = payload.conflict_check as ConflictCheckView;
            setCheck(next);
            onRecorded?.(next);
            onResolved(next.result === 'reviewed_and_cleared' ? next : null);
        } catch {
            setError('The decision could not be saved. Please try again.');
        } finally {
            setBusy(false);
        }
    };

    const box = check?.result === 'clear' || check?.result === 'reviewed_and_cleared'
        ? 'border-emerald-200 bg-emerald-50 text-emerald-950'
        : check?.result === 'conflict_confirmed'
            ? 'border-red-200 bg-red-50 text-red-950'
            : 'border-amber-200 bg-amber-50 text-amber-950';

    return (
        <div className="space-y-3 rounded-xl border border-border/60 bg-muted/20 p-4">
            <div className="flex items-start justify-between gap-3">
                <div>
                    <p className="text-sm font-semibold text-foreground">Conflict check</p>
                    <p className="text-xs text-muted-foreground mt-1">
                        Searches this firm’s contacts, matters, other parties and staff. Nothing from another firm is included.
                    </p>
                </div>
                <Button type="button" variant="outline" size="sm" onClick={run} disabled={busy || !usable}>
                    {busy ? 'Checking…' : 'Run conflict check'}
                </Button>
            </div>

            {!usable && <p className="text-xs text-muted-foreground">Enter a name before running the check.</p>}

            {check && ranFor === signature && (
                <div className={`rounded-lg border p-3 space-y-2 ${box}`}>
                    <p className="text-sm font-semibold">{check.result_label}</p>
                    {check.matches?.length === 0 && (
                        <p className="text-sm">Nothing in this firm’s records matched.</p>
                    )}
                    {check.matches?.map((match) => (
                        <div key={`${match.kind}-${match.record_id}`} className="text-sm">
                            <p className="font-medium">{match.label}{match.detail ? ` · ${match.detail}` : ''}</p>
                            <ul className="mt-1 list-disc pl-4 text-xs">
                                {match.reasons.map((reasonLine) => (
                                    <li key={reasonLine}>{reasonLine}</li>
                                ))}
                            </ul>
                        </div>
                    ))}
                    {check.result === 'conflict_found' && canClear && (
                        <div className="space-y-2 pt-2">
                            <Label className="text-xs font-medium">Written reason</Label>
                            <Textarea
                                value={reason}
                                onChange={(event) => setReason(event.target.value)}
                                rows={3}
                                placeholder="Why the firm can act, or why it must not."
                                className="bg-background text-sm"
                            />
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" size="sm" onClick={() => review('reviewed_and_cleared')} disabled={busy}>
                                    Reviewed and cleared
                                </Button>
                                <Button type="button" size="sm" variant="outline" onClick={() => review('conflict_confirmed')} disabled={busy}>
                                    Conflict confirmed — do not act
                                </Button>
                            </div>
                        </div>
                    )}
                    {check.result === 'conflict_found' && !canClear && (
                        <p className="text-sm">A partner, or someone allowed to clear conflicts, must review this before you can continue.</p>
                    )}
                    {check.result === 'conflict_confirmed' && (
                        <p className="text-sm">This conflict is confirmed. Do not open the matter or add the client.</p>
                    )}
                    {check.review_reason && <p className="text-xs">Reason: {check.review_reason}</p>}
                </div>
            )}

            {error && <p className="text-sm text-destructive">{error}</p>}
        </div>
    );
}
