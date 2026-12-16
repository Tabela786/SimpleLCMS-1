import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';

interface Score {
    label: string;
    score: number;
    serious: number;
    attention: number;
    open: number;
    previous_score: number | null;
    direction: 'better' | 'worse' | 'unchanged' | 'first';
}

interface Fix {
    title: string;
    suggested_fix: string;
    area: string;
    matter_number: string | null;
    matter_name: string | null;
}

interface LiveReport {
    period_label: string;
    scores: Record<string, Score>;
    top_fixes: Fix[];
    open_count: number;
    serious_count: number;
}

interface SavedReport {
    id: string;
    period_label: string;
    generated_on: string | null;
    open_count: number;
    serious_count: number;
    scores: Record<string, Score>;
    top_fixes: Fix[];
}

interface Props {
    live: LiveReport;
    saved: SavedReport[];
}

const directionLabel: Record<Score['direction'], string> = {
    better: 'Better than last month',
    worse: 'Worse than last month',
    unchanged: 'No change from last month',
    first: 'First report',
};

export default function ComplianceReport({ live, saved }: Props) {
    const scores = Object.values(live.scores);

    return (
        <AppLayout title="Monthly report">
            <Head title="Monthly compliance report" />

            <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Monthly report</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        For partners and the COFA. {live.period_label}. This is also emailed on the 1st of each month, with a PDF.
                    </p>
                </div>
                <Button asChild size="sm">
                    <a href="/compliance/report/pdf">Download PDF</a>
                </Button>
            </div>

            <div className="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {scores.map((score) => (
                    <Card key={score.label} className="rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="p-5">
                            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{score.label}</p>
                            <p className="mt-1 text-xl font-bold text-foreground">{score.score}<span className="text-sm font-medium text-muted-foreground"> / 100</span></p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                {score.open} open{score.serious > 0 ? `, ${score.serious} serious` : ''}
                            </p>
                            <p className="mt-1 text-sm text-foreground">{directionLabel[score.direction]}</p>
                        </CardContent>
                    </Card>
                ))}
            </div>

            <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-3 p-6">
                    <p className="text-base font-semibold text-foreground">Top things to put right</p>
                    {live.top_fixes.length === 0 ? (
                        <p className="text-sm text-muted-foreground">Nothing needs attention.</p>
                    ) : (
                        live.top_fixes.map((fix, index) => (
                            <div key={`${fix.title}-${index}`}>
                                <p className="text-sm font-semibold text-foreground">
                                    {index + 1}. {fix.title}
                                    {fix.matter_number ? ` — ${fix.matter_number}` : ''}
                                </p>
                                <p className="text-sm text-muted-foreground">{fix.suggested_fix}</p>
                            </div>
                        ))
                    )}
                    <p className="text-sm text-muted-foreground">
                        {live.open_count} open {live.open_count === 1 ? 'item' : 'items'}, {live.serious_count} serious.
                        {' '}
                        <Link href="/compliance?period=month" className="text-primary hover:underline">Open the health check</Link>
                    </p>
                </CardContent>
            </Card>

            {saved.length > 0 && (
                <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-3 p-6">
                        <p className="text-base font-semibold text-foreground">Reports already sent</p>
                        {saved.map((report) => (
                            <div key={report.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-border/60 pt-3">
                                <div>
                                    <p className="text-sm font-medium text-foreground">{report.period_label}</p>
                                    <p className="text-xs text-muted-foreground">
                                        Prepared {report.generated_on} · {report.open_count} open, {report.serious_count} serious
                                    </p>
                                </div>
                                <Button asChild variant="outline" size="sm">
                                    <a href={`/compliance/report/${report.id}/pdf`}>PDF</a>
                                </Button>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            )}
        </AppLayout>
    );
}
