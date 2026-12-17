import { FormEvent, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { PageTabs } from '@/components/ui/page-tabs';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

interface MatterRef {
    id: string;
    number: string;
    name: string;
}

interface AlertRow {
    id: string;
    check_key: string;
    area: string;
    area_label: string;
    severity: 'serious' | 'attention';
    title: string;
    reason: string;
    suggested_fix: string;
    amount_label: string | null;
    status: 'open' | 'reviewed';
    detected_on: string;
    reviewed_on: string | null;
    review_note: string | null;
    matter: MatterRef | null;
}

interface Props {
    period: 'today' | 'week' | 'month';
    alerts: AlertRow[];
    counts: { today: number; week: number; month: number };
    canManageSettings: boolean;
    canViewReport: boolean;
}

export default function ComplianceIndex({ period, alerts, counts, canManageSettings, canViewReport }: Props) {
    return (
        <AppLayout title="Health check">
            <Head title="Health check" />

            <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Health check</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        What needs attention in the firm’s records. Each item says why it appeared and what to do next.
                    </p>
                </div>
                <div className="flex gap-2">
                    {canViewReport && (
                        <Button asChild variant="outline" size="sm">
                            <Link href="/compliance/report">Monthly report</Link>
                        </Button>
                    )}
                    {canManageSettings && (
                        <Button asChild variant="outline" size="sm">
                            <Link href="/settings?section=health">Settings</Link>
                        </Button>
                    )}
                </div>
            </div>

            <PageTabs
                tabs={[
                    { key: 'today', label: 'Today', count: counts.today },
                    { key: 'week', label: 'This week', count: counts.week },
                    { key: 'month', label: 'This month', count: counts.month },
                ]}
                value={period}
                onChange={(key) => router.get('/compliance', { period: key }, { preserveScroll: true })}
            />

            {alerts.length === 0 ? (
                <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="p-6">
                        <p className="text-sm font-semibold text-foreground">Nothing needs attention</p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {period === 'today'
                                ? 'No serious problems, and nothing new since yesterday.'
                                : period === 'week'
                                    ? 'Nothing in this list was flagged this week.'
                                    : 'Nothing in this list was flagged this month.'}
                        </p>
                    </CardContent>
                </Card>
            ) : (
                <div className="space-y-3">
                    {alerts.map((alert) => (
                        <AlertCard key={alert.id} alert={alert} />
                    ))}
                </div>
            )}
        </AppLayout>
    );
}

function AlertCard({ alert }: { alert: AlertRow }) {
    const [open, setOpen] = useState(false);
    const [note, setNote] = useState(alert.review_note ?? '');
    const [saving, setSaving] = useState(false);
    const serious = alert.severity === 'serious';

    function submit(event: FormEvent) {
        event.preventDefault();
        setSaving(true);
        router.post(`/compliance/${alert.id}/review`, { note }, {
            preserveScroll: true,
            onFinish: () => setSaving(false),
        });
    }

    return (
        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
            <CardContent className="space-y-3 p-6">
                <div className="flex flex-wrap items-center gap-2">
                    <span className={cn(
                        'rounded-full px-2 py-0.5 text-xs font-semibold',
                        serious ? 'bg-destructive/10 text-destructive' : 'bg-amber-100 text-amber-800',
                    )}>
                        {serious ? 'Serious' : 'Needs attention'}
                    </span>
                    <span className="text-xs text-muted-foreground">{alert.area_label}</span>
                    {alert.status === 'reviewed' && (
                        <span className="text-xs text-muted-foreground">Reviewed {alert.reviewed_on}</span>
                    )}
                    <span className="ml-auto text-xs text-muted-foreground">Flagged {alert.detected_on}</span>
                </div>
                <div>
                    <p className="text-base font-semibold text-foreground">{alert.title}</p>
                    {alert.matter && (
                        <Link href={`/matters/${alert.matter.id}`} className="text-sm text-primary hover:underline">
                            {alert.matter.number} — {alert.matter.name}
                        </Link>
                    )}
                </div>
                <p className="text-sm text-foreground">{alert.reason}</p>
                {alert.amount_label && (
                    <p className="text-sm font-medium text-foreground">{alert.amount_label}</p>
                )}
                <p className="text-sm text-muted-foreground">
                    <span className="font-medium text-foreground">Suggested fix. </span>
                    {alert.suggested_fix}
                </p>
                {alert.review_note && (
                    <p className="text-sm text-muted-foreground">Note: {alert.review_note}</p>
                )}
                {open ? (
                    <form onSubmit={submit} className="space-y-2">
                        <Textarea
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                            placeholder="Short note, for the audit trail"
                            minLength={3}
                            required
                        />
                        <div className="flex gap-2">
                            <Button type="submit" size="sm" disabled={saving || note.trim().length < 3}>
                                {saving ? 'Saving…' : 'Mark as reviewed'}
                            </Button>
                            <Button type="button" size="sm" variant="outline" onClick={() => setOpen(false)}>Cancel</Button>
                        </div>
                    </form>
                ) : (
                    <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                        {alert.status === 'reviewed' ? 'Update the note' : 'Mark as reviewed'}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}
