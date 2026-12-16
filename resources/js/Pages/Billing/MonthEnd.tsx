import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell } from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { formatCurrency } from '@/lib/utils';
import { ArrowLeft } from 'lucide-react';

interface MatterRow {
    id: string;
    name: string;
    matter_number: string;
    unbilled_time: number;
    unbilled_disbursements: number;
    unbilled_time_count: number;
    unbilled_disbursement_count: number;
}

interface Props {
    matters: MatterRow[];
    canPrepare: boolean;
}

export default function MonthEnd({ matters, canPrepare }: Props) {
    const form = useForm({ matter_ids: matters.map((matter) => matter.id) });

    const toggle = (id: string) => {
        form.setData('matter_ids', form.data.matter_ids.includes(id)
            ? form.data.matter_ids.filter((value) => value !== id)
            : [...form.data.matter_ids, id]);
    };

    const allSelected = matters.length > 0 && form.data.matter_ids.length === matters.length;

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/billing/month-end');
    };

    return (
        <AppLayout title="Month-end drafts">
            <Head title="Month-end drafts" />

            <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
                <div>
                    <Button asChild variant="ghost" size="sm" className="text-muted-foreground hover:text-foreground -ml-2 mb-2">
                        <Link href="/billing"><ArrowLeft className="h-4 w-4 mr-1" /> Billing</Link>
                    </Button>
                    <h1 className="text-2xl font-extrabold tracking-tight">Month-end drafts</h1>
                    <p className="text-sm text-muted-foreground mt-1">
                        Matters with time or disbursements that have not yet been put on an invoice. Preparing drafts does not number them or email anyone.
                    </p>
                </div>
            </div>

            <Card className="surface-card border border-border/60">
                <CardContent className="p-0">
                    {matters.length === 0 ? (
                        <p className="p-8 text-sm text-muted-foreground">No matters have unbilled time or disbursements.</p>
                    ) : (
                        <form onSubmit={submit}>
                            <Table>
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead className="w-10">
                                            <input
                                                type="checkbox"
                                                className="h-4 w-4 rounded accent-primary"
                                                checked={allSelected}
                                                onChange={() => form.setData('matter_ids', allSelected ? [] : matters.map((matter) => matter.id))}
                                                aria-label="Select all matters"
                                            />
                                        </TableHead>
                                        <TableHead>Matter</TableHead>
                                        <TableHead className="text-right">Time</TableHead>
                                        <TableHead className="text-right">Disbursements</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {matters.map((matter) => (
                                        <TableRow key={matter.id}>
                                            <TableCell>
                                                <input
                                                    type="checkbox"
                                                    className="h-4 w-4 rounded accent-primary"
                                                    checked={form.data.matter_ids.includes(matter.id)}
                                                    onChange={() => toggle(matter.id)}
                                                    aria-label={`Include ${matter.name}`}
                                                />
                                            </TableCell>
                                            <TableCell>
                                                <p className="font-medium">{matter.name}</p>
                                                <p className="text-xs text-muted-foreground">{matter.matter_number}</p>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                <p>{formatCurrency(Number(matter.unbilled_time || 0))}</p>
                                                <p className="text-xs text-muted-foreground">{matter.unbilled_time_count} entries</p>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                <p>{formatCurrency(Number(matter.unbilled_disbursements || 0))}</p>
                                                <p className="text-xs text-muted-foreground">{matter.unbilled_disbursement_count} items</p>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                            {canPrepare && (
                                <div className="flex justify-end border-t p-4">
                                    <Button type="submit" disabled={form.processing || form.data.matter_ids.length === 0}>
                                        {form.processing ? 'Preparing…' : `Prepare ${form.data.matter_ids.length} draft${form.data.matter_ids.length === 1 ? '' : 's'}`}
                                    </Button>
                                </div>
                            )}
                        </form>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
