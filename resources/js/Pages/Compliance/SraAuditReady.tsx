import { FormEvent, useMemo, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

interface RecordLink {
    id: string;
    label: string;
    href: string;
}

interface ChecklistItem {
    key: string;
    title: string;
    status: 'green' | 'amber' | 'red';
    count: number;
    summary: string;
    tip: string;
    citation: string;
    rule_url: string;
    extra_url: string | null;
    records: RecordLink[];
}

interface Dashboard {
    overall: 'green' | 'amber' | 'red';
    overall_label: string;
    generated_on: string;
    items: ChecklistItem[];
    alerts: { key: string; status: string; title: string; detail: string }[];
    honest_note: string;
}

interface Props {
    dashboard: Dashboard;
    default_from: string;
    default_to: string;
    default_from_iso: string;
    default_to_iso: string;
}

const badgeClass: Record<string, string> = {
    green: 'bg-emerald-100 text-emerald-800',
    amber: 'bg-amber-100 text-amber-800',
    red: 'bg-destructive/10 text-destructive',
};

export default function SraAuditReady({ dashboard, default_from, default_to, default_from_iso, default_to_iso }: Props) {
    const [from, setFrom] = useState(default_from_iso);
    const [to, setTo] = useState(default_to_iso);
    const [exporting, setExporting] = useState(false);
    const [showChecks, setShowChecks] = useState(false);

    const counts = useMemo(() => ({
        red: dashboard.items.filter((item) => item.status === 'red').length,
        amber: dashboard.items.filter((item) => item.status === 'amber').length,
        green: dashboard.items.filter((item) => item.status === 'green').length,
    }), [dashboard.items]);

    function exportPack(event: FormEvent) {
        event.preventDefault();
        setExporting(true);
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '/compliance/sra-audit-ready/export';
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        for (const [name, value] of Object.entries({ _token: token, from, to })) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
        setTimeout(() => setExporting(false), 1500);
    }

    return (
        <AppLayout title="SRA Audit Ready">
            <Head title="SRA Audit Ready" />

            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">SRA Audit Ready</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        Prepared {dashboard.generated_on}. Detailed checks stay hidden until you ask for them.
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button asChild variant="outline" size="sm">
                        <Link href="/compliance/registers">Compliance registers</Link>
                    </Button>
                    <Button asChild variant="outline" size="sm">
                        <Link href="/compliance">Health check</Link>
                    </Button>
                </div>
            </div>

            <Card className="mb-5 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="flex flex-col gap-4 p-6 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex flex-wrap items-center gap-3">
                        <span className={cn('rounded-full px-3 py-1 text-sm font-semibold uppercase', badgeClass[dashboard.overall])}>
                            {dashboard.overall}
                        </span>
                        <p className="text-sm text-muted-foreground">
                            {counts.red} Red · {counts.amber} Amber · {counts.green} Green
                        </p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={() => setShowChecks((value) => !value)}>
                        {showChecks ? 'Show less' : `Show more (${dashboard.items.length} checks)`}
                    </Button>
                </CardContent>
            </Card>

            <Card className="mb-5 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="p-6">
                    <p className="text-base font-semibold">Export SRA Audit Pack (ZIP)</p>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Default period is the last 12 months ({default_from} to {default_to}).
                    </p>
                    <form onSubmit={exportPack} className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                        <div className="flex h-9 items-center gap-1.5">
                            <Label htmlFor="from" className="text-xs font-medium text-muted-foreground uppercase tracking-wide">From</Label>
                            <Input id="from" type="date" className="h-9 w-[148px]" value={from} onChange={(event) => setFrom(event.target.value)} />
                        </div>
                        <div className="flex h-9 items-center gap-1.5">
                            <Label htmlFor="to" className="text-xs font-medium text-muted-foreground uppercase tracking-wide">To</Label>
                            <Input id="to" type="date" className="h-9 w-[148px]" value={to} onChange={(event) => setTo(event.target.value)} />
                        </div>
                        <Button type="submit" className="h-9" disabled={exporting}>{exporting ? 'Preparing…' : 'Export SRA Audit Pack (ZIP)'}</Button>
                    </form>
                    <p className="mt-2 text-xs text-muted-foreground">
                        {from.split('-').reverse().join('.')} to {to.split('-').reverse().join('.')}
                    </p>
                </CardContent>
            </Card>

            {showChecks && (
                <div className="space-y-3">
                    {dashboard.alerts.length > 0 && (
                        <div className={cn(
                            'rounded-xl border px-4 py-3 text-sm',
                            dashboard.overall === 'red' ? 'border-destructive/40 bg-destructive/5 text-destructive' : 'border-amber-200 bg-amber-50 text-amber-900',
                        )}>
                            <p className="font-medium">Items for the COFA, COLP and partners</p>
                            <ul className="mt-1 list-disc pl-5">
                                {dashboard.alerts.map((alert) => (
                                    <li key={alert.key}>{alert.title}: {alert.detail}</li>
                                ))}
                            </ul>
                            <p className="mt-2 text-xs">This is an in-app note only. Nothing is emailed automatically.</p>
                        </div>
                    )}

                    {dashboard.items.map((item) => (
                        <Card key={item.key} className="rounded-2xl border border-border/60 bg-card shadow-sm">
                            <CardContent className="space-y-3 p-6">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className={cn('rounded-full px-2 py-0.5 text-xs font-semibold uppercase', badgeClass[item.status])}>
                                        {item.status}
                                    </span>
                                    <span className="text-xs text-muted-foreground">{item.count} affected</span>
                                </div>
                                <p className="text-base font-semibold">{item.title}</p>
                                <p className="text-sm">{item.summary}</p>
                                {item.records.length > 0 && item.count > 0 && (
                                    <ul className="space-y-1 text-sm">
                                        {item.records.map((record) => (
                                            <li key={record.id + record.href}>
                                                <Link href={record.href} className="text-primary hover:underline">{record.label}</Link>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    <span className="font-medium text-foreground">Fix. </span>
                                    {item.tip}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {item.citation}{' '}
                                    <a href={item.rule_url} target="_blank" rel="noreferrer" className="text-primary hover:underline">SRA rule</a>
                                    {item.extra_url && (
                                        <>
                                            {' · '}
                                            <a href={item.extra_url} target="_blank" rel="noreferrer" className="text-primary hover:underline">Related SRA page</a>
                                        </>
                                    )}
                                </p>
                            </CardContent>
                        </Card>
                    ))}

                    <p className="text-xs text-muted-foreground">{dashboard.honest_note}</p>
                    <Button type="button" variant="outline" size="sm" onClick={() => setShowChecks(false)}>
                        Show less
                    </Button>
                </div>
            )}
        </AppLayout>
    );
}
