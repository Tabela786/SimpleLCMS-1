import { useEffect, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { formatCurrency } from '@/lib/utils';
import { ArrowLeft } from 'lucide-react';
import type { PageProps } from '@/types';

interface CashItem {
    id: string;
    matter_number: string | null;
    matter_name: string | null;
    value_date_display: string;
    narrative: string;
    reference: string | null;
    entry_type: 'debit' | 'credit';
    amount: string;
    remaining: string;
    cleared: boolean;
    explanation: string | null;
}

interface StatementMatch {
    id: string;
    cash_item_id: string;
    amount: string;
    source: string;
}

interface StatementLine {
    id: string;
    line_date_display: string;
    description: string;
    money_in: string;
    money_out: string;
    balance: string | null;
    reference: string | null;
    explanation: string | null;
    side: 'debit' | 'credit' | null;
    remaining: string;
    fully_matched: boolean;
    suggested: { id: string; label: string } | null;
    matches: StatementMatch[];
}

interface LedgerLine {
    matter_number: string;
    matter_name: string;
    balance: string;
}

interface Overdrawn {
    id: string;
    matter_number: string | null;
    matter_name: string | null;
    balance: string;
    explanation: string | null;
}

interface ReconciliationView {
    id: string;
    workflow_status: 'snapshot' | 'draft' | 'signed_off';
    as_at_date: string;
    as_at_display: string;
    reconciliation_date_display: string;
    paper_statement_balance: string;
    adjusted_bank_balance: string | null;
    system_cash_sheet_balance: string;
    aggregate_client_ledger_balance: string;
    bank_cash_difference: string;
    cash_ledger_difference: string;
    bank_difference_explanation: string | null;
    ledger_difference_explanation: string | null;
    notes: string | null;
    performer_name: string | null;
    sign_off_name: string | null;
    sign_off_comment: string | null;
    signed_off_display: string | null;
    has_statement: boolean;
    statement_name: string | null;
    needs_mapping: boolean;
    csv_headers: string[];
    warnings: string[];
    csv_closing_balance: string | null;
    cash_items: CashItem[];
    statement_lines: StatementLine[];
    ledger_lines: LedgerLine[];
    overdrawn: Overdrawn[];
    sign_off_blockers: string[];
    locked: boolean;
}

interface Props {
    reconciliation: ReconciliationView;
    canPrepare: boolean;
    canSignOff: boolean;
    maskedAccount: string | null;
    bankAccountName: string | null;
    savedMapping: Record<string, string> | null;
}

function gbp(value: string | number | null): string {
    if (value === null || value === '') return '—';
    return formatCurrency(typeof value === 'string' ? parseFloat(value) : value);
}

function ReasonField({ initial, disabled, onSave, label }: { initial: string; disabled: boolean; onSave: (value: string) => void; label: string }) {
    const [value, setValue] = useState(initial);
    useEffect(() => setValue(initial), [initial]);
    return (
        <Input
            aria-label={label}
            value={value}
            disabled={disabled}
            placeholder="Reason"
            onChange={(e) => setValue(e.target.value)}
            onBlur={() => { if (value.trim() !== initial.trim()) onSave(value.trim()); }}
        />
    );
}

function MatchControl({ line, cashItems, reconciliationId, disabled }: { line: StatementLine; cashItems: CashItem[]; reconciliationId: string; disabled: boolean }) {
    const options = cashItems.filter((item) => item.entry_type === line.side && parseFloat(item.remaining) > 0);
    const [itemId, setItemId] = useState(options[0]?.id ?? '');
    const chosen = options.find((item) => item.id === itemId);
    const suggestedAmount = chosen
        ? Math.min(parseFloat(line.remaining), parseFloat(chosen.remaining)).toFixed(2)
        : '';
    const [amount, setAmount] = useState(suggestedAmount);
    useEffect(() => setAmount(suggestedAmount), [suggestedAmount]);

    if (disabled || line.fully_matched || !line.side) return null;
    if (options.length === 0) {
        return <p className="text-xs text-muted-foreground">No matching cash book item left on this side.</p>;
    }

    return (
        <div className="mt-2 flex flex-wrap items-end gap-2">
            <select
                aria-label={`Match ${line.description}`}
                className="h-10 max-w-xs rounded-xl border border-input bg-card px-3 text-sm"
                value={itemId}
                onChange={(e) => setItemId(e.target.value)}
            >
                {options.map((item) => (
                    <option key={item.id} value={item.id}>
                        {item.value_date_display} {item.narrative} ({gbp(item.remaining)} left)
                    </option>
                ))}
            </select>
            <Input className="w-28" inputMode="decimal" aria-label="Amount to match" value={amount} onChange={(e) => setAmount(e.target.value)} />
            <Button
                size="sm"
                variant="outline"
                type="button"
                onClick={() => router.post(`/ledger/reconciliations/${reconciliationId}/matches`, {
                    statement_line_id: line.id,
                    cash_item_id: itemId,
                    amount,
                }, { preserveScroll: true })}
            >
                Match
            </Button>
        </div>
    );
}

export default function ReconciliationShow({ reconciliation, canPrepare, canSignOff, maskedAccount, bankAccountName, savedMapping }: Props) {
    const { auth, errors } = usePage<PageProps & { errors?: Record<string, string> }>().props;
    const locked = reconciliation.locked || !canPrepare;
    const id = reconciliation.id;
    const [statement, setStatement] = useState({
        as_at_date: reconciliation.as_at_date,
        paper_statement_balance: reconciliation.paper_statement_balance,
        notes: reconciliation.notes ?? '',
    });
    const [bankReason, setBankReason] = useState(reconciliation.bank_difference_explanation ?? '');
    const [ledgerReason, setLedgerReason] = useState(reconciliation.ledger_difference_explanation ?? '');
    const [signName, setSignName] = useState(auth.user?.full_name ?? '');
    const [signComment, setSignComment] = useState('');
    const [remember, setRemember] = useState(true);
    const [mapping, setMapping] = useState({
        date: savedMapping?.date ?? '',
        description: savedMapping?.description ?? '',
        money_in: savedMapping?.money_in ?? '',
        money_out: savedMapping?.money_out ?? '',
        balance: savedMapping?.balance ?? '',
        reference: savedMapping?.reference ?? '',
    });

    useEffect(() => {
        setStatement({
            as_at_date: reconciliation.as_at_date,
            paper_statement_balance: reconciliation.paper_statement_balance,
            notes: reconciliation.notes ?? '',
        });
        setBankReason(reconciliation.bank_difference_explanation ?? '');
        setLedgerReason(reconciliation.ledger_difference_explanation ?? '');
    }, [reconciliation]);

    const post = (url: string, data: Record<string, string | number | boolean> = {}) => {
        router.post(url, data, { preserveScroll: true });
    };

    const figure = (label: string, value: string, note?: string) => (
        <div className="rounded-2xl border border-border/60 bg-card p-4 shadow-sm">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums">{gbp(value)}</p>
            {note && <p className="mt-1 text-sm text-muted-foreground">{note}</p>}
        </div>
    );

    return (
        <AppLayout title="Client account reconciliation">
            <Head title={`Reconciliation ${reconciliation.as_at_display}`} />

            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div className="flex items-center gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2 text-muted-foreground hover:text-foreground">
                        <Link href="/ledger/reconciliations" className="inline-flex items-center gap-1.5">
                            <ArrowLeft className="h-4 w-4" />
                            Reconciliation
                        </Link>
                    </Button>
                    <div>
                        <h1 className="text-2xl font-extrabold tracking-tight">Client account reconciliation</h1>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Statement date {reconciliation.as_at_display}
                            {bankAccountName ? ` · ${bankAccountName}` : ''}
                            {maskedAccount ? ` ${maskedAccount}` : ''}
                        </p>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button asChild size="sm" variant="outline">
                        <a href={`/ledger/reconciliations/${id}/pdf`}>Download PDF</a>
                    </Button>
                    {canPrepare && !reconciliation.locked && (
                        <Button size="sm" variant="outline" type="button" onClick={() => post(`/ledger/reconciliations/${id}/refresh`)}>
                            Refresh cash book
                        </Button>
                    )}
                </div>
            </div>

            {errors?.reconciliation && <p className="mb-4 text-sm text-destructive">{errors.reconciliation}</p>}
            {errors?.sign_off && <p className="mb-4 text-sm text-destructive">{errors.sign_off}</p>}
            {errors?.statement && <p className="mb-4 text-sm text-destructive">{errors.statement}</p>}
            {errors?.mapping && <p className="mb-4 text-sm text-destructive">{errors.mapping}</p>}

            {reconciliation.workflow_status === 'signed_off' && (
                <p className="mb-4 text-sm text-foreground">
                    Signed off by {reconciliation.sign_off_name} on {reconciliation.signed_off_display}. This record is locked. To correct it, start a new reconciliation.
                    {reconciliation.sign_off_comment ? ` Comment: ${reconciliation.sign_off_comment}` : ''}
                </p>
            )}
            {reconciliation.workflow_status === 'snapshot' && (
                <p className="mb-4 text-sm text-muted-foreground">
                    This is a quick balance check from Run Reconciliation. It is not a signed client-account reconciliation.
                    {reconciliation.performer_name ? ` Run by ${reconciliation.performer_name} on ${reconciliation.reconciliation_date_display}.` : ''}
                </p>
            )}

            <div className="mb-6 grid gap-3 md:grid-cols-3">
                {figure(
                    'Bank statement',
                    reconciliation.paper_statement_balance,
                    reconciliation.adjusted_bank_balance !== null ? `Adjusted for uncleared items ${gbp(reconciliation.adjusted_bank_balance)}` : undefined,
                )}
                {figure(
                    'Client cash book',
                    reconciliation.system_cash_sheet_balance,
                    `Difference ${gbp(reconciliation.bank_cash_difference)}`,
                )}
                {figure(
                    'Client ledgers',
                    reconciliation.aggregate_client_ledger_balance,
                    `Difference ${gbp(reconciliation.cash_ledger_difference)}`,
                )}
            </div>

            {reconciliation.workflow_status === 'snapshot' && reconciliation.notes && (
                <p className="mb-6 text-sm text-muted-foreground">Notes: {reconciliation.notes}</p>
            )}

            {reconciliation.workflow_status !== 'snapshot' && (
                <>
                    <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="space-y-4 p-4">
                            <h2 className="text-base font-semibold">Statement balance</h2>
                            <p className="text-sm text-muted-foreground">Type the closing balance from the paper statement. You do not need a file.</p>
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="as_at">Statement date</Label>
                                    <Input id="as_at" type="date" max={new Date().toISOString().slice(0, 10)} disabled={locked} value={statement.as_at_date} onChange={(e) => setStatement((p) => ({ ...p, as_at_date: e.target.value }))} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="paper">Closing balance (£)</Label>
                                    <Input id="paper" inputMode="decimal" disabled={locked} value={statement.paper_statement_balance} onChange={(e) => setStatement((p) => ({ ...p, paper_statement_balance: e.target.value }))} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="notes">Notes</Label>
                                    <Input id="notes" disabled={locked} value={statement.notes} onChange={(e) => setStatement((p) => ({ ...p, notes: e.target.value }))} />
                                </div>
                            </div>
                            {canPrepare && !reconciliation.locked && (
                                <Button size="sm" type="button" onClick={() => router.put(`/ledger/reconciliations/${id}`, statement, { preserveScroll: true })}>
                                    Save statement balance
                                </Button>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="space-y-3 p-4">
                            <h2 className="text-base font-semibold">Differences</h2>
                            <p className="text-sm">
                                Adjusted bank and cash book: {gbp(reconciliation.bank_cash_difference)}.
                                {reconciliation.bank_cash_difference === '0.00' ? ' No difference.' : ' This needs a written explanation.'}
                            </p>
                            {reconciliation.bank_cash_difference !== '0.00' && (
                                <Textarea aria-label="Bank difference explanation" disabled={locked} rows={2} value={bankReason} onChange={(e) => setBankReason(e.target.value)} />
                            )}
                            <p className="text-sm">
                                Cash book and client ledgers: {gbp(reconciliation.cash_ledger_difference)}.
                                {reconciliation.cash_ledger_difference === '0.00' ? ' No difference.' : ' This needs a written explanation.'}
                            </p>
                            {reconciliation.cash_ledger_difference !== '0.00' && (
                                <Textarea aria-label="Ledger difference explanation" disabled={locked} rows={2} value={ledgerReason} onChange={(e) => setLedgerReason(e.target.value)} />
                            )}
                            {canPrepare && !reconciliation.locked && (reconciliation.bank_cash_difference !== '0.00' || reconciliation.cash_ledger_difference !== '0.00') && (
                                <Button size="sm" variant="outline" type="button" onClick={() => router.put(`/ledger/reconciliations/${id}/differences`, {
                                    bank_difference_explanation: bankReason,
                                    ledger_difference_explanation: ledgerReason,
                                }, { preserveScroll: true })}>
                                    Save explanations
                                </Button>
                            )}
                        </CardContent>
                    </Card>

                    <Card className={`mb-6 rounded-2xl border bg-card shadow-sm ${reconciliation.overdrawn.length ? 'border-red-300' : 'border-border/60'}`}>
                        <CardContent className="space-y-3 p-4">
                            <h2 className="text-base font-semibold">Client ledgers</h2>
                            {reconciliation.overdrawn.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No client ledger is overdrawn.</p>
                            ) : (
                                <>
                                    <p className="text-sm text-red-700">An overdrawn client ledger is a serious breach. Each one needs a written explanation before sign-off.</p>
                                    {reconciliation.overdrawn.map((row) => (
                                        <div key={row.id} className="grid gap-2 sm:grid-cols-[1fr_140px_1fr] sm:items-center">
                                            <p className="text-sm">{row.matter_number} {row.matter_name}</p>
                                            <p className="text-sm font-semibold tabular-nums text-red-700">{gbp(row.balance)}</p>
                                            <ReasonField
                                                label={`Explanation for ${row.matter_name}`}
                                                initial={row.explanation ?? ''}
                                                disabled={locked}
                                                onSave={(explanation) => router.put(`/ledger/reconciliations/${id}/ledgers/${row.id}/explanation`, { explanation }, { preserveScroll: true })}
                                            />
                                        </div>
                                    ))}
                                </>
                            )}
                            {reconciliation.ledger_lines.length > 0 && (
                                <div className="overflow-x-auto">
                                    <Table>
                                        <TableHeader>
                                            <TableHeaderRow>
                                                <TableHead>Matter</TableHead>
                                                <TableHead>Name</TableHead>
                                                <TableHead className="text-right">Balance</TableHead>
                                            </TableHeaderRow>
                                        </TableHeader>
                                        <TableBody>
                                            {reconciliation.ledger_lines.map((line) => (
                                                <TableRow key={`${line.matter_number}-${line.matter_name}`}>
                                                    <TableCell>{line.matter_number}</TableCell>
                                                    <TableCell>{line.matter_name}</TableCell>
                                                    <TableCell className={`text-right tabular-nums ${line.balance.startsWith('-') ? 'font-semibold text-red-700' : ''}`}>{gbp(line.balance)}</TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="space-y-3 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-base font-semibold">Cash book</h2>
                                {canPrepare && !reconciliation.locked && reconciliation.cash_items.length > 0 && (
                                    <div className="flex gap-2">
                                        <Button size="sm" variant="outline" type="button" onClick={() => post(`/ledger/reconciliations/${id}/tick-all`, { cleared: true })}>Tick all</Button>
                                        <Button size="sm" variant="outline" type="button" onClick={() => post(`/ledger/reconciliations/${id}/tick-all`, { cleared: false })}>Clear ticks</Button>
                                    </div>
                                )}
                            </div>
                            <p className="text-sm text-muted-foreground">Tick each item that appears on the bank statement. Anything left unticked needs a short reason, for example a cheque not yet cleared.</p>
                            {reconciliation.cash_items.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No cash book items were outstanding at this date.</p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table className="min-w-[860px]">
                                        <TableHeader>
                                            <TableHeaderRow>
                                                <TableHead>Date</TableHead>
                                                <TableHead>Matter</TableHead>
                                                <TableHead>Description</TableHead>
                                                <TableHead className="text-right">In</TableHead>
                                                <TableHead className="text-right">Out</TableHead>
                                                <TableHead>On statement</TableHead>
                                                <TableHead>Reason if not ticked</TableHead>
                                            </TableHeaderRow>
                                        </TableHeader>
                                        <TableBody>
                                            {reconciliation.cash_items.map((item) => (
                                                <TableRow key={item.id}>
                                                    <TableCell className="whitespace-nowrap">{item.value_date_display}</TableCell>
                                                    <TableCell>{item.matter_number} {item.matter_name}</TableCell>
                                                    <TableCell>{item.narrative}{item.reference ? ` (${item.reference})` : ''}</TableCell>
                                                    <TableCell className="text-right tabular-nums">{item.entry_type === 'debit' ? gbp(item.amount) : ''}</TableCell>
                                                    <TableCell className="text-right tabular-nums">{item.entry_type === 'credit' ? gbp(item.amount) : ''}</TableCell>
                                                    <TableCell>
                                                        <input
                                                            type="checkbox"
                                                            className="h-4 w-4 rounded accent-primary"
                                                            aria-label={`On the statement: ${item.narrative}`}
                                                            checked={item.cleared}
                                                            disabled={locked}
                                                            onChange={() => post(`/ledger/reconciliations/${id}/items/${item.id}/tick`, { cleared: !item.cleared })}
                                                        />
                                                    </TableCell>
                                                    <TableCell className="min-w-[180px]">
                                                        {!item.cleared && (
                                                            <ReasonField
                                                                label={`Reason for ${item.narrative}`}
                                                                initial={item.explanation ?? ''}
                                                                disabled={locked}
                                                                onSave={(explanation) => router.put(`/ledger/reconciliations/${id}/items/${item.id}/explanation`, { explanation }, { preserveScroll: true })}
                                                            />
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="space-y-3 p-4">
                            <h2 className="text-base font-semibold">Bank statement file (optional)</h2>
                            <p className="text-sm text-muted-foreground">
                                The dummy Metro Bank file has columns Date, Description, Money In, Money Out and Balance, with dates written as 16.12.2026. It is made-up data, not a real bank export. A different bank file can be mapped the first time.
                            </p>
                            <a href="/ledger/reconciliations/sample-csv" className="text-sm text-foreground underline">Download a dummy Metro Bank CSV</a>
                            {reconciliation.warnings.length > 0 && (
                                <ul className="list-disc space-y-1 pl-5 text-sm text-amber-800">
                                    {reconciliation.warnings.map((warning) => <li key={warning}>{warning}</li>)}
                                </ul>
                            )}
                            {canPrepare && !reconciliation.locked && (
                                <form
                                    className="flex flex-wrap items-end gap-3"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        const input = e.currentTarget.elements.namedItem('statement') as HTMLInputElement;
                                        const file = input.files?.[0];
                                        if (!file) return;
                                        router.post(`/ledger/reconciliations/${id}/statement`, { statement: file, remember_mapping: remember }, { forceFormData: true, preserveScroll: true });
                                    }}
                                >
                                    <div className="space-y-1.5">
                                        <Label htmlFor="statement">CSV file</Label>
                                        <Input id="statement" name="statement" type="file" accept=".csv,text/csv" />
                                    </div>
                                    <label className="flex items-center gap-2 text-sm">
                                        <input type="checkbox" className="h-4 w-4 rounded accent-primary" checked={remember} onChange={(e) => setRemember(e.target.checked)} />
                                        Remember these columns for the firm
                                    </label>
                                    <Button size="sm" type="submit">Upload</Button>
                                    {reconciliation.has_statement && (
                                        <Button size="sm" variant="outline" type="button" onClick={() => router.delete(`/ledger/reconciliations/${id}/statement`, { preserveScroll: true })}>
                                            Remove file
                                        </Button>
                                    )}
                                </form>
                            )}
                            {reconciliation.has_statement && (
                                <p className="text-sm">
                                    File: <a className="underline" href={`/ledger/reconciliations/${id}/statement`}>{reconciliation.statement_name}</a>
                                    {reconciliation.csv_closing_balance ? ` · last balance in the file ${gbp(reconciliation.csv_closing_balance)}` : ''}
                                </p>
                            )}
                            {reconciliation.needs_mapping && (
                                <form
                                    className="grid gap-3 sm:grid-cols-3"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        router.put(`/ledger/reconciliations/${id}/mapping`, { mapping, remember_mapping: remember }, { preserveScroll: true });
                                    }}
                                >
                                    {([
                                        ['date', 'Date'],
                                        ['description', 'Description'],
                                        ['money_in', 'Money in'],
                                        ['money_out', 'Money out'],
                                        ['balance', 'Balance'],
                                        ['reference', 'Reference'],
                                    ] as const).map(([key, label]) => (
                                        <div key={key} className="space-y-1.5">
                                            <Label htmlFor={`map-${key}`}>{label}</Label>
                                            <select
                                                id={`map-${key}`}
                                                className="h-10 w-full rounded-xl border border-input bg-card px-3 text-sm"
                                                value={mapping[key]}
                                                onChange={(e) => setMapping((prev) => ({ ...prev, [key]: e.target.value }))}
                                            >
                                                <option value="">Not in this file</option>
                                                {reconciliation.csv_headers.map((header) => <option key={header} value={header}>{header}</option>)}
                                            </select>
                                        </div>
                                    ))}
                                    <div className="sm:col-span-3">
                                        <Button size="sm" type="submit">Read the file</Button>
                                    </div>
                                </form>
                            )}
                            {canPrepare && !reconciliation.locked && reconciliation.statement_lines.length > 0 && (
                                <Button size="sm" variant="outline" type="button" onClick={() => post(`/ledger/reconciliations/${id}/suggest`)}>Suggest matches</Button>
                            )}
                            {reconciliation.statement_lines.length > 0 && (
                                <div className="overflow-x-auto">
                                    <Table className="min-w-[860px]">
                                        <TableHeader>
                                            <TableHeaderRow>
                                                <TableHead>Date</TableHead>
                                                <TableHead>Description</TableHead>
                                                <TableHead className="text-right">In</TableHead>
                                                <TableHead className="text-right">Out</TableHead>
                                                <TableHead className="text-right">Balance</TableHead>
                                                <TableHead>Match</TableHead>
                                            </TableHeaderRow>
                                        </TableHeader>
                                        <TableBody>
                                            {reconciliation.statement_lines.map((line) => (
                                                <TableRow key={line.id}>
                                                    <TableCell className="whitespace-nowrap">{line.line_date_display}</TableCell>
                                                    <TableCell>{line.description}{line.reference ? ` (${line.reference})` : ''}</TableCell>
                                                    <TableCell className="text-right tabular-nums">{line.money_in !== '0.00' ? gbp(line.money_in) : ''}</TableCell>
                                                    <TableCell className="text-right tabular-nums">{line.money_out !== '0.00' ? gbp(line.money_out) : ''}</TableCell>
                                                    <TableCell className="text-right tabular-nums">{line.balance !== null ? gbp(line.balance) : ''}</TableCell>
                                                    <TableCell className="min-w-[240px]">
                                                        {line.fully_matched ? <p className="text-sm">Matched</p> : <p className="text-sm text-muted-foreground">Not fully matched</p>}
                                                        {line.matches.map((match) => {
                                                            const item = reconciliation.cash_items.find((cash) => cash.id === match.cash_item_id);
                                                            return (
                                                                <p key={match.id} className="mt-1 text-xs">
                                                                    {gbp(match.amount)} {item ? item.narrative : ''}
                                                                    {canPrepare && !reconciliation.locked && (
                                                                        <button type="button" className="ml-2 underline" onClick={() => router.delete(`/ledger/reconciliations/${id}/matches/${match.id}`, { preserveScroll: true })}>Undo</button>
                                                                    )}
                                                                </p>
                                                            );
                                                        })}
                                                        {line.suggested && canPrepare && !reconciliation.locked && (
                                                            <p className="mt-1 text-xs">
                                                                Suggested: {line.suggested.label}
                                                                <button type="button" className="ml-2 underline" onClick={() => post(`/ledger/reconciliations/${id}/lines/${line.id}/confirm`)}>Confirm</button>
                                                                <button type="button" className="ml-2 underline" onClick={() => post(`/ledger/reconciliations/${id}/lines/${line.id}/dismiss`)}>Not this</button>
                                                            </p>
                                                        )}
                                                        <MatchControl line={line} cashItems={reconciliation.cash_items} reconciliationId={id} disabled={locked} />
                                                        {!line.fully_matched && (
                                                            <div className="mt-2">
                                                                <ReasonField
                                                                    label={`Reason for ${line.description}`}
                                                                    initial={line.explanation ?? ''}
                                                                    disabled={locked}
                                                                    onSave={(explanation) => router.put(`/ledger/reconciliations/${id}/lines/${line.id}/explanation`, { explanation }, { preserveScroll: true })}
                                                                />
                                                            </div>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="space-y-3 p-4">
                            <h2 className="text-base font-semibold">Sign-off</h2>
                            {reconciliation.workflow_status === 'draft' && reconciliation.sign_off_blockers.length > 0 && (
                                <ul className="list-disc space-y-1 pl-5 text-sm">
                                    {reconciliation.sign_off_blockers.map((blocker) => <li key={blocker}>{blocker}</li>)}
                                </ul>
                            )}
                            {reconciliation.workflow_status === 'signed_off' ? (
                                <p className="text-sm text-muted-foreground">Signed and locked. Nothing on this record can be changed.</p>
                            ) : canSignOff ? (
                                <>
                                    <p className="text-sm text-muted-foreground">The date is recorded when you sign. It cannot be typed in. Nothing is sent to the bank or to a client.</p>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <div className="space-y-1.5">
                                            <Label htmlFor="sign_name">Name</Label>
                                            <Input id="sign_name" value={signName} onChange={(e) => setSignName(e.target.value)} />
                                            {errors?.name && <p className="text-xs text-destructive">{errors.name}</p>}
                                        </div>
                                        <div className="space-y-1.5 sm:col-span-2">
                                            <Label htmlFor="sign_comment">Comment</Label>
                                            <Textarea id="sign_comment" rows={2} value={signComment} onChange={(e) => setSignComment(e.target.value)} placeholder="For example: Agreed. Cheque 100234 not yet cleared." />
                                            {errors?.comment && <p className="text-xs text-destructive">{errors.comment}</p>}
                                        </div>
                                    </div>
                                    <Button
                                        size="sm"
                                        type="button"
                                        disabled={reconciliation.sign_off_blockers.length > 0 || signName.trim() === '' || signComment.trim() === ''}
                                        onClick={() => post(`/ledger/reconciliations/${id}/sign-off`, { name: signName, comment: signComment })}
                                    >
                                        Sign off and lock
                                    </Button>
                                </>
                            ) : (
                                <p className="text-sm text-muted-foreground">Only a COFA, or someone given the sign-off permission, can sign this off. Preparing it needs the manage-finances permission.</p>
                            )}
                        </CardContent>
                    </Card>
                </>
            )}
        </AppLayout>
    );
}
