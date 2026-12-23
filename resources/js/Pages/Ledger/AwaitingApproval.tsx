import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { AccountBadge, AccountBadges, ApprovalTrail } from '@/components/AccountBadge';
import { Card, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { formatCurrency, formatUkDate } from '@/lib/utils';
import type { PageProps } from '@/types';

interface Person {
    id: string;
    full_name: string;
}

interface PaymentRow {
    id: string;
    label: string;
    transaction_type: string;
    accounts: Array<'client' | 'office'>;
    amount: string;
    narrative: string;
    reference: string | null;
    transaction_date: string;
    approval_status: 'awaiting_approval' | 'posted' | 'rejected';
    created_at: string | null;
    creator: Person | null;
    approved_at: string | null;
    approver: Person | null;
    rejected_at: string | null;
    rejector: Person | null;
    rejection_reason: string | null;
    self_approved: boolean;
    self_approval_reason: string | null;
    matter: { id: string; name: string; matter_number: string } | null;
    can_approve: boolean;
    needs_reason: boolean;
    can_reject: boolean;
    reject_label: string;
}

interface Props {
    awaiting: PaymentRow[];
    decided: PaymentRow[];
    selfApprovalEnabled: boolean;
    soleApprover: boolean;
}

function gbp(value: string | number): string {
    return formatCurrency(typeof value === 'string' ? parseFloat(value) : value);
}

export default function AwaitingApproval({ awaiting, decided, selfApprovalEnabled, soleApprover }: Props) {
    const { errors } = usePage<PageProps & { errors?: Record<string, string> }>().props;
    const [busy, setBusy] = useState(false);
    const [approveRow, setApproveRow] = useState<PaymentRow | null>(null);
    const [rejectRow, setRejectRow] = useState<PaymentRow | null>(null);
    const [reason, setReason] = useState('');

    function post(url: string, data: Record<string, string>, close: () => void) {
        setBusy(true);
        router.post(url, data, {
            preserveScroll: true,
            onSuccess: () => { close(); setReason(''); },
            onFinish: () => setBusy(false),
        });
    }

    function approve(row: PaymentRow) {
        if (row.needs_reason) {
            setReason('');
            setApproveRow(row);
            return;
        }
        post(`/ledger/awaiting-approval/${row.id}/approve`, {}, () => undefined);
    }

    return (
        <AppLayout title="Awaiting approval">
            <Head title="Awaiting approval" />

            <div className="mb-4">
                <div className="flex flex-wrap items-center gap-2">
                    <h1 className="text-2xl font-extrabold tracking-tight">Awaiting approval</h1>
                    <AccountBadge account="client" />
                </div>
                <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
                    Payments out of the client account stay here until a second authorised person approves them.
                    Nothing is taken from the client account, and no money moves at the bank, until then.
                </p>
                {soleApprover && !selfApprovalEnabled && (
                    <p className="mt-2 max-w-3xl text-sm text-muted-foreground">
                        You are the only person who can approve these. To approve your own payment, turn on
                        “Allow the only authorised person to approve their own payment” in Firm Setup.
                        That approval is flagged.
                    </p>
                )}
                {selfApprovalEnabled && soleApprover && (
                    <p className="mt-2 max-w-3xl text-sm text-muted-foreground">
                        Your firm allows its only authorised person to approve their own payment if they write a reason.
                        That approval is flagged on the payment and in the activity log.
                    </p>
                )}
                {(errors?.self_approval_reason || errors?.amount || errors?.rejection_reason) && (
                    <p className="mt-3 text-sm text-destructive">
                        {errors.self_approval_reason || errors.amount || errors.rejection_reason}
                    </p>
                )}
            </div>

            <Card className="mb-5 overflow-hidden rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="p-0">
                    {awaiting.length === 0 ? (
                        <div className="py-16 text-center">
                            <p className="mb-1 font-medium text-foreground">Nothing is waiting</p>
                            <p className="text-sm text-muted-foreground">Payments out of the client account will appear here until they are approved or rejected.</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table className="min-w-[860px]">
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Matter</TableHead>
                                        <TableHead>Payment</TableHead>
                                        <TableHead>Account</TableHead>
                                        <TableHead className="text-right">Amount</TableHead>
                                        <TableHead className="text-right"><span className="sr-only">Actions</span></TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {awaiting.map((row) => (
                                        <TableRow key={row.id}>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">{formatUkDate(row.transaction_date)}</TableCell>
                                            <TableCell>
                                                {row.matter ? (
                                                    <Link href={`/ledger/matters/${row.matter.id}`} className="block max-w-[220px] truncate text-sm font-medium text-foreground hover:text-primary">
                                                        {row.matter.name}
                                                    </Link>
                                                ) : '—'}
                                                {row.matter && <span className="block font-mono text-xs text-muted-foreground">{row.matter.matter_number}</span>}
                                            </TableCell>
                                            <TableCell className="max-w-[280px]">
                                                <p className="text-sm font-medium text-foreground">{row.label}</p>
                                                <p className="truncate text-sm text-muted-foreground" title={row.narrative}>{row.narrative}</p>
                                                {row.reference && <p className="text-xs text-muted-foreground">Ref {row.reference}</p>}
                                                <ApprovalTrail
                                                    creator={row.creator?.full_name}
                                                    createdAt={row.created_at}
                                                />
                                            </TableCell>
                                            <TableCell><AccountBadges accounts={row.accounts} /></TableCell>
                                            <TableCell className="text-right tabular-nums font-medium">{gbp(row.amount)}</TableCell>
                                            <TableCell className="text-right">
                                                <div className="flex justify-end gap-2">
                                                    {row.can_approve && (
                                                        <Button size="sm" disabled={busy} onClick={() => approve(row)}>Approve</Button>
                                                    )}
                                                    {row.can_reject && (
                                                        <Button size="sm" variant="outline" disabled={busy} onClick={() => { setReason(''); setRejectRow(row); }}>
                                                            {row.reject_label}
                                                        </Button>
                                                    )}
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </CardContent>
            </Card>

            {decided.length > 0 && (
                <>
                    <h2 className="mb-3 text-base font-semibold text-foreground">Recent decisions</h2>
                    <Card className="overflow-hidden rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="p-0">
                            <div className="overflow-x-auto">
                                <Table className="min-w-[860px]">
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Date</TableHead>
                                            <TableHead>Matter</TableHead>
                                            <TableHead>Payment</TableHead>
                                            <TableHead>Account</TableHead>
                                            <TableHead className="text-right">Amount</TableHead>
                                            <TableHead>Decision</TableHead>
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {decided.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell className="whitespace-nowrap text-muted-foreground">{formatUkDate(row.transaction_date)}</TableCell>
                                                <TableCell>
                                                    {row.matter ? (
                                                        <Link href={`/ledger/matters/${row.matter.id}`} className="block max-w-[200px] truncate text-sm font-medium hover:text-primary">
                                                            {row.matter.name}
                                                        </Link>
                                                    ) : '—'}
                                                </TableCell>
                                                <TableCell className="max-w-[260px]">
                                                    <p className="text-sm font-medium">{row.label}</p>
                                                    <p className="truncate text-sm text-muted-foreground">{row.narrative}</p>
                                                </TableCell>
                                                <TableCell><AccountBadges accounts={row.accounts} /></TableCell>
                                                <TableCell className="text-right tabular-nums">{gbp(row.amount)}</TableCell>
                                                <TableCell className="max-w-[280px]">
                                                    {row.self_approved && <Badge variant="warning" className="mb-1">Same person approved</Badge>}
                                                    {row.approval_status === 'posted' && !row.self_approved && <Badge variant="success" className="mb-1">Approved</Badge>}
                                                    {row.approval_status === 'rejected' && <Badge variant="secondary" className="mb-1">{row.creator?.id === row.rejector?.id ? 'Withdrawn' : 'Rejected'}</Badge>}
                                                    <ApprovalTrail
                                                        paymentDate={row.transaction_date}
                                                        creator={row.creator?.full_name}
                                                        createdAt={row.created_at}
                                                        approver={row.approver?.full_name}
                                                        approvedAt={row.approved_at}
                                                        rejector={row.rejector?.full_name}
                                                        rejectedAt={row.rejected_at}
                                                        rejectionReason={row.rejection_reason}
                                                        selfApproved={row.self_approved}
                                                        selfApprovalReason={row.self_approval_reason}
                                                        withdrawn={row.creator?.id === row.rejector?.id}
                                                    />
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        </CardContent>
                    </Card>
                </>
            )}

            <Dialog open={approveRow !== null} onOpenChange={(open) => { if (!open) setApproveRow(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Approve your own payment?</DialogTitle>
                        <DialogDescription>
                            You entered this payment and you are the only authorised person. Write why you are approving it.
                            The payment will be flagged on the ledger and in the activity log. No money moves at the bank.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5 py-2">
                        <Label htmlFor="self_approval_reason">Reason</Label>
                        <Textarea id="self_approval_reason" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
                        {errors?.self_approval_reason && <p className="text-xs text-destructive">{errors.self_approval_reason}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" disabled={busy} onClick={() => setApproveRow(null)}>Cancel</Button>
                        <Button disabled={busy || reason.trim().length < 10} onClick={() => approveRow && post(
                            `/ledger/awaiting-approval/${approveRow.id}/approve`,
                            { self_approval_reason: reason },
                            () => setApproveRow(null),
                        )}>
                            {busy ? 'Saving…' : 'Approve and flag'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={rejectRow !== null} onOpenChange={(open) => { if (!open) setRejectRow(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>{rejectRow?.reject_label === 'Withdraw' ? 'Withdraw this payment?' : 'Reject this payment?'}</DialogTitle>
                        <DialogDescription>
                            It will not be posted to the ledger. The reason is kept on the payment and in the activity log.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5 py-2">
                        <Label htmlFor="rejection_reason">Reason</Label>
                        <Textarea id="rejection_reason" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
                        {errors?.rejection_reason && <p className="text-xs text-destructive">{errors.rejection_reason}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" disabled={busy} onClick={() => setRejectRow(null)}>Cancel</Button>
                        <Button disabled={busy || reason.trim().length < 10} onClick={() => rejectRow && post(
                            `/ledger/awaiting-approval/${rejectRow.id}/reject`,
                            { rejection_reason: reason },
                            () => setRejectRow(null),
                        )}>
                            {busy ? 'Saving…' : (rejectRow?.reject_label ?? 'Reject')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
