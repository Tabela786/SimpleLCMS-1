import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { allowNextNavigation, useUnsavedChanges } from '@/hooks/useUnsavedChanges';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import {
    ArrowLeft, Mail, CreditCard, CheckCircle, Printer, XCircle, Send, Download,
    Trash2, Copy, Ban, RefreshCw, AlertTriangle, History,
} from 'lucide-react';
import { cn, formatCurrency, formatDate, formatDateTime, isOverdueDate, hasPermission, shortName } from '@/lib/utils';
import { AccountBadge } from '@/components/AccountBadge';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import type { Invoice, InvoiceEmail, PageProps } from '@/types';

interface InvoiceContact {
    id: string;
    name: string;
    full_name?: string;
    email?: string | null;
    contact_person_email?: string | null;
    contact_person_name?: string | null;
    pivot?: { role: string };
}

type LineItemRow = { id: string; description: string; quantity: number; unit_rate: number; amount: number; vat_amount: number; type: string };
type PaymentRow  = { id: string; amount: number; method: string; paid_at: string; notes?: string };

interface InvoiceProps extends Omit<Invoice, 'matter' | 'lineItems' | 'payments' | 'emails'> {
    discount_reason?: string | null;
    matter: {
        id: string;
        name: string;
        matter_number: string;
        responsible_user?: { full_name: string };
        contacts?: InvoiceContact[];
    };
    lineItems?: LineItemRow[];
    line_items?: LineItemRow[];
    payments?: PaymentRow[];
    emails?: InvoiceEmail[];
}

interface PartyDetails {
    client_name: string;
    client_reference: string;
    client_address: string;
    client_email: string;
    client_phone: string;
    matter_name: string;
    matter_reference: string;
    practice_area: string;
    fee_earner_name: string;
    date: string;
}

interface Props {
    invoice: InvoiceProps;
    partyDetails?: PartyDetails | null;
    hasInvoiceTemplate?: boolean;
}

const statusVariant: Record<string, 'default' | 'success' | 'warning' | 'destructive' | 'secondary' | 'info'> = {
    draft: 'secondary',
    approved: 'info',
    sent: 'warning',
    partial: 'info',
    paid: 'success',
    cancelled: 'destructive',
    written_off: 'secondary',
    credited: 'secondary',
};

const statusLabel: Record<string, string> = {
    draft: 'Draft',
    approved: 'Approved',
    sent: 'Sent',
    partial: 'Part paid',
    paid: 'Paid',
    cancelled: 'Cancelled',
    written_off: 'Written off',
    credited: 'Credited',
};

const METHOD_LABELS: Record<string, string> = {
    cash: 'Cash',
    cheque: 'Cheque',
    bacs: 'BACS',
    faster_payments: 'Faster Payments',
    chaps: 'CHAPS',
    card: 'Card',
    bank_transfer: 'Bank Transfer',
    stripe_card: 'Card',
    stripe_sepa: 'Bank Debit (SEPA)',
};

const EMAIL_TYPE_LABELS: Record<string, string> = {
    invoice: 'Invoice',
    reminder_manual: 'Manual reminder',
    reminder_due_soon: 'Due soon reminder',
    reminder_due_today: 'Due today reminder',
    reminder_overdue_7: '7 days overdue',
    reminder_overdue_14: '14 days overdue',
    reminder_overdue_30: '30 days overdue',
    payment_receipt: 'Payment receipt',
    chaser_1: 'Chaser 1',
    chaser_2: 'Chaser 2',
};

const EMAIL_STATUS_VARIANT: Record<string, 'success' | 'warning' | 'destructive' | 'info' | 'secondary'> = {
    sent: 'success',
    queued: 'warning',
    failed: 'destructive',
    ready_to_send: 'info',
    not_sent: 'secondary',
};

const EMAIL_STATUS_LABELS: Record<string, string> = {
    sent: 'Sent',
    queued: 'Queued',
    failed: 'Failed',
    ready_to_send: 'Ready to send',
    not_sent: 'Not sent',
};

function contactEmail(contact: InvoiceContact): string | null {
    return contact.email || contact.contact_person_email || null;
}

function contactLabel(contact: InvoiceContact): string {
    return contact.contact_person_name || contact.full_name || contact.name;
}

export default function ShowInvoice({ invoice, partyDetails = null, hasInvoiceTemplate = false }: Props) {
    const { auth } = usePage<PageProps>().props;
    // Backend invoice endpoints mirror this (manage_finances plus matter
    // assignment and the closed-file freeze, checked server-side).
    const userRoles = auth.user?.roles ?? [];
    const canManageInvoice = userRoles.includes('firm_admin') || userRoles.includes('super_admin')
        || hasPermission(auth.user?.permissions, 'manage_finances');
    const canApproveInvoice = userRoles.includes('firm_admin') || userRoles.includes('super_admin')
        || hasPermission(auth.user?.permissions, 'approve_invoices');
    const canOpenFirmBilling = userRoles.includes('firm_admin') || userRoles.includes('super_admin')
        || hasPermission(auth.user?.permissions, 'view_finances');
    const [paymentOpen, setPaymentOpen] = useState(false);
    const [emailOpen, setEmailOpen] = useState(false);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [receiptToSend, setReceiptToSend] = useState<InvoiceEmail | null>(null);
    const { data, setData, post, processing, errors, reset } = useForm({
        amount:  String(invoice.amount_outstanding ?? invoice.total ?? 0),
        method:  'bacs',
        paid_at: new Date().toISOString().split('T')[0],
        notes:   '',
    });

    const contacts = invoice.matter?.contacts ?? [];

    // One entry per usable address, client-role contacts first, de-duplicated
    // case-insensitively so the backend allow-list and the UI agree.
    const emailOptions = (() => {
        const seen = new Set<string>();
        const ranked = [...contacts].sort((a, b) => {
            const aClient = ['client', 'claimant', 'applicant', 'petitioner'].includes(a.pivot?.role ?? '');
            const bClient = ['client', 'claimant', 'applicant', 'petitioner'].includes(b.pivot?.role ?? '');
            return Number(bClient) - Number(aClient);
        });

        return ranked.flatMap((contact) => {
            const email = contactEmail(contact);
            if (!email) return [];
            const key = email.trim().toLowerCase();
            if (seen.has(key)) return [];
            seen.add(key);
            return [{ email, name: contactLabel(contact), role: contact.pivot?.role ?? '' }];
        });
    })();

    const defaultRecipient = emailOptions[0] ?? null;

    const emailForm = useForm({
        recipient_email: defaultRecipient?.email ?? '',
        recipient_name: defaultRecipient?.name ?? '',
        message: '',
    });
    useUnsavedChanges(emailForm.data.message.trim() !== '');

    const receiptForm = useForm({
        recipient_email: '',
        recipient_name: '',
    });

    const handleSendEmail = (e: React.FormEvent) => {
        e.preventDefault();
        allowNextNavigation();
        emailForm.post(`/billing/${invoice.id}/send-email`, {
            onSuccess: () => { setEmailOpen(false); emailForm.reset('message'); },
        });
    };

    const handleRecipientChange = (email: string) => {
        const match = emailOptions.find((option) => option.email === email);
        emailForm.setData('recipient_email', email);
        emailForm.setData('recipient_name', match?.name ?? '');
    };

    const lineItems  = invoice.lineItems ?? invoice.line_items ?? [];
    const payments   = invoice.payments  ?? [];
    const emails     = invoice.emails    ?? [];

    const totalPaid     = payments.reduce((s, p) => s + Number(p.amount), 0);
    const outstanding   = Math.max(0, Number(invoice.total) - totalPaid);
    const isOverdue     = ['sent', 'partial'].includes(invoice.status) && isOverdueDate(invoice.due_date);
    const canPayment    = !['paid', 'cancelled', 'written_off'].includes(invoice.status) && outstanding > 0;
    const canRemind     = ['sent', 'partial'].includes(invoice.status) && outstanding > 0.01;
    const canWriteOff   = !['paid', 'cancelled', 'written_off'].includes(invoice.status) && outstanding > 0.01;
    const hasDiscount   = Number(invoice.discount_amount) > 0;
    const hasVat        = Number(invoice.vat_rate) > 0;

    const clientContacts  = contacts.filter(c => ['client','claimant','applicant','petitioner'].includes(c.pivot?.role ?? ''));
    const displayContacts = clientContacts.length ? clientContacts : contacts;
    const clientName      = displayContacts.map(c => c.full_name || c.name).join(', ') || null;

    const lastEmailed = emails.find((email) => email.status === 'sent');

    const handleRecordPayment = (e: React.FormEvent) => {
        e.preventDefault();
        post(`/billing/${invoice.id}/payments`, { onSuccess: () => { setPaymentOpen(false); reset(); } });
    };

    const handleStatusChange = (status: string) => {
        if (confirm(`Change invoice status to "${statusLabel[status]}"?`)) {
            router.post(`/billing/${invoice.id}`, { status });
        }
    };

    const handleApprove = () => {
        if (confirm('Approve this draft? It will be given the next invoice number and posted to the office ledger. It will not be emailed.')) {
            router.post(`/billing/${invoice.id}/approve`);
        }
    };

    const handleCreditNote = () => {
        if (confirm(`Issue a credit note for ${invoice.invoice_number || 'this invoice'}? The bill is reversed on the ledger. The invoice number is kept. The time and disbursements can be billed again.`)) {
            router.post(`/billing/${invoice.id}/credit-note`);
        }
    };

    const handleSendReminder = () => {
        if (confirm(`Send a payment reminder for ${invoice.invoice_number} to the client?`)) {
            router.post(`/billing/${invoice.id}/reminder`);
        }
    };

    const handleDuplicate = () => {
        if (confirm(`Create a new draft copying invoice ${invoice.invoice_number}? Linked time entries and expenses are not copied.`)) {
            router.post(`/billing/${invoice.id}/duplicate`);
        }
    };

    const handleWriteOff = () => {
        const amount = formatCurrency(outstanding);
        if (confirm(`Write off ${amount} outstanding on ${invoice.invoice_number}?\n\nThe invoice stays on record and payments already received are kept.`)) {
            router.post(`/billing/${invoice.id}/write-off`);
        }
    };

    const handleRetryEmail = (email: InvoiceEmail) => {
        router.post(`/billing/${invoice.id}/emails/${email.id}/retry`);
    };

    const openSendReceipt = (email: InvoiceEmail) => {
        const match = emailOptions.find((option) => option.email.toLowerCase() === email.recipient_email.toLowerCase());
        const fallback = emailOptions[0];
        receiptForm.setData({
            recipient_email: match?.email ?? fallback?.email ?? email.recipient_email,
            recipient_name: match?.name ?? fallback?.name ?? email.recipient_name ?? '',
        });
        receiptForm.clearErrors();
        setReceiptToSend(email);
    };

    const handleSendReceipt = (e: React.FormEvent) => {
        e.preventDefault();
        if (!receiptToSend) return;
        receiptForm.post(`/billing/${invoice.id}/emails/${receiptToSend.id}/send`, {
            onSuccess: () => setReceiptToSend(null),
        });
    };

    const handleDoNotSend = (email: InvoiceEmail) => {
        const who = email.recipient_name ? `${email.recipient_name} (${email.recipient_email})` : email.recipient_email;
        if (confirm(`Keep this receipt on record and do not email it to ${who}?`)) {
            router.post(`/billing/${invoice.id}/emails/${email.id}/do-not-send`);
        }
    };

    const readyReceipts = emails.filter((email) => email.type === 'payment_receipt' && email.status === 'ready_to_send');

    const canDelete = invoice.status === 'draft' && !invoice.invoice_number && payments.length === 0;
    const canCredit = canManageInvoice && ['approved', 'sent'].includes(invoice.status) && payments.length === 0;

    const handleDelete = () => {
        if (confirm(`Permanently delete invoice ${invoice.invoice_number}? Linked time entries and expenses will return to the unbilled pool.`)) {
            router.delete(`/billing/${invoice.id}`);
        }
    };

    return (
        <AppLayout title={`Invoice ${invoice.invoice_number || 'draft'}`}>
            <Head title={`Invoice ${invoice.invoice_number || 'draft'}`} />

            <div className="max-w-4xl mx-auto">
                {/* Topbar */}
                <div className="mb-6 flex flex-wrap items-center justify-between gap-2">
                    <Button asChild variant="ghost" size="sm" className="text-muted-foreground hover:text-foreground">
                        <Link href={canOpenFirmBilling ? '/billing' : `/matters/${invoice.matter_id ?? invoice.matter?.id ?? ''}`}>
                            <ArrowLeft className="h-4 w-4 mr-2" />
                            {canOpenFirmBilling ? 'Back to Billing' : 'Back to matter'}
                        </Link>
                    </Button>
                    <div className="flex items-center gap-2">
                        <Button variant="outline" size="sm" onClick={() => setHistoryOpen(true)} className="gap-2">
                            <History className="h-4 w-4" />
                            Payment History
                            {payments.length > 0 && (
                                <span className="rounded-full bg-primary/10 px-1.5 py-0.5 text-xs font-semibold text-primary">
                                    {payments.length}
                                </span>
                            )}
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => window.print()}>
                            <Printer className="h-4 w-4 mr-2" />
                            Print
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <a href={`/billing/${invoice.id}/pdf`} target="_blank">
                                <Download className="h-4 w-4 mr-2" />
                                Download PDF
                            </a>
                        </Button>
                        {hasInvoiceTemplate && (
                            <Button variant="outline" size="sm" asChild>
                                <a href={`/billing/${invoice.id}/docx`}>
                                    <Download className="h-4 w-4 mr-2" />
                                    Download Word (firm template)
                                </a>
                            </Button>
                        )}
                    </div>
                </div>

                {readyReceipts.map((email) => (
                    <div key={email.id} className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                        <p className="font-semibold">Receipt ready — check and send</p>
                        <p className="mt-1">
                            Payment receipt
                            {email.payment?.amount != null ? ` for ${formatCurrency(Number(email.payment.amount))}` : ''}
                            {' '}to {email.recipient_name ? `${email.recipient_name} (${email.recipient_email})` : email.recipient_email}.
                            {' '}Nothing has been sent to the client yet. Check the recipient and the invoice PDF, then send.
                        </p>
                        {canManageInvoice && (
                            <div className="mt-3 flex flex-wrap gap-2">
                                <Button variant="outline" size="sm" asChild>
                                    <a href={`/billing/${invoice.id}/emails/${email.id}/preview`} target="_blank" rel="noreferrer">
                                        Preview
                                    </a>
                                </Button>
                                <Button size="sm" className="gap-2" onClick={() => openSendReceipt(email)}>
                                    <Send className="h-3.5 w-3.5" />
                                    Send
                                </Button>
                                <Button variant="outline" size="sm" onClick={() => handleDoNotSend(email)}>
                                    Do not send
                                </Button>
                            </div>
                        )}
                    </div>
                ))}

                {/* Overdue warning */}
                {isOverdue && (
                    <div className="mb-4 flex items-center gap-2 p-3 rounded-lg bg-destructive/10 text-destructive text-sm border border-destructive/20">
                        <XCircle className="h-4 w-4 shrink-0" />
                        This invoice is overdue (due {formatDate(invoice.due_date)}).
                    </div>
                )}

                {/* Invoice Card */}
                <Card className="surface-card mb-6">
                    <CardHeader className="flex flex-row items-start justify-between pb-4">
                        <div>
                            <div className="mb-1 flex flex-wrap items-center gap-2">
                                <p className="text-xs text-muted-foreground uppercase tracking-wide">Invoice</p>
                                <AccountBadge account="office" />
                            </div>
                            <h1 className="text-2xl font-bold tracking-tight">{invoice.invoice_number || 'Draft'}</h1>
                            <p className="text-sm text-muted-foreground mt-1">
                                {invoice.invoice_number ? `Issued ${formatDate(invoice.created_at)}` : 'Number assigned when this draft is approved'}
                            </p>
                            {(invoice as any).approved_at && (
                                <p className="text-xs text-muted-foreground mt-1">
                                    Approved {formatDateTime((invoice as any).approved_at)}
                                    {(invoice as any).approver?.full_name ? ` by ${shortName((invoice as any).approver.full_name)}` : ''}
                                </p>
                            )}
                            {(invoice as any).credit_note_number && (
                                <p className="text-xs text-muted-foreground mt-1">
                                    Credit note {(invoice as any).credit_note_number}
                                    {(invoice as any).credited_at ? ` on ${formatDateTime((invoice as any).credited_at)}` : ''}
                                </p>
                            )}
                            {lastEmailed && (
                                <p className="text-xs text-muted-foreground mt-1 flex items-center gap-1.5">
                                    <Mail className="h-3.5 w-3.5" />
                                    Last emailed {formatDateTime(lastEmailed.sent_at)} to {lastEmailed.recipient_email}
                                </p>
                            )}
                        </div>
                        <Badge variant={statusVariant[invoice.status]} className="text-sm px-3 py-1 mt-1">
                            {statusLabel[invoice.status]}
                        </Badge>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        {/* Billed To */}
                        <div className="grid grid-cols-2 gap-6">
                            <div>
                                <p className="text-xs font-semibold text-muted-foreground uppercase tracking-wide mb-2">Billed To</p>
                                {clientName ? (
                                    <p className="font-semibold text-base">{clientName}</p>
                                ) : null}
                                <p className={cn('font-medium', !clientName && 'text-base')}>{invoice.matter?.name}</p>
                                <p className="text-sm text-muted-foreground">Matter {invoice.matter?.matter_number}</p>
                                {invoice.matter?.responsible_user && (
                                    <p className="text-xs text-muted-foreground mt-1">Handled by: {shortName(invoice.matter.responsible_user.full_name)}</p>
                                )}
                                {partyDetails && (
                                    <div className="mt-2 space-y-0.5 text-xs text-muted-foreground">
                                        {partyDetails.client_reference && <p>Client ref: {partyDetails.client_reference}</p>}
                                        {partyDetails.client_address && <p>{partyDetails.client_address}</p>}
                                        {partyDetails.client_email && <p>{partyDetails.client_email}</p>}
                                        {partyDetails.client_phone && <p>{partyDetails.client_phone}</p>}
                                        {partyDetails.practice_area && <p>Practice area: {partyDetails.practice_area}</p>}
                                        {partyDetails.fee_earner_name && <p>Fee earner: {partyDetails.fee_earner_name}</p>}
                                        {partyDetails.date && <p>Date: {partyDetails.date}</p>}
                                    </div>
                                )}
                                {!partyDetails?.client_email && (
                                    <p className="mt-2 text-xs text-amber-800">No email address is saved for this client. Add one before sending the invoice.</p>
                                )}
                            </div>
                            <div className="text-right">
                                <p className="text-xs font-semibold text-muted-foreground uppercase tracking-wide mb-2">Due Date</p>
                                <p className={cn('font-semibold text-base', isOverdue && 'text-destructive')}>
                                    {formatDate(invoice.due_date)}
                                </p>
                            </div>
                        </div>

                        <Separator />

                        {/* Line Items Table */}
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Description</TableHead>
                                        <TableHead className="text-right">Qty</TableHead>
                                        <TableHead className="text-right">Rate</TableHead>
                                        <TableHead className="text-right">Net</TableHead>
                                        {hasVat && <TableHead className="text-right">VAT</TableHead>}
                                        <TableHead className="text-right">Total</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {lineItems.map(item => (
                                        <TableRow key={item.id}>
                                            <TableCell>{item.description}</TableCell>
                                            <TableCell className="text-right text-muted-foreground tabular-nums">{Number(item.quantity).toFixed(2)}</TableCell>
                                            <TableCell className="text-right text-muted-foreground tabular-nums">{formatCurrency(item.unit_rate)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{formatCurrency(item.amount)}</TableCell>
                                            {hasVat && <TableCell className="text-right text-muted-foreground tabular-nums">{formatCurrency(item.vat_amount)}</TableCell>}
                                            <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(Number(item.amount) + Number(item.vat_amount))}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Totals */}
                        <div className="flex justify-end">
                            <div className="w-72 space-y-2">
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">Subtotal</span>
                                    <span className="tabular-nums">{formatCurrency(invoice.subtotal)}</span>
                                </div>
                                {hasVat && (
                                    <div className="flex justify-between text-sm">
                                        <span className="text-muted-foreground">VAT ({invoice.vat_rate}%)</span>
                                        <span className="tabular-nums">{formatCurrency(invoice.vat_amount)}</span>
                                    </div>
                                )}
                                {hasDiscount && (
                                    <div className="flex justify-between text-sm text-success">
                                        <span>Discount{invoice.discount_reason ? ` (${invoice.discount_reason})` : ''}</span>
                                        <span className="tabular-nums">-{formatCurrency(invoice.discount_amount ?? 0)}</span>
                                    </div>
                                )}
                                <Separator />
                                <div className="flex justify-between text-lg font-bold">
                                    <span>Total</span>
                                    <span className="text-primary tabular-nums">{formatCurrency(invoice.total)}</span>
                                </div>

                                {totalPaid > 0 && (
                                    <>
                                        <div className="flex justify-between text-sm text-success">
                                            <span>Total Paid</span>
                                            <span className="tabular-nums">-{formatCurrency(totalPaid)}</span>
                                        </div>
                                        <Separator />
                                        <div className="flex justify-between font-bold">
                                            <span>Outstanding</span>
                                            <span className={cn('tabular-nums', outstanding > 0 ? 'text-warning' : 'text-success')}>
                                                {formatCurrency(outstanding)}
                                            </span>
                                        </div>
                                    </>
                                )}
                            </div>
                        </div>

                        {/* Notes */}
                        {invoice.notes && (
                            <>
                                <Separator />
                                <div>
                                    <p className="text-xs text-muted-foreground uppercase tracking-wide mb-1">Notes</p>
                                    <p className="text-sm whitespace-pre-wrap">{invoice.notes}</p>
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>

                {/* Action buttons */}
                {(canManageInvoice || canApproveInvoice) && (
                <div className="flex flex-wrap gap-3 mb-6">
                    {invoice.status === 'draft' && canApproveInvoice && (
                        <Button onClick={handleApprove} className="gap-2 bg-gradient-to-r from-primary to-primary/90 text-primary-foreground shadow-md shadow-primary/20 rounded-lg font-semibold">
                            <CheckCircle className="h-4 w-4" />
                            Approve
                        </Button>
                    )}

                    {['approved', 'sent', 'partial', 'paid'].includes(invoice.status) && canManageInvoice && (
                    <Button onClick={() => setEmailOpen(true)} className="gap-2 bg-gradient-to-r from-primary to-primary/90 text-primary-foreground shadow-md shadow-primary/20 rounded-lg font-semibold">
                        <Send className="h-4 w-4" />
                        {invoice.status === 'approved' ? 'Send invoice' : 'Email again'}
                    </Button>
                    )}

                    {canRemind && canManageInvoice && (
                        <Button variant="outline" onClick={handleSendReminder} className="gap-2">
                            <History className="h-4 w-4" />
                            Send Reminder
                        </Button>
                    )}

                    {canCredit && (
                        <Button variant="outline" onClick={handleCreditNote} className="gap-2">
                            <Ban className="h-4 w-4" />
                            Credit note
                        </Button>
                    )}

                    {canPayment && canManageInvoice && (
                        <Button variant={paymentOpen ? 'secondary' : 'default'} onClick={() => setPaymentOpen(!paymentOpen)} className="gap-2">
                            <CreditCard className="h-4 w-4" />
                            {paymentOpen ? 'Cancel' : 'Record Payment'}
                        </Button>
                    )}

                    {canManageInvoice && (
                    <Button variant="outline" onClick={handleDuplicate} className="gap-2">
                        <Copy className="h-4 w-4" />
                        Duplicate
                    </Button>
                    )}

                    {canWriteOff && canManageInvoice && (
                        <Button variant="outline" onClick={handleWriteOff} className="gap-2 text-amber-700 hover:text-amber-800">
                            <Ban className="h-4 w-4" />
                            Write Off
                        </Button>
                    )}

                    {canManageInvoice && !['cancelled', 'paid', 'written_off', 'credited', 'approved'].includes(invoice.status) && (
                        <Button variant="outline" className="text-destructive hover:text-destructive gap-2" onClick={() => handleStatusChange('cancelled')}>
                            <XCircle className="h-4 w-4" />
                            Cancel Invoice
                        </Button>
                    )}

                    {canDelete && (
                        <Button variant="outline" className="gap-2 ml-auto" onClick={handleDelete}>
                            <Trash2 className="h-4 w-4" />
                            Delete
                        </Button>
                    )}
                </div>
                )}

                {/* Email delivery history */}
                {emails.length > 0 && (
                    <Card className="surface-card mb-6">
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base flex items-center gap-2">
                                <Mail className="h-4 w-4 text-muted-foreground" />
                                Email History
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="space-y-2">
                                {emails.map((email) => (
                                    <div key={email.id} className="flex flex-wrap items-start justify-between gap-3 rounded-md border p-3">
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant={EMAIL_STATUS_VARIANT[email.status] ?? 'secondary'} className="rounded">
                                                    {EMAIL_STATUS_LABELS[email.status] ?? email.status}
                                                </Badge>
                                                <span className="text-sm font-medium">{EMAIL_TYPE_LABELS[email.type] ?? email.type}</span>
                                                <span className="text-xs text-muted-foreground">
                                                    {email.status === 'sent' && email.sent_at
                                                        ? formatDateTime(email.sent_at)
                                                        : formatDateTime(email.created_at)}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-sm text-muted-foreground truncate">
                                                {email.recipient_name ? `${email.recipient_name} · ` : ''}{email.recipient_email}
                                                {email.payment?.amount != null ? ` · ${formatCurrency(Number(email.payment.amount))}` : ''}
                                            </p>
                                            {email.status === 'sent' && email.sent_by?.full_name && (
                                                <p className="mt-1 text-xs text-muted-foreground">Sent by {email.sent_by.full_name}</p>
                                            )}
                                            {email.status === 'not_sent' && (
                                                <p className="mt-1 text-xs text-muted-foreground">
                                                    Not emailed{email.declined_by?.full_name ? ` · chosen by ${email.declined_by.full_name}` : ''}
                                                </p>
                                            )}
                                            {email.last_error && email.status !== 'sent' && (
                                                <p className="mt-1 flex items-start gap-1.5 text-xs text-destructive">
                                                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                                    <span className="break-words">{email.last_error}</span>
                                                </p>
                                            )}
                                        </div>
                                        {canManageInvoice && email.status === 'ready_to_send' && (
                                            <div className="flex flex-wrap gap-2 shrink-0">
                                                <Button variant="outline" size="sm" asChild>
                                                    <a href={`/billing/${invoice.id}/emails/${email.id}/preview`} target="_blank" rel="noreferrer">
                                                        Preview
                                                    </a>
                                                </Button>
                                                <Button size="sm" className="gap-2" onClick={() => openSendReceipt(email)}>
                                                    <Send className="h-3.5 w-3.5" />
                                                    Send
                                                </Button>
                                                <Button variant="outline" size="sm" onClick={() => handleDoNotSend(email)}>
                                                    Do not send
                                                </Button>
                                            </div>
                                        )}
                                        {canManageInvoice && (email.status === 'queued' || email.status === 'failed') && (
                                            <Button variant="outline" size="sm" onClick={() => handleRetryEmail(email)} className="gap-2 shrink-0">
                                                <RefreshCw className="h-3.5 w-3.5" />
                                                Retry
                                            </Button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </CardContent>
                    </Card>
                )}

                {/* Email Invoice Modal */}
                <Dialog open={emailOpen} onOpenChange={setEmailOpen}>
                    <DialogContent className="max-w-md">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2 text-lg">
                                <div className="p-1.5 rounded-lg bg-primary/10">
                                    <Send className="h-4 w-4 text-primary" />
                                </div>
                                {invoice.status === 'approved' ? 'Send this invoice?' : 'Email invoice'}
                            </DialogTitle>
                            <DialogDescription>
                                {invoice.status === 'approved'
                                    ? `This emails ${invoice.invoice_number} to the client, with the PDF attached, and marks it as sent. Nothing is sent until you confirm.`
                                    : `Send ${invoice.invoice_number} to the client with the PDF attached and your firm bank details for payment.`}
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={handleSendEmail} className="space-y-4 pt-2">
                            <div className="space-y-2">
                                <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Recipient *</Label>
                                {emailOptions.length > 0 ? (
                                    <Select value={emailForm.data.recipient_email} onValueChange={handleRecipientChange}>
                                        <SelectTrigger className="h-10 rounded-lg">
                                            <SelectValue placeholder="Select a contact on this matter" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {emailOptions.map((option) => (
                                                <SelectItem key={option.email} value={option.email}>
                                                    {option.name} · {option.email}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                ) : (
                                    <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
                                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                                        <span>No contact on this matter has an email address. Add one on the matter first — invoices can only be emailed to a contact on the matter.</span>
                                    </div>
                                )}
                                {emailForm.errors.recipient_email && <p className="text-xs text-destructive">{emailForm.errors.recipient_email}</p>}
                                {defaultRecipient?.email && (
                                    <p className="text-xs text-muted-foreground">To: {emailForm.data.recipient_email || defaultRecipient.email}</p>
                                )}
                            </div>
                            {partyDetails && (
                                <div className="rounded-lg border border-border/60 bg-muted/20 px-3 py-2 text-xs text-muted-foreground space-y-0.5">
                                    <p>Client: {partyDetails.client_name || '—'}{partyDetails.client_reference ? ` · ${partyDetails.client_reference}` : ''}</p>
                                    <p>Address: {partyDetails.client_address || '—'}</p>
                                    <p>Phone: {partyDetails.client_phone || '—'}</p>
                                    <p>Matter: {partyDetails.matter_name || '—'} · {partyDetails.matter_reference || '—'}</p>
                                    <p>Practice area: {partyDetails.practice_area || '—'}</p>
                                    <p>Fee earner: {partyDetails.fee_earner_name || '—'}</p>
                                    <p>Date: {partyDetails.date || '—'}</p>
                                </div>
                            )}
                            <div className="space-y-2">
                                <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Recipient Name</Label>
                                <Input
                                    value={emailForm.data.recipient_name}
                                    onChange={(e) => emailForm.setData('recipient_name', e.target.value)}
                                    placeholder="Client name"
                                    className="h-10 rounded-lg"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Message (optional)</Label>
                                <Textarea
                                    value={emailForm.data.message}
                                    onChange={(e) => emailForm.setData('message', e.target.value)}
                                    placeholder="Add a short note for the client…"
                                    rows={3}
                                    className="rounded-lg"
                                />
                                {emailForm.errors.message && <p className="text-xs text-destructive">{emailForm.errors.message}</p>}
                            </div>

                            {/* Preview: what gets included */}
                            <div className="rounded-xl bg-muted/30 border border-border/40 p-4 space-y-2">
                                <p className="text-xs font-semibold text-foreground">Email will include:</p>
                                <ul className="text-xs text-muted-foreground space-y-1">
                                    <li>- Invoice PDF attached</li>
                                    <li>- Invoice summary and line items</li>
                                    <li>- Amount due: <span className="font-bold text-foreground">{formatCurrency(outstanding)}</span></li>
                                    <li>- Due date: <span className="font-semibold">{invoice.due_date ? formatDate(invoice.due_date) : 'N/A'}</span></li>
                                    <li>- Firm bank account details for manual transfer</li>
                                    <li>- Payment instructions</li>
                                </ul>
                            </div>

                            <DialogFooter className="gap-2 pt-2">
                                <Button type="button" variant="outline" className="rounded-lg" onClick={() => setEmailOpen(false)}>Cancel</Button>
                                <Button type="submit" disabled={emailForm.processing || emailOptions.length === 0} className="gap-2">
                                    <Send className="h-4 w-4" />
                                    {emailForm.processing ? 'Sending...' : 'Send Invoice'}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                <Dialog open={receiptToSend !== null} onOpenChange={(open) => { if (!open) setReceiptToSend(null); }}>
                    <DialogContent className="max-w-md">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2 text-lg">
                                <div className="p-1.5 rounded-lg bg-primary/10">
                                    <Send className="h-4 w-4 text-primary" />
                                </div>
                                Send payment receipt
                            </DialogTitle>
                            <DialogDescription>
                                Send this receipt to {receiptForm.data.recipient_email || 'the client'}? Nothing has been sent yet.
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={handleSendReceipt} className="space-y-4 pt-2">
                            <div className="space-y-2">
                                <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Recipient</Label>
                                {emailOptions.length > 0 ? (
                                    <Select
                                        value={receiptForm.data.recipient_email}
                                        onValueChange={(email) => {
                                            const match = emailOptions.find((option) => option.email === email);
                                            receiptForm.setData('recipient_email', email);
                                            receiptForm.setData('recipient_name', match?.name ?? '');
                                        }}
                                    >
                                        <SelectTrigger className="h-10 rounded-lg">
                                            <SelectValue placeholder="Select a contact on this matter" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {emailOptions.map((option) => (
                                                <SelectItem key={option.email} value={option.email}>
                                                    {option.name} · {option.email}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                ) : (
                                    <p className="text-sm">{receiptToSend?.recipient_email}</p>
                                )}
                                {receiptForm.errors.recipient_email && <p className="text-xs text-destructive">{receiptForm.errors.recipient_email}</p>}
                            </div>
                            <p className="text-sm text-muted-foreground">
                                The email wording stays as prepared. The invoice PDF already on this page is the attachment.
                            </p>
                            <DialogFooter className="gap-2 pt-2">
                                <Button type="button" variant="outline" className="rounded-lg" onClick={() => setReceiptToSend(null)}>Cancel</Button>
                                <Button type="submit" disabled={receiptForm.processing || !receiptForm.data.recipient_email} className="gap-2">
                                    <Send className="h-4 w-4" />
                                    {receiptForm.processing ? 'Sending...' : 'Send receipt'}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                {/* Payment History Modal (opened from the topbar button) */}
                <Dialog open={historyOpen} onOpenChange={setHistoryOpen}>
                    <DialogContent className="max-w-lg">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2 text-lg">
                                <History className="h-5 w-5 text-primary" />
                                Payment History
                            </DialogTitle>
                            <DialogDescription>
                                <span className="mr-2 inline-flex align-middle"><AccountBadge account="office" /></span>
                                Payments recorded against invoice {invoice.invoice_number}
                                {payments.length > 0 && (
                                    <> · Total paid {formatCurrency(totalPaid)} · Outstanding {formatCurrency(outstanding)}</>
                                )}
                            </DialogDescription>
                        </DialogHeader>

                        {payments.length > 0 ? (
                            <div className="max-h-[50vh] space-y-2 overflow-y-auto pr-1">
                                {[...payments]
                                    .sort((a, b) => +new Date(b.paid_at) - +new Date(a.paid_at))
                                    .map(payment => (
                                        <div key={payment.id} className="flex justify-between items-center p-3 bg-success/5 border border-success/20 rounded-md">
                                            <div>
                                                <p className="text-sm font-medium">{formatDate(payment.paid_at)} · {METHOD_LABELS[payment.method] ?? payment.method.replace(/_/g, ' ')}</p>
                                                {payment.notes && <p className="text-xs text-muted-foreground">{payment.notes}</p>}
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-bold text-success tabular-nums">{formatCurrency(Number(payment.amount))}</span>
                                                <CheckCircle className="h-4 w-4 text-success" />
                                            </div>
                                        </div>
                                    ))}
                            </div>
                        ) : (
                            <div className="py-8 text-center">
                                <CreditCard className="mx-auto h-8 w-8 text-muted-foreground" />
                                <p className="mt-3 text-sm font-medium">No payments recorded yet</p>
                                <p className="mt-1 text-xs text-muted-foreground">Payments you record against this invoice will appear here.</p>
                            </div>
                        )}

                        <DialogFooter className="gap-2 pt-2">
                            <Button type="button" variant="outline" className="rounded-lg" onClick={() => setHistoryOpen(false)}>Close</Button>
                            {canPayment && (
                                <Button
                                    type="button"
                                    className="gap-2"
                                    onClick={() => {
                                        setHistoryOpen(false);
                                        setPaymentOpen(true);
                                        setTimeout(() => document.getElementById('record-payment-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 100);
                                    }}
                                >
                                    <CreditCard className="h-4 w-4" />
                                    Record Payment
                                </Button>
                            )}
                        </DialogFooter>
                    </DialogContent>
                </Dialog>

                {/* Record Payment Form */}
                {paymentOpen && (
                    <Card id="record-payment-form" className="surface-card mb-6">
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">Record Payment</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={handleRecordPayment} className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label>Amount (£) *</Label>
                                    <Input
                                        type="number" step="0.01" min="0.01"
                                        value={data.amount}
                                        onChange={e => setData('amount', e.target.value)}
                                    />
                                    {errors.amount && <p className="text-xs text-destructive">{errors.amount}</p>}
                                    <p className="text-xs text-muted-foreground">Outstanding: {formatCurrency(outstanding)}</p>
                                </div>

                                <div className="space-y-2">
                                    <Label>Payment Method *</Label>
                                    <Select value={data.method} onValueChange={v => setData('method', v)}>
                                        <SelectTrigger><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="bacs">BACS</SelectItem>
                                            <SelectItem value="faster_payments">Faster Payments</SelectItem>
                                            <SelectItem value="chaps">CHAPS</SelectItem>
                                            <SelectItem value="card">Card</SelectItem>
                                            <SelectItem value="cheque">Cheque</SelectItem>
                                            <SelectItem value="cash">Cash</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-2">
                                    <Label>Date Received *</Label>
                                    <Input type="date" value={data.paid_at} onChange={e => setData('paid_at', e.target.value)} />
                                </div>

                                <div className="space-y-2">
                                    <Label>Reference / Notes</Label>
                                    <Input value={data.notes} onChange={e => setData('notes', e.target.value)} placeholder="Cheque no., transfer ref…" />
                                </div>

                                <div className="col-span-full flex gap-3 justify-end">
                                    <Button type="button" variant="outline" onClick={() => setPaymentOpen(false)}>Cancel</Button>
                                    <Button type="submit" disabled={processing} className="gap-2">
                                        <CheckCircle className="h-4 w-4" />
                                        {processing ? 'Saving…' : 'Record Payment'}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
