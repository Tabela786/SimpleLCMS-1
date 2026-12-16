import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell } from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { formatCurrency, formatDate } from '@/lib/utils';
import { ArrowLeft, Send } from 'lucide-react';

interface ChaserInvoice {
    id: string;
    invoice_number: string;
    due_date: string;
    total: number;
    amount_paid?: number;
    chasers_sent: number;
    matter?: { id: string; name: string; matter_number: string };
}

interface Props {
    invoices: ChaserInvoice[];
    canSend: boolean;
}

export default function Chasers({ invoices, canSend }: Props) {
    const send = (invoice: ChaserInvoice) => {
        const which = Number(invoice.chasers_sent) + 1;
        if (confirm(`Send chaser ${which} of 2 for ${invoice.invoice_number}? Nothing is emailed until you confirm.`)) {
            router.post(`/billing/${invoice.id}/chaser`);
        }
    };

    return (
        <AppLayout title="Chasers">
            <Head title="Chasers" />

            <div className="mb-6">
                <Button asChild variant="ghost" size="sm" className="text-muted-foreground hover:text-foreground -ml-2 mb-2">
                    <Link href="/billing"><ArrowLeft className="h-4 w-4 mr-1" /> Billing</Link>
                </Button>
                <h1 className="text-2xl font-extrabold tracking-tight">Chasers</h1>
                <p className="text-sm text-muted-foreground mt-1">
                    Unpaid invoices that are 7 days past their due date. Up to two chasers. Each one is sent only when someone clicks Send.
                </p>
            </div>

            <Card className="surface-card border border-border/60">
                <CardContent className="p-0">
                    {invoices.length === 0 ? (
                        <p className="p-8 text-sm text-muted-foreground">No invoices are ready for a chaser.</p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableHeaderRow>
                                    <TableHead>Invoice</TableHead>
                                    <TableHead>Matter</TableHead>
                                    <TableHead>Due</TableHead>
                                    <TableHead className="text-right">Outstanding</TableHead>
                                    <TableHead>Chaser</TableHead>
                                    <TableHead />
                                </TableHeaderRow>
                            </TableHeader>
                            <TableBody>
                                {invoices.map((invoice) => {
                                    const outstanding = Math.max(0, Number(invoice.total) - Number(invoice.amount_paid || 0));
                                    const which = Number(invoice.chasers_sent) + 1;
                                    return (
                                        <TableRow key={invoice.id}>
                                            <TableCell>
                                                <Link href={`/billing/${invoice.id}`} className="font-medium hover:underline">{invoice.invoice_number}</Link>
                                            </TableCell>
                                            <TableCell>
                                                <p>{invoice.matter?.name}</p>
                                                <p className="text-xs text-muted-foreground">{invoice.matter?.matter_number}</p>
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">{formatDate(invoice.due_date)}</TableCell>
                                            <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(outstanding)}</TableCell>
                                            <TableCell className="text-sm">{which} of 2</TableCell>
                                            <TableCell className="text-right">
                                                {canSend && (
                                                    <Button size="sm" variant="outline" className="gap-2" onClick={() => send(invoice)}>
                                                        <Send className="h-4 w-4" /> Send
                                                    </Button>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
