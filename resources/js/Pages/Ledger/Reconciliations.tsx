import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell, SortableTh,
} from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn, formatCurrency, formatDate, hasPermission, shortName } from '@/lib/utils';
import { ArrowLeft, TriangleAlert, CircleCheck } from 'lucide-react';
import { AccountBadge } from '@/components/AccountBadge';
import type { BankReconciliation, PaginatedData, PageProps } from '@/types';

interface Props {
    reconciliations: PaginatedData<BankReconciliation>;
    filters?: { sort_by?: string | null; sort_dir?: 'asc' | 'desc' | null };
    attention?: string | null;
    openDraft?: { id: string; as_at_display: string } | null;
}

function gbp(value: string | number): string {
    return formatCurrency(typeof value === 'string' ? parseFloat(value) : value);
}

export default function Reconciliations({ reconciliations, filters, attention, openDraft }: Props) {
    // Server-side column sort, mirrored in the URL (none -> asc -> desc).
    const [sortBy, setSortBy] = useState<string | null>(filters?.sort_by ?? null);
    const [sortDir, setSortDir] = useState<'asc' | 'desc'>(filters?.sort_dir === 'desc' ? 'desc' : 'asc');
    const cycleSort = (key: string) => {
        const nextBy = sortBy !== key ? key : sortDir === 'asc' ? key : null;
        const nextDir = sortBy !== key || sortDir === 'asc' ? 'asc' : 'desc';
        setSortBy(nextBy);
        setSortDir(nextDir as 'asc' | 'desc');
        router.get('/ledger/reconciliations', { sort_by: nextBy || undefined, sort_dir: nextBy ? nextDir : undefined }, { preserveState: true, replace: true });
    };
    const { auth } = usePage<PageProps>().props;
    // Backend reconcile-run mirrors this (manage_finances).
    const userRoles = auth.user?.roles ?? [];
    const canRunReconciliation = userRoles.includes('firm_admin') || userRoles.includes('super_admin')
        || hasPermission(auth.user?.permissions, 'manage_finances');
    const [open, setOpen] = useState(false);
    const [prepareOpen, setPrepareOpen] = useState(false);
    const [form, setForm] = useState({ as_at_date: new Date().toISOString().slice(0, 10), paper_statement_balance: '', notes: '' });
    const [prepareForm, setPrepareForm] = useState({ as_at_date: new Date().toISOString().slice(0, 10), paper_statement_balance: '', notes: '' });
    const [formErrors, setFormErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    function submit() {
        setSaving(true);
        router.post('/ledger/reconciliations', {
            as_at_date: form.as_at_date,
            paper_statement_balance: form.paper_statement_balance,
            notes: form.notes || undefined,
        }, {
            preserveScroll: true,
            onSuccess: () => { setOpen(false); setForm((p) => ({ ...p, paper_statement_balance: '', notes: '' })); },
            onError: (errors) => setFormErrors(errors as Record<string, string>),
            onFinish: () => setSaving(false),
        });
    }

    function prepare() {
        setSaving(true);
        router.post('/ledger/reconciliations/prepare', {
            as_at_date: prepareForm.as_at_date,
            paper_statement_balance: prepareForm.paper_statement_balance,
            notes: prepareForm.notes || undefined,
        }, {
            preserveScroll: true,
            onError: (errors) => setFormErrors(errors as Record<string, string>),
            onFinish: () => setSaving(false),
        });
    }

    return (
        <AppLayout title="SRA Reconciliation">
            <Head title="SRA Reconciliation" />

            <div className="mb-4 flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2 text-muted-foreground hover:text-foreground">
                        <Link href="/ledger/cash-sheet" className="inline-flex items-center gap-1.5">
                            <ArrowLeft className="h-4 w-4" />
                            Cash Sheet
                        </Link>
                    </Button>
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-extrabold tracking-tight">5-Week Reconciliation</h1>
                            <AccountBadge account="client" />
                        </div>
                        <p className="mt-0.5 text-sm text-muted-foreground">Bank statement = cash sheet = aggregate client ledgers (SRA Rule 8.5)</p>
                        <p className="mt-0.5 text-sm text-muted-foreground">Open a row to tick off the cash book, explain any difference and sign off.</p>
                    </div>
                </div>
                {canRunReconciliation && (
                <div className="flex flex-wrap items-center gap-2">
                    {openDraft ? (
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/ledger/reconciliations/${openDraft.id}`}>Continue reconciliation</Link>
                        </Button>
                    ) : (
                        <Button size="sm" variant="outline" onClick={() => { setFormErrors({}); setPrepareOpen(true); }}>
                            Prepare reconciliation
                        </Button>
                    )}
                    <Button size="sm" className="gap-2" onClick={() => { setFormErrors({}); setOpen(true); }}>
                        Run Reconciliation
                    </Button>
                </div>
                )}
            </div>

            {attention && (
                <p className="mb-4 text-sm text-amber-800">{attention}</p>
            )}

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                <CardContent className="p-0">
                    {reconciliations.data.length === 0 ? (
                        <div className="py-16 text-center">
                            <p className="font-medium text-foreground mb-1">No reconciliations yet</p>
                            <p className="text-sm text-muted-foreground">Run the first reconciliation against the paper bank statement.</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table className="min-w-[920px]">
                                <TableHeader>
                                    <TableHeaderRow>
                                        <SortableTh label="As At" sortKey="as_at" activeKey={sortBy} dir={sortDir} onSort={cycleSort} />
                                        <SortableTh label="Run On" sortKey="run_on" activeKey={sortBy} dir={sortDir} onSort={cycleSort} />
                                        <SortableTh label="By" sortKey="by" activeKey={sortBy} dir={sortDir} onSort={cycleSort} />
                                        <SortableTh label="Paper Statement" sortKey="paper" activeKey={sortBy} dir={sortDir} onSort={cycleSort} className="text-right" />
                                        <SortableTh label="Cash Sheet" sortKey="cash_sheet" activeKey={sortBy} dir={sortDir} onSort={cycleSort} className="text-right" />
                                        <SortableTh label="Client Ledgers" sortKey="ledgers" activeKey={sortBy} dir={sortDir} onSort={cycleSort} className="text-right" />
                                        <SortableTh label="Discrepancy" sortKey="discrepancy" activeKey={sortBy} dir={sortDir} onSort={cycleSort} className="text-right" />
                                        <SortableTh label="Status" sortKey="status" activeKey={sortBy} dir={sortDir} onSort={cycleSort} />
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {reconciliations.data.map((rec) => (
                                        <TableRow key={rec.id} className={cn((!rec.workflow_status || rec.workflow_status === 'snapshot') && rec.status === 'discrepancy_found' && 'bg-red-50/40')}>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">
                                                <Link href={`/ledger/reconciliations/${rec.id}`} className="text-foreground hover:underline">{formatDate(rec.as_at_date)}</Link>
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">{formatDate(rec.reconciliation_date)}</TableCell>
                                            <TableCell className="whitespace-nowrap text-sm">{rec.performer?.full_name ? shortName(rec.performer.full_name) : '—'}</TableCell>
                                            <TableCell className="text-right tabular-nums">{gbp(rec.paper_statement_balance)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{gbp(rec.system_cash_sheet_balance)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{gbp(rec.aggregate_client_ledger_balance)}</TableCell>
                                            <TableCell className={cn('text-right tabular-nums font-semibold', rec.status === 'discrepancy_found' ? 'text-red-700' : 'text-muted-foreground')}>
                                                {gbp(rec.discrepancy)}
                                            </TableCell>
                                            <TableCell>
                                                {rec.workflow_status === 'draft' ? (
                                                    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">
                                                        In progress
                                                    </span>
                                                ) : rec.workflow_status === 'signed_off' ? (
                                                    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-medium text-slate-700">
                                                        Signed off
                                                    </span>
                                                ) : rec.status === 'balanced' ? (
                                                    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">
                                                        <CircleCheck className="h-3 w-3" />Balanced
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-medium text-red-700">
                                                        <TriangleAlert className="h-3 w-3" />Breach
                                                    </span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    {reconciliations.last_page > 1 && (
                        <div className="flex items-center justify-between border-t px-4 py-3">
                            <p className="text-sm text-muted-foreground">Showing {reconciliations.from}–{reconciliations.to} of {reconciliations.total}</p>
                            <div className="flex gap-1">
                                {reconciliations.links.map((link, i) => (
                                    <Button key={i} variant={link.active ? 'default' : 'outline'} size="sm" disabled={!link.url} onClick={() => link.url && router.visit(link.url)}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Run Reconciliation</DialogTitle>
                        <DialogDescription>
                            Enter the paper bank statement balance. The system computes both internal figures and stores any discrepancy.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="rec_as_at">Statement as at</Label>
                                <Input id="rec_as_at" type="date" max={new Date().toISOString().slice(0, 10)} value={form.as_at_date} onChange={(e) => setForm((p) => ({ ...p, as_at_date: e.target.value }))} />
                                {formErrors.as_at_date && <p className="text-xs text-destructive">{formErrors.as_at_date}</p>}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rec_paper">Paper balance (£)</Label>
                                <Input id="rec_paper" inputMode="decimal" placeholder="0.00" value={form.paper_statement_balance} onChange={(e) => setForm((p) => ({ ...p, paper_statement_balance: e.target.value }))} />
                                {formErrors.paper_statement_balance && <p className="text-xs text-destructive">{formErrors.paper_statement_balance}</p>}
                            </div>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="rec_notes">Notes (optional)</Label>
                            <Textarea id="rec_notes" rows={2} value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} />
                        </div>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setOpen(false)} disabled={saving}>Cancel</Button>
                        <Button onClick={submit} disabled={saving || !form.paper_statement_balance}>
                            {saving ? 'Running…' : 'Run & Store'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={prepareOpen} onOpenChange={setPrepareOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Prepare reconciliation</DialogTitle>
                        <DialogDescription>
                            Type the closing balance from the client account bank statement. You can then tick off the cash book. A CSV file is optional.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="prep_as_at">Statement date</Label>
                                <Input id="prep_as_at" type="date" max={new Date().toISOString().slice(0, 10)} value={prepareForm.as_at_date} onChange={(e) => setPrepareForm((p) => ({ ...p, as_at_date: e.target.value }))} />
                                {formErrors.as_at_date && <p className="text-xs text-destructive">{formErrors.as_at_date}</p>}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="prep_paper">Statement balance (£)</Label>
                                <Input id="prep_paper" inputMode="decimal" placeholder="0.00" value={prepareForm.paper_statement_balance} onChange={(e) => setPrepareForm((p) => ({ ...p, paper_statement_balance: e.target.value }))} />
                                {formErrors.paper_statement_balance && <p className="text-xs text-destructive">{formErrors.paper_statement_balance}</p>}
                            </div>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="prep_notes">Notes (optional)</Label>
                            <Textarea id="prep_notes" rows={2} value={prepareForm.notes} onChange={(e) => setPrepareForm((p) => ({ ...p, notes: e.target.value }))} />
                        </div>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setPrepareOpen(false)} disabled={saving}>Cancel</Button>
                        <Button onClick={prepare} disabled={saving || prepareForm.paper_statement_balance === ''}>
                            {saving ? 'Starting…' : 'Start'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
