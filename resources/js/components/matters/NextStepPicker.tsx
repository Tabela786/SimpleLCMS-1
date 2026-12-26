import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate } from '@/lib/utils';
import { ListTodo } from 'lucide-react';

export const NEXT_STEP_PRESETS = [
    'Send Client Care & Authority',
    'Issue invoice',
    'Complete conflict check',
    'Complete ID / AML checks',
    'Await client documents',
    'Draft letter to other party',
] as const;

const LEGACY_LETTER_STEPS = ['Send client care letter', 'Send Letter of Authority'];

function presetSelected(preset: string, nextStep?: string | null): boolean {
    if (nextStep === preset) return true;
    return preset === 'Send Client Care & Authority' && !!nextStep && LEGACY_LETTER_STEPS.includes(nextStep);
}

interface Props {
    matterId: string;
    nextStep?: string | null;
    nextStepDue?: string | null;
    canEdit: boolean;
    compact?: boolean;
    onSaved?: () => void;
}

export default function NextStepPicker({
    matterId,
    nextStep,
    nextStepDue,
    canEdit,
    compact = false,
    onSaved,
}: Props) {
    const [custom, setCustom] = useState('');
    const [due, setDue] = useState(nextStepDue ? String(nextStepDue).slice(0, 10) : '');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const save = (step: string | null) => {
        if (!canEdit) return;
        setSaving(true);
        setError(null);
        router.put(`/matters/${matterId}/next-step`, {
            next_step: step,
            next_step_due: due || null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setCustom('');
                onSaved?.();
            },
            onError: (errors) => setError(Object.values(errors).flat().join(' ') || 'Could not save the next step.'),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className={compact ? 'space-y-3' : 'rounded-xl border border-border/60 bg-card px-4 py-3 shadow-sm'}>
            {!compact && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2 min-w-0">
                        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-foreground text-background">
                            <ListTodo className="h-3.5 w-3.5" />
                        </span>
                        <div className="min-w-0">
                            <p className="text-xs font-semibold uppercase tracking-widest text-muted-foreground">Next Step</p>
                            <p className="text-sm font-semibold text-foreground truncate">
                                {nextStep || 'No next step set'}
                                {nextStepDue ? ` · due ${formatDate(nextStepDue)}` : ''}
                            </p>
                        </div>
                    </div>
                    {canEdit && nextStep && (
                        <Button type="button" variant="outline" size="sm" disabled={saving} onClick={() => save(null)}>
                            Clear
                        </Button>
                    )}
                </div>
            )}

            {canEdit ? (
                <div className="space-y-3">
                    <div className="flex flex-wrap gap-2">
                        {NEXT_STEP_PRESETS.map((preset) => (
                            <Button
                                key={preset}
                                type="button"
                                size="sm"
                                variant={presetSelected(preset, nextStep) ? 'default' : 'outline'}
                                disabled={saving}
                                onClick={() => save(preset)}
                            >
                                {preset}
                            </Button>
                        ))}
                    </div>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_auto_auto] sm:items-end">
                        <div className="space-y-1.5">
                            <Label htmlFor={`next-step-custom-${matterId}`} className="text-xs">Custom next step</Label>
                            <Input
                                id={`next-step-custom-${matterId}`}
                                value={custom}
                                onChange={(e) => setCustom(e.target.value)}
                                placeholder="Type a next step"
                                className="h-10"
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor={`next-step-due-${matterId}`} className="text-xs">Due date (optional)</Label>
                            <Input
                                id={`next-step-due-${matterId}`}
                                type="date"
                                value={due}
                                onChange={(e) => setDue(e.target.value)}
                                className="h-10"
                            />
                        </div>
                        <Button
                            type="button"
                            disabled={saving || !custom.trim()}
                            onClick={() => save(custom.trim())}
                        >
                            {saving ? 'Saving…' : 'Save'}
                        </Button>
                    </div>
                    {error && <p className="text-xs text-destructive">{error}</p>}
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {nextStep || 'No next step set'}
                    {nextStepDue ? ` · due ${formatDate(nextStepDue)}` : ''}
                </p>
            )}
        </div>
    );
}
