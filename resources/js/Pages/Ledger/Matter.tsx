import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn, clientMoneyLabel, formatCurrency, formatDate, hasPermission, hasAnyPermission } from '@/lib/utils';
import { ArrowLeft, Plus, Minus, ArrowRightLeft, Undo2 } from 'lucide-react';
import { AccountBadges, ApprovalTrail } from '@/components/AccountBadge';
import type { LedgerPosting, PageProps } from '@/types';

interface AwaitingRow {
    id: string;
    label: string;
    amount: string;
    narrative: string;
    transaction_date: string;
    creator: string | null;
    created_at: string | null;
}

interface Props {
    matter: { id: string; name: string; matter_number: string; status: string };
    postings: LedgerPosting[];
    balances: { client: string; office: string };
    awaiting?: AwaitingRow[];
}

type EntryKind = 'client_receipt' | 'client_payment' | 'client_to_office_transfer';

const KIND_META: Record<EntryKind, { title: string; submit: string; needsReference: boolean; waits: boolean }> = {
    client_receipt: { title: 'Record Client Receipt', submit: 'Post Receipt', needsReference: false, waits: false },
    client_payment: { title: 'Record Client Payment', submit: 'Submit for approval', needsReference: false, waits: true },
    client_to_office_transfer: { title: 'Transfer to Office', submit: 'Submit for approval', needsReference: true, waits: true },
};

function gbp(value: string | number): string {
    return formatCurrency(typeof value === 'string' ? parseFloat(value) : value);
}

export default function MatterLedger({ matter, postings, balances, awaiting = [] }: Props) {
    const { auth } = usePage<PageProps>().props;
    // Page access already enforces assignment/admin, so every viewer may post
    // receipts and payments. Transfers and reversals move/lock firm money and
    // stay behind the manage flag (firm admins always pass).
    const userRoles = auth.user?.roles ?? [];
    const isFirmAdmin = userRoles.includes('firm_admin') || userRoles.includes('super_admin');
    // Backend LedgerController mirrors these exactly: receipts/payments need
    // post_ledger, transfers need transfer_client_funds plus the manage flag.
    const can = (perms: string[]) => hasAnyPermission(auth.user?.permissions, perms);
    const canPost = isFirmAdmin || can(['post_ledger']);
    const canTransfer = isFirmAdmin || (can(['transfer_client_funds']) && hasPermission(auth.user?.permissions, 'manage_finances'));
    const canReverse = isFirmAdmin || hasPermission(auth.user?.permissions, 'manage_finances');
    // Closed matters are a frozen archive for lawyers; firm admins keep control.
    const ledgerLocked = (matter.status === 'closed' || matter.status === 'archived') && !isFirmAdmin;

    const [entryKind, setEntryKind] = useState<EntryKind | null>(null);
    const [form, setForm] = useState({ amount: '', transaction_date: new Date().toISOString().slice(0, 10), narrative: '', reference: '', payee_kind: 'client' });
    const [formErrors, setFormErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [reversingId, setReversingId] = useState<string | null>(null);
    const [reverseNarrative, setReverseNarrative] = useState('');

    const clientBalance = parseFloat(balances.client);
    const officeBalance = parseFloat(balances.office);

    function openEntry(kind: EntryKind) {
        setForm({ amount: '', transaction_date: new Date().toISOString().slice(0, 10), narrative: '', reference: '', payee_kind: 'client' });
        setFormErrors({});
        setEntryKind(kind);
    }

    function submitEntry() {
        if (!entryKind) return;
        setSaving(true);
        router.post('/ledger/entries', {
            matter_id: matter.id,
            transaction_type: entryKind,
            amount: form.amount,
            transaction_date: form.transaction_date,
            narrative: form.narrative,
            reference: form.reference || undefined,
            payee_kind: entryKind === 'client_payment' ? form.payee_kind : undefined,
        }, {
            preserveScroll: true,
            onSuccess: () => setEntryKind(null),
            onError: (errors) => setFormErrors(errors as Record<string, string>),
            onFinish: () => setSaving(false),
        });
    }

    function submitReversal() {
        if (!reversingId || ledgerLocked) return;
        setSaving(true);
        router.post(`/ledger/reversals/${reversingId}`, { narrative: reverseNarrative }, {
            preserveScroll: true,
            onSuccess: () => { setReversingId(null); setReverseNarrative(''); },
            onError: (errors) => setFormErrors(errors as Record<string, string>),
            onFinish: () => setSaving(false),
        });
    }

    const seenTxn = new Set<string>();

    return (
        <AppLayout title={`Ledger — ${matter.name}`}>
            <Head title={`Ledger — ${matter.name}`} />

            <div className="mb-6 flex min-w-0 max-w-full flex-col gap-3">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 flex-wrap items-center gap-3">
                        <Button asChild variant="ghost" size="sm" className="-ml-2 text-muted-foreground hover:text-foreground">
                            <Link href={`/matters/${matter.id}`} className="inline-flex items-center gap-1.5">
                                <ArrowLeft className="h-4 w-4" />
                                {matter.matter_number}
                            </Link>
                        </Button>
                        <h1 className="text-2xl font-extrabold tracking-tight">Matter Ledger</h1>
                        <AccountBadges accounts={['client', 'office']} />
                    </div>
                    <div className="flex items-center gap-2">
                        {canPost && !ledgerLocked && (
                            <>
                                <Button size="sm" variant="outline" className="gap-1.5" onClick={() => openEntry('client_receipt')}>
                                    <Plus className="h-4 w-4" />Receipt
                                </Button>
                                <Button size="sm" variant="outline" className="gap-1.5" onClick={() => openEntry('client_payment')}>
                                    <Minus className="h-4 w-4" />Payment
                                </Button>
                            </>
                        )}
                        {canTransfer && !ledgerLocked && (
                            <Button size="sm" className="gap-1.5" onClick={() => openEntry('client_to_office_transfer')}>
                                <ArrowRightLeft className="h-4 w-4" />Transfer to Office
                            </Button>
                        )}
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <span className={cn(
                        'inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold',
                        clientBalance < 0 ? 'border-red-200 bg-red-50 text-red-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700',
                    )}>
                        Client {gbp(balances.client)} {clientBalance < 0 ? 'DR' : 'CR'}
                    </span>
                    <span className={cn(
                        'inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold',
                        officeBalance < 0
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                            : 'border-amber-200 bg-amber-50 text-amber-800',
                    )}>
                        Office {gbp(Math.abs(officeBalance))} {officeBalance < 0 ? 'CR' : 'DR'}
                    </span>
                </div>
            </div>

            {awaiting.length > 0 && (
                <div className="mb-4 rounded-xl border border-border/60 bg-card px-4 py-3">
                    <p className="text-sm font-medium text-foreground">Not on the ledger yet</p>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        These payments are waiting for a second person. They have not left the client account.
                    </p>
                    <ul className="mt-2 space-y-1">
                        {awaiting.map((row) => (
                            <li key={row.id} className="text-sm text-foreground">
                                <Link href="/ledger/awaiting-approval" className="font-medium text-primary hover:underline">{row.label}</Link>
                                <span className="text-muted-foreground"> · {gbp(row.amount)} · {row.narrative}</span>
                                {row.creator && <span className="text-muted-foreground"> · entered by {row.creator}</span>}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <Card className="min-w-0 max-w-full overflow-hidden rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="min-w-0 p-0">
                    {postings.length === 0 ? (
                        <div className="py-16 text-center">
                            <p className="font-medium text-foreground mb-1">No ledger entries yet</p>
                            <p className="text-sm text-muted-foreground">Record the first receipt to open this matter&apos;s ledger.</p>
                        </div>
                    ) : (
                        <div className="w-full min-w-0 max-w-full overflow-x-auto">
                            <Table className="w-full table-fixed">
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead className="w-[11%] whitespace-normal px-2">Date</TableHead>
                                        <TableHead className="whitespace-normal px-2">Details</TableHead>
                                        <TableHead className="w-[8%] whitespace-normal px-2">Ref</TableHead>
                                        <TableHead className="w-[12%] whitespace-normal px-2">Type</TableHead>
                                        <TableHead className="w-[8%] whitespace-normal px-2 text-right">Client DR</TableHead>
                                        <TableHead className="w-[8%] whitespace-normal px-2 text-right">Client CR</TableHead>
                                        <TableHead className="w-[9%] whitespace-normal px-2 text-right">Client Bal</TableHead>
                                        <TableHead className="w-[8%] whitespace-normal px-2 text-right">Office DR</TableHead>
                                        <TableHead className="w-[8%] whitespace-normal px-2 text-right">Office CR</TableHead>
                                        <TableHead className="w-[9%] whitespace-normal px-2 text-right">Office Bal</TableHead>
                                        {canReverse && !ledgerLocked && <TableHead className="w-[8%] whitespace-normal px-2 text-right"><span className="sr-only">Actions</span></TableHead>}
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {postings.map((posting) => {
                                        const txn = posting.transaction;
                                        const firstOfTxn = txn ? !seenTxn.has(txn.id) : true;
                                        if (txn) seenTxn.add(txn.id);
                                        const isClient = posting.account_type === 'matter_client';
                                        return (
                                            <TableRow key={posting.id} className={cn(txn?.transaction_type === 'reversal' && 'bg-muted/30')}>
                                                <TableCell className="whitespace-nowrap px-2 text-muted-foreground">{formatDate(posting.value_date)}</TableCell>
                                                <TableCell className="px-2">
                                                    <p className="truncate text-sm text-foreground" title={txn?.narrative}>{txn?.narrative ?? '—'}</p>
                                                    {txn?.approver && (
                                                        <ApprovalTrail
                                                            paymentDate={txn.transaction_date}
                                                            creator={txn.creator?.full_name}
                                                            createdAt={txn.created_at}
                                                            approver={txn.approver.full_name}
                                                            approvedAt={txn.approved_at}
                                                            selfApproved={txn.self_approved}
                                                            selfApprovalReason={txn.self_approval_reason}
                                                        />
                                                    )}
                                                </TableCell>
                                                <TableCell className="truncate px-2 text-xs tabular-nums text-muted-foreground" title={txn?.reference ?? undefined}>{txn?.reference ?? '—'}</TableCell>
                                                <TableCell className="px-2">
                                                    <span className={cn(
                                                        'inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium',
                                                        txn?.transaction_type === 'reversal'
                                                            ? 'border-zinc-300 bg-zinc-100 text-zinc-600'
                                                            : 'border-border bg-muted/40 text-muted-foreground',
                                                    )}>
                                                        {clientMoneyLabel(txn?.transaction_type, txn?.payee_kind)}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="px-2 text-right text-xs tabular-nums">{isClient && posting.entry_type === 'debit' ? gbp(posting.amount) : '—'}</TableCell>
                                                <TableCell className="px-2 text-right text-xs tabular-nums">{isClient && posting.entry_type === 'credit' ? gbp(posting.amount) : '—'}</TableCell>
                                                <TableCell className="px-2 text-right text-xs font-medium tabular-nums">
                                                    {isClient && posting.balance_after !== null ? (
                                                        <>{gbp(posting.balance_after)} <span className="text-muted-foreground">{parseFloat(posting.balance_after) < 0 ? 'DR' : 'CR'}</span></>
                                                    ) : '—'}
                                                </TableCell>
                                                <TableCell className="px-2 text-right text-xs tabular-nums">{!isClient && posting.entry_type === 'debit' ? gbp(posting.amount) : '—'}</TableCell>
                                                <TableCell className="px-2 text-right text-xs tabular-nums">{!isClient && posting.entry_type === 'credit' ? gbp(posting.amount) : '—'}</TableCell>
                                                <TableCell className="px-2 text-right text-xs font-medium tabular-nums">
                                                    {!isClient && posting.balance_after !== null ? (
                                                        <>{gbp(Math.abs(parseFloat(posting.balance_after)))} <span className="text-muted-foreground">{parseFloat(posting.balance_after) < 0 ? 'CR' : 'DR'}</span></>
                                                    ) : '—'}
                                                </TableCell>
                                                {canReverse && !ledgerLocked && (
                                                    <TableCell className="text-right">
                                                        {firstOfTxn && txn && (
                                                            <button
                                                                type="button"
                                                                title="Post reversing entry"
                                                                onClick={() => { setReversingId(txn.id); setReverseNarrative(''); setFormErrors({}); }}
                                                                className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                            >
                                                                <Undo2 className="h-3.5 w-3.5" />
                                                                Reverse
                                                            </button>
                                                        )}
                                                    </TableCell>
                                                )}
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Entry dialog */}
            <Dialog open={entryKind !== null} onOpenChange={(open) => { if (!open) setEntryKind(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>{entryKind ? KIND_META[entryKind].title : ''}</DialogTitle>
                        <DialogDescription>{matter.name} · {matter.matter_number}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="ledger_amount">Amount (£)</Label>
                                <Input id="ledger_amount" inputMode="decimal" placeholder="0.00" value={form.amount} onChange={(e) => setForm((p) => ({ ...p, amount: e.target.value }))} />
                                {formErrors.amount && <p className="text-xs text-destructive">{formErrors.amount}</p>}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="ledger_date">Date</Label>
                                <Input id="ledger_date" type="date" max={new Date().toISOString().slice(0, 10)} value={form.transaction_date} onChange={(e) => setForm((p) => ({ ...p, transaction_date: e.target.value }))} />
                                {formErrors.transaction_date && <p className="text-xs text-destructive">{formErrors.transaction_date}</p>}
                            </div>
                        </div>
                        {entryKind === 'client_payment' && (
                            <div className="space-y-1.5">
                                <Label htmlFor="payee_kind">What is this?</Label>
                                <select
                                    id="payee_kind"
                                    className="flex h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={form.payee_kind}
                                    onChange={(e) => setForm((p) => ({ ...p, payee_kind: e.target.value }))}
                                >
                                    <option value="client">Payment to the client</option>
                                    <option value="third_party">Payment to a third party</option>
                                    <option value="refund">Refund</option>
                                </select>
                            </div>
                        )}
                        {entryKind && KIND_META[entryKind].waits && (
                            <p className="text-xs text-muted-foreground">
                                This is saved as awaiting approval. It is not taken from the client account until a second authorised person approves it. No money moves at the bank.
                            </p>
                        )}
                        <div className="space-y-1.5">
                            <Label htmlFor="ledger_narrative">Narrative</Label>
                            <Textarea id="ledger_narrative" rows={2} placeholder="e.g. Funds received from PRs" value={form.narrative} onChange={(e) => setForm((p) => ({ ...p, narrative: e.target.value }))} />
                            {formErrors.narrative && <p className="text-xs text-destructive">{formErrors.narrative}</p>}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="ledger_reference">
                                Reference {entryKind && KIND_META[entryKind].needsReference ? '(bill / invoice number — required)' : '(optional)'}
                            </Label>
                            <Input id="ledger_reference" placeholder="e.g. CHQ-501, BACS-99, INV-1024" value={form.reference} onChange={(e) => setForm((p) => ({ ...p, reference: e.target.value }))} />
                            {formErrors.reference && <p className="text-xs text-destructive">{formErrors.reference}</p>}
                        </div>
                        {formErrors.matter_id && <p className="text-xs text-destructive">{formErrors.matter_id}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setEntryKind(null)} disabled={saving}>Cancel</Button>
                        <Button onClick={submitEntry} disabled={saving || !form.amount || !form.narrative}>
                            {saving ? 'Saving…' : (entryKind ? KIND_META[entryKind].submit : 'Post')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Reversal dialog */}
            <Dialog open={reversingId !== null} onOpenChange={(open) => { if (!open) setReversingId(null); }}>
                <DialogContent className="max-w-sm">
                    <DialogHeader>
                        <DialogTitle>Post reversing entry?</DialogTitle>
                        <DialogDescription>
                            A mirror entry is posted and linked. The original stays untouched for the audit trail.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5 py-2">
                        <Label htmlFor="reverse_narrative">Reason</Label>
                        <Textarea id="reverse_narrative" rows={2} placeholder="e.g. Entered against the wrong matter" value={reverseNarrative} onChange={(e) => setReverseNarrative(e.target.value)} />
                        {formErrors.amount && <p className="text-xs text-destructive">{formErrors.amount}</p>}
                        {formErrors.narrative && <p className="text-xs text-destructive">{formErrors.narrative}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setReversingId(null)} disabled={saving}>Cancel</Button>
                        <Button onClick={submitReversal} disabled={saving || !reverseNarrative}>
                            {saving ? 'Posting…' : 'Post Reversal'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
