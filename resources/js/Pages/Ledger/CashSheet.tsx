import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Combobox } from '@/components/ui/combobox';
import { cn, formatCurrency, formatDate, matterComboboxOptions } from '@/lib/utils';
import { ArrowLeft } from 'lucide-react';
import { AccountBadge, ApprovalTrail } from '@/components/AccountBadge';
import type { LedgerPosting, PaginatedData } from '@/types';

interface Props {
    postings: PaginatedData<LedgerPosting>;
    balance: string;
    matters: { id: string; name: string; matter_number: string }[];
    filters: { account?: string; date_from?: string; date_to?: string; matter_id?: string };
    canPost?: boolean;
}

function gbp(value: string | number): string {
    return formatCurrency(typeof value === 'string' ? parseFloat(value) : value);
}

export default function CashSheet({ postings, balance, matters, filters, canPost = false }: Props) {
    const [account, setAccount] = useState(filters.account ?? 'client');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [matterId, setMatterId] = useState(filters.matter_id ?? '_all');
    const [postMatter, setPostMatter] = useState(matters[0]?.id ?? '');
    const [postKind, setPostKind] = useState<'client_receipt' | 'client_payment'>('client_receipt');
    const [postAmount, setPostAmount] = useState('');
    const [postDate, setPostDate] = useState(() => new Date().toISOString().slice(0, 10));
    const [postNarrative, setPostNarrative] = useState('');
    const [postPayee, setPostPayee] = useState('client');
    const [posting, setPosting] = useState(false);

    function submitPost(e: React.FormEvent) {
        e.preventDefault();
        setPosting(true);
        router.post('/ledger/entries', {
            matter_id: postMatter,
            transaction_type: postKind,
            amount: postAmount,
            transaction_date: postDate,
            narrative: postNarrative,
            payee_kind: postKind === 'client_payment' ? postPayee : undefined,
        }, { preserveScroll: true, onFinish: () => setPosting(false) });
    }

    function apply() {
        router.get('/ledger/cash-sheet', {
            account,
            date_from: dateFrom || undefined,
            date_to: dateTo || undefined,
            matter_id: matterId === '_all' ? undefined : matterId,
        }, { preserveState: true, replace: true });
    }

    // Title and badge follow the account already loaded, not the dropdown,
    // until Apply is clicked. Otherwise the label would change while the
    // rows were still the other account.
    const isClient = (filters.account ?? 'client') !== 'business';

    return (
        <AppLayout title={isClient ? 'Client Cash Sheet' : 'Office Cash Sheet'}>
            <Head title={isClient ? 'Client Cash Sheet' : 'Office Cash Sheet'} />

            <div className="mb-6 flex flex-col gap-3">
                <div className="flex items-center justify-between">
                    <div className="flex items-center gap-3">
                        <Button asChild variant="ghost" size="sm" className="-ml-2 text-muted-foreground hover:text-foreground">
                            <Link href="/accounts" className="inline-flex items-center gap-1.5">
                                <ArrowLeft className="h-4 w-4" />
                                Accounts
                            </Link>
                        </Button>
                        <h1 className="text-2xl font-extrabold tracking-tight">
                            {isClient ? 'Client Cash Sheet' : 'Office Cash Sheet'}
                        </h1>
                        <AccountBadge account={isClient ? 'client' : 'office'} />
                    </div>
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-border bg-card px-3 py-1 text-xs font-semibold tabular-nums">
                        Balance {gbp(balance)}
                    </span>
                </div>
                {canPost && (
                    <form onSubmit={submitPost} className="grid grid-cols-1 gap-3 rounded-xl border border-border/60 bg-card p-4 sm:grid-cols-2 lg:grid-cols-6">
                        <div className="space-y-1.5 lg:col-span-2">
                            <Label>Matter</Label>
                            <Select value={postMatter} onValueChange={setPostMatter}>
                                <SelectTrigger className="h-9 text-sm"><SelectValue placeholder="Choose a matter" /></SelectTrigger>
                                <SelectContent>
                                    {matters.map((matter) => (
                                        <SelectItem key={matter.id} value={matter.id}>{matter.matter_number} — {matter.name}</SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1.5">
                            <Label>Type</Label>
                            <Select value={postKind} onValueChange={(value) => setPostKind(value as 'client_receipt' | 'client_payment')}>
                                <SelectTrigger className="h-9 text-sm"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="client_receipt">Client receipt</SelectItem>
                                    <SelectItem value="client_payment">Client payment</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1.5">
                            <Label>Amount</Label>
                            <Input className="h-9" type="number" min="0.01" step="0.01" value={postAmount} onChange={(e) => setPostAmount(e.target.value)} required />
                        </div>
                        <div className="space-y-1.5">
                            <Label>Date</Label>
                            <Input className="h-9" type="date" value={postDate} onChange={(e) => setPostDate(e.target.value)} required />
                        </div>
                        <div className="space-y-1.5 lg:col-span-2">
                            <Label>Narrative</Label>
                            <Input className="h-9" value={postNarrative} onChange={(e) => setPostNarrative(e.target.value)} required />
                        </div>
                        {postKind === 'client_payment' && (
                            <div className="space-y-1.5">
                                <Label>Payee</Label>
                                <Select value={postPayee} onValueChange={setPostPayee}>
                                    <SelectTrigger className="h-9 text-sm"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="client">Client</SelectItem>
                                        <SelectItem value="third_party">Third party</SelectItem>
                                        <SelectItem value="refund">Refund</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <div className="flex items-end">
                            <Button type="submit" size="sm" disabled={posting || !postMatter}>Post</Button>
                        </div>
                    </form>
                )}
                <div className="flex flex-wrap items-end gap-2">
                    <div className="space-y-1.5">
                        <Label>Account</Label>
                        <Select value={account} onValueChange={setAccount}>
                            <SelectTrigger className="h-9 w-44 text-sm"><SelectValue /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="client">Client account</SelectItem>
                                <SelectItem value="business">Office account</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1.5">
                        <Label>Matter</Label>
                        <Combobox
                            options={[{ value: '_all', label: 'All matters', description: 'Show all' }, ...matterComboboxOptions(matters)]}
                            value={matterId}
                            onChange={setMatterId}
                            placeholder="All matters"
                            searchPlaceholder="Type matter name or ref…"
                            emptyText="No matters found."
                            className="h-9 w-56"
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label>From</Label>
                        <Input type="date" className="h-9 text-sm" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
                    </div>
                    <div className="space-y-1.5">
                        <Label>To</Label>
                        <Input type="date" className="h-9 text-sm" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
                    </div>
                    <Button size="sm" className="h-9" onClick={apply}>Apply</Button>
                </div>
            </div>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                <CardContent className="p-0">
                    {postings.data.length === 0 ? (
                        <div className="py-16 text-center">
                            <p className="font-medium text-foreground mb-1">No entries in range</p>
                            <p className="text-sm text-muted-foreground">Adjust the filters or post the first entry from a matter ledger.</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <Table className="min-w-[860px]">
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Matter</TableHead>
                                        <TableHead className="min-w-[200px]">Narrative</TableHead>
                                        <TableHead>Ref</TableHead>
                                        <TableHead className="text-right">DR (In)</TableHead>
                                        <TableHead className="text-right">CR (Out)</TableHead>
                                        <TableHead className="text-right">Balance</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {postings.data.map((posting) => (
                                        <TableRow key={posting.id}>
                                            <TableCell className="whitespace-nowrap text-muted-foreground">{formatDate(posting.value_date)}</TableCell>
                                            <TableCell className="max-w-[220px]">
                                                {posting.matter ? (
                                                    <span className="block min-w-0">
                                                        <Link href={`/ledger/matters/${posting.matter.id}`} className="block truncate text-sm font-medium text-foreground hover:text-primary" title={posting.matter.name}>
                                                            {posting.matter.name}
                                                        </Link>
                                                        <span className="block truncate font-mono text-xs tabular-nums text-muted-foreground">{posting.matter.matter_number}</span>
                                                    </span>
                                                ) : (
                                                    <span className="text-sm text-muted-foreground">—</span>
                                                )}
                                            </TableCell>
                                            <TableCell className="max-w-[260px]">
                                                <p className="truncate text-sm text-foreground" title={posting.transaction?.narrative}>{posting.transaction?.narrative ?? '—'}</p>
                                                {posting.transaction?.approver && (
                                                    <ApprovalTrail
                                                        paymentDate={posting.transaction.transaction_date}
                                                        creator={posting.transaction.creator?.full_name}
                                                        createdAt={posting.transaction.created_at}
                                                        approver={posting.transaction.approver.full_name}
                                                        approvedAt={posting.transaction.approved_at}
                                                        selfApproved={posting.transaction.self_approved}
                                                        selfApprovalReason={posting.transaction.self_approval_reason}
                                                    />
                                                )}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap text-xs tabular-nums text-muted-foreground">{posting.transaction?.reference ?? '—'}</TableCell>
                                            <TableCell className={cn('text-right tabular-nums', posting.entry_type === 'debit' ? 'text-emerald-700 font-medium' : 'text-muted-foreground/40')}>
                                                {posting.entry_type === 'debit' ? gbp(posting.amount) : '—'}
                                            </TableCell>
                                            <TableCell className={cn('text-right tabular-nums', posting.entry_type === 'credit' ? 'text-foreground font-medium' : 'text-muted-foreground/40')}>
                                                {posting.entry_type === 'credit' ? gbp(posting.amount) : '—'}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums font-medium">
                                                {posting.balance_after !== null ? gbp(posting.balance_after) : '—'}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    {postings.last_page > 1 && (
                        <div className="flex items-center justify-between border-t px-4 py-3">
                            <p className="text-sm text-muted-foreground">Showing {postings.from}–{postings.to} of {postings.total}</p>
                            <div className="flex gap-1">
                                {postings.links.map((link, i) => (
                                    <Button key={i} variant={link.active ? 'default' : 'outline'} size="sm" disabled={!link.url} onClick={() => link.url && router.visit(link.url)}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
