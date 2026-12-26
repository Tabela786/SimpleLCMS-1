import { useEffect, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Progress } from '@/components/ui/progress';
import { Badge } from '@/components/ui/badge';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { CloudImportPanel, type CloudImportProps } from '@/components/import/CloudImportPanel';

interface ImportType {
    key: string;
    label: string;
    summary: string;
    opening_balance: boolean;
}

interface FieldOption {
    key: string;
    label: string;
    hint: string;
    required: boolean;
}

interface RowNote {
    row_number: number;
    message: string;
    status?: string;
}

interface ImportBatch {
    id: string;
    type: string;
    type_label: string;
    source: string;
    status: string;
    status_label: string;
    duplicate_mode: 'skip' | 'update';
    dry_run: boolean;
    original_filename: string | null;
    total_rows: number;
    processed_rows: number;
    created_count: number;
    updated_count: number;
    skipped_count: number;
    failed_count: number;
    failure_reason: string | null;
    headers: string[];
    column_map: Record<string, string>;
    fields: FieldOption[];
    created_at_display: string;
    user_name: string | null;
    undone_at_display: string | null;
    undo_notes: string[];
    file_delete_after_display: string | null;
    can_undo: boolean;
    saved: boolean;
    errors?: RowNote[];
    errors_truncated?: boolean;
    skipped?: RowNote[];
    skipped_truncated?: boolean;
    preview?: RowNote[];
}

interface HistoryRow {
    id: string;
    type_label: string;
    status_label: string;
    original_filename: string | null;
    created_at_display: string;
    user_name: string | null;
    created_count: number;
    updated_count: number;
    skipped_count: number;
    failed_count: number;
    dry_run: boolean;
    saved: boolean;
}

interface ZipPreview {
    batch_id: string;
    filename: string | null;
    clients: { name: string; matters: { name: string; documents: { filename: string }[] }[] }[];
    matters: { client: string; name: string; documents: number }[];
    documents: { filename: string; client: string; matter: string }[];
    skipped: string[];
    counts: { clients: number; matters: number; documents: number };
}

interface Props {
    types: ImportType[];
    batch: ImportBatch | null;
    batches: HistoryRow[];
    canOpeningBalances: boolean;
    zipPreview?: ZipPreview | null;
    canSpreadsheetImport?: boolean;
    cloudImport?: CloudImportProps;
}

const selectClass = 'flex h-11 sm:h-10 w-full rounded-xl border border-input bg-card px-3 py-2 text-base sm:text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2';

export default function ImportData({ types, batch, batches, canOpeningBalances, zipPreview = null, canSpreadsheetImport = true, cloudImport }: Props) {
    const [live, setLive] = useState<ImportBatch | null>(null);
    const initialTab = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tab') === 'cloud' ? 'cloud' : 'files';
    const [tab, setTab] = useState<'files' | 'cloud'>(canSpreadsheetImport ? initialTab : 'cloud');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [undoOpen, setUndoOpen] = useState(false);
    const [agreed, setAgreed] = useState(false);
    const [zipAgreed, setZipAgreed] = useState(false);
    const zipForm = useForm({ file: null as File | null });
    const shown = live && batch && live.id === batch.id ? { ...batch, ...live } : batch;

    const upload = useForm({
        type: 'contacts',
        duplicate_mode: 'skip' as 'skip' | 'update',
        file: null as File | null,
    });

    const mapping = useForm({
        duplicate_mode: (shown?.duplicate_mode ?? 'skip') as 'skip' | 'update',
        column_map: (shown?.column_map ?? {}) as Record<string, string>,
    });

    useEffect(() => {
        if (!shown) return;
        mapping.setData({
            duplicate_mode: shown.duplicate_mode,
            column_map: shown.column_map,
        });
        // The form is reset when a different batch is opened.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [shown?.id]);

    useEffect(() => {
        if (!shown || (shown.status !== 'validating' && shown.status !== 'importing')) return;
        const timer = window.setInterval(async () => {
            const response = await fetch(`/settings/import/batches/${shown.id}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) return;
            const next = await response.json() as ImportBatch;
            if (next.status !== 'validating' && next.status !== 'importing') {
                router.reload();
            } else {
                setLive(next);
            }
        }, 2000);
        return () => window.clearInterval(timer);
    }, [shown?.id, shown?.status]);

    const running = shown?.status === 'validating' || shown?.status === 'importing';
    const percent = shown && shown.total_rows > 0
        ? Math.min(100, Math.round((shown.processed_rows / shown.total_rows) * 100))
        : 0;
    const openingBlocked = upload.data.type === 'opening_balances' && !canOpeningBalances;

    return (
        <AppLayout title="Import data">
            <Head title="Import data" />

            <div className="mb-6 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Import data</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        Bring clients, matters, tasks, time and opening balances across from another system. Nothing already stored is deleted.
                    </p>
                </div>
                <Button variant="outline" asChild>
                    <Link href="/settings/import/guide">API guide</Link>
                </Button>
            </div>

            {!shown && (
                <div className="mb-4 flex gap-2">
                    {canSpreadsheetImport && (
                        <Button type="button" variant={tab === 'files' ? 'default' : 'outline'} onClick={() => setTab('files')}>Spreadsheet and ZIP</Button>
                    )}
                    <Button type="button" variant={tab === 'cloud' ? 'default' : 'outline'} onClick={() => setTab('cloud')}>OneDrive / SharePoint</Button>
                </div>
            )}

            {!shown && tab === 'cloud' && cloudImport && (
                <div className="mb-6">
                    <CloudImportPanel cloud={cloudImport} />
                </div>
            )}

            {!shown && tab === 'files' && canSpreadsheetImport && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-4 p-6">
                        <div>
                            <p className="text-sm font-semibold text-foreground">ZIP folder import</p>
                            <p className="mt-0.5 text-sm text-muted-foreground">
                                Upload a .zip laid out as Client name / Matter name / document.pdf, or as flat client folders. You will see a preview before anything is saved.
                            </p>
                        </div>
                        <form
                            className="flex flex-col gap-3 sm:flex-row sm:items-end"
                            onSubmit={(event) => {
                                event.preventDefault();
                                zipForm.post('/settings/import/zip', { forceFormData: true });
                            }}
                        >
                            <div className="flex-1 space-y-1.5">
                                <Label htmlFor="zip-file">ZIP file</Label>
                                <Input id="zip-file" type="file" accept=".zip,application/zip" onChange={(event) => zipForm.setData('file', event.target.files?.[0] ?? null)} />
                            </div>
                            <Button type="submit" disabled={zipForm.processing || !zipForm.data.file}>Preview ZIP</Button>
                        </form>
                        {zipPreview && (
                            <div className="space-y-3 rounded-xl border border-border/60 p-4">
                                <p className="text-sm font-semibold text-foreground">Preview of {zipPreview.filename}</p>
                                <p className="text-sm text-muted-foreground">
                                    {zipPreview.counts.clients} clients, {zipPreview.counts.matters} matters, {zipPreview.counts.documents} documents.
                                </p>
                                <ul className="space-y-1 text-sm">
                                    {zipPreview.clients.map((client) => (
                                        <li key={client.name}>
                                            <span className="font-medium">{client.name}</span>
                                            {' — '}
                                            {client.matters.map((matter) => `${matter.name} (${matter.documents.length})`).join(', ')}
                                        </li>
                                    ))}
                                </ul>
                                {zipPreview.skipped.length > 0 && (
                                    <p className="text-xs text-muted-foreground">{zipPreview.skipped.length} files will be skipped.</p>
                                )}
                                <label className="flex items-start gap-2 text-sm">
                                    <input type="checkbox" className="mt-0.5 h-4 w-4" checked={zipAgreed} onChange={(event) => setZipAgreed(event.target.checked)} />
                                    <span>I have checked this preview and want to import these clients, matters and documents.</span>
                                </label>
                                <Button
                                    type="button"
                                    disabled={!zipAgreed}
                                    onClick={() => router.post(`/settings/import/zip/${zipPreview.batch_id}/confirm`, { confirm: true })}
                                >
                                    Confirm ZIP import
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            {!shown && tab === 'files' && canSpreadsheetImport && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-5 p-6">
                        <div>
                            <p className="text-sm font-semibold text-foreground">1. Choose what you are bringing in</p>
                            <p className="mt-0.5 text-sm text-muted-foreground">Do clients first, then matters, then tasks, then time, then opening balances.</p>
                        </div>
                        <div className="grid gap-3">
                            {types.map((type) => {
                                const disabled = type.opening_balance && !canOpeningBalances;
                                const active = upload.data.type === type.key;
                                return (
                                    <button
                                        key={type.key}
                                        type="button"
                                        disabled={disabled}
                                        onClick={() => upload.setData('type', type.key)}
                                        className={cn(
                                            'rounded-xl border p-4 text-left transition-colors',
                                            active ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-border/60 hover:border-primary/40',
                                            disabled && 'cursor-not-allowed opacity-60',
                                        )}
                                    >
                                        <span className="block text-sm font-semibold text-foreground">{type.label}</span>
                                        <span className="mt-0.5 block text-sm text-muted-foreground">{type.summary}</span>
                                        {disabled && (
                                            <span className="mt-1 block text-xs text-muted-foreground">Opening balances also need the accounts permission.</span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>

                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <a href={`/settings/import/templates/${upload.data.type}?format=xlsx`}>Download Excel template</a>
                            </Button>
                            <Button variant="outline" asChild>
                                <a href={`/settings/import/templates/${upload.data.type}?format=csv`}>Download CSV template</a>
                            </Button>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Each template has a header row, instructions, and made-up example rows. Delete the examples before you import a real file. Dates can be dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd.
                        </p>

                        <div>
                            <p className="text-sm font-semibold text-foreground">2. If a record is already here</p>
                            <div className="mt-2 grid gap-3 sm:grid-cols-2">
                                <Choice
                                    active={upload.data.duplicate_mode === 'skip'}
                                    title="Skip it"
                                    hint="Leave the existing record as it is. This is the usual choice."
                                    onClick={() => upload.setData('duplicate_mode', 'skip')}
                                />
                                <Choice
                                    active={upload.data.duplicate_mode === 'update'}
                                    title="Update it"
                                    hint="Fill in the details from the file. Blank cells do not wipe what is already stored. Ledger entries are never changed."
                                    onClick={() => upload.setData('duplicate_mode', 'update')}
                                />
                            </div>
                        </div>

                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                upload.post('/settings/import', { forceFormData: true });
                            }}
                            className="space-y-3"
                        >
                            <div className="space-y-1.5">
                                <Label htmlFor="import-file">3. Upload the file</Label>
                                <Input
                                    id="import-file"
                                    type="file"
                                    accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                    onChange={(event) => upload.setData('file', event.target.files?.[0] ?? null)}
                                />
                                {upload.errors.file && <p className="text-xs text-destructive">{upload.errors.file}</p>}
                                {upload.errors.type && <p className="text-xs text-destructive">{upload.errors.type}</p>}
                            </div>
                            <Button type="submit" disabled={upload.processing || !upload.data.file || openingBlocked}>
                                {upload.processing ? 'Uploading…' : 'Upload file'}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            )}

            {shown && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-5 p-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p className="text-sm font-semibold text-foreground">{shown.type_label}</p>
                                <p className="mt-0.5 text-sm text-muted-foreground">
                                    {shown.original_filename ?? 'Pasted records'} · {shown.created_at_display}
                                    {shown.user_name ? ` · ${shown.user_name}` : ''}
                                </p>
                            </div>
                            <Badge variant={shown.status === 'failed' ? 'destructive' : shown.saved ? 'success' : 'secondary'}>
                                {shown.status_label}
                            </Badge>
                        </div>

                        {running && (
                            <div className="space-y-2">
                                <Progress value={percent} />
                                <p className="text-sm text-muted-foreground">
                                    {shown.total_rows > 0
                                        ? `${shown.processed_rows.toLocaleString('en-GB')} of ${shown.total_rows.toLocaleString('en-GB')} rows`
                                        : 'Working through the file…'}
                                </p>
                            </div>
                        )}

                        {shown.failure_reason && <p className="text-sm text-destructive">{shown.failure_reason}</p>}

                        {shown.source === 'spreadsheet' && !running && shown.status !== 'completed' && (
                            <form
                                className="space-y-4"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    mapping.put(`/settings/import/${shown.id}/map`, { preserveScroll: true });
                                }}
                            >
                                <div>
                                    <p className="text-sm font-semibold text-foreground">Match the columns</p>
                                    <p className="mt-0.5 text-sm text-muted-foreground">Columns are matched by their heading. Change any that landed in the wrong place.</p>
                                </div>
                                <div className="space-y-3">
                                    {shown.headers.map((header) => (
                                        <div key={header} className="grid gap-2 sm:grid-cols-2 sm:items-center">
                                            <p className="text-sm text-foreground">{header}</p>
                                            <select
                                                className={selectClass}
                                                value={mapping.data.column_map[header] ?? 'ignore'}
                                                onChange={(event) => mapping.setData('column_map', {
                                                    ...mapping.data.column_map,
                                                    [header]: event.target.value,
                                                })}
                                            >
                                                <option value="ignore">Ignore this column</option>
                                                {shown.fields.map((field) => (
                                                    <option key={field.key} value={field.key}>
                                                        {field.label}{field.required ? ' (needed)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    ))}
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Choice
                                        active={mapping.data.duplicate_mode === 'skip'}
                                        title="Skip records already here"
                                        hint="The usual choice."
                                        onClick={() => mapping.setData('duplicate_mode', 'skip')}
                                    />
                                    <Choice
                                        active={mapping.data.duplicate_mode === 'update'}
                                        title="Update records already here"
                                        hint="Ledger entries are still never changed."
                                        onClick={() => mapping.setData('duplicate_mode', 'update')}
                                    />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="submit" variant="outline" disabled={mapping.processing}>Save column match</Button>
                                    <Button
                                        type="button"
                                        disabled={mapping.processing}
                                        onClick={() => router.post(`/settings/import/${shown.id}/check`)}
                                    >
                                        Check this file
                                    </Button>
                                </div>
                            </form>
                        )}

                        <Counts batch={shown} />

                        {shown.preview && shown.preview.length > 0 && (
                            <div>
                                <p className="text-sm font-semibold text-foreground">{shown.saved ? 'Added, for example' : 'What will be added, for example'}</p>
                                <ul className="mt-2 space-y-1">
                                    {shown.preview.map((row) => (
                                        <li key={`${row.row_number}-${row.message}`} className="text-sm text-muted-foreground">
                                            Row {row.row_number}: {row.message}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {shown.errors && shown.errors.length > 0 && (
                            <ProblemList
                                title="Rows with a problem"
                                rows={shown.errors}
                                truncated={shown.errors_truncated}
                                total={shown.failed_count}
                            />
                        )}

                        {shown.skipped && shown.skipped.length > 0 && (
                            <ProblemList
                                title="Rows left as they were"
                                rows={shown.skipped}
                                truncated={shown.skipped_truncated}
                                total={shown.skipped_count}
                            />
                        )}

                        {shown.undo_notes.length > 0 && (
                            <div>
                                <p className="text-sm font-semibold text-foreground">Left in place when this import was undone</p>
                                <ul className="mt-2 space-y-1">
                                    {shown.undo_notes.map((note) => (
                                        <li key={note} className="text-sm text-muted-foreground">{note}</li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {shown.file_delete_after_display && (
                            <p className="text-xs text-muted-foreground">
                                The uploaded file is stored privately for your firm and will be deleted after {shown.file_delete_after_display}.
                            </p>
                        )}

                        {!running && (
                            <div className="flex flex-wrap gap-2">
                                {shown.source === 'spreadsheet' && shown.status !== 'failed' && !(shown.saved && !shown.undone_at_display) && (
                                    <Button type="button" variant="outline" onClick={() => router.post(`/settings/import/${shown.id}/run`, { dry_run: true })}>
                                        Test run
                                    </Button>
                                )}
                                {shown.source === 'spreadsheet' && shown.status !== 'failed' && !(shown.saved && !shown.undone_at_display) && (
                                    <Button type="button" onClick={() => { setAgreed(false); setConfirmOpen(true); }}>
                                        Import
                                    </Button>
                                )}
                                {shown.can_undo && (
                                    <Button type="button" variant="destructive" onClick={() => setUndoOpen(true)}>
                                        Undo this import
                                    </Button>
                                )}
                                <Button type="button" variant="ghost" asChild>
                                    <Link href="/settings/import">Start another import</Link>
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            {tab === 'files' && canSpreadsheetImport && (
            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="p-6">
                    <p className="text-sm font-semibold text-foreground">Past imports</p>
                    {batches.length === 0 ? (
                        <p className="mt-2 text-sm text-muted-foreground">No imports yet.</p>
                    ) : (
                        <ul className="mt-3 divide-y divide-border/60">
                            {batches.map((item) => (
                                <li key={item.id} className="flex flex-col gap-1 py-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <Link href={`/settings/import/${item.id}`} className="text-sm font-medium text-primary">
                                            {item.type_label}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {item.created_at_display}{item.user_name ? ` · ${item.user_name}` : ''}{item.original_filename ? ` · ${item.original_filename}` : ''}
                                        </p>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {item.status_label} · added {item.created_count}, updated {item.updated_count}, skipped {item.skipped_count}, failed {item.failed_count}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>
            )}

            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Import these records?</DialogTitle>
                        <DialogDescription>
                            This will add the valid rows to your firm. Rows with a problem are left out. Records already here are {shown?.duplicate_mode === 'update' ? 'updated' : 'skipped'}. Nothing is deleted. Opening balances are added as new entries and never change the ledger.
                        </DialogDescription>
                    </DialogHeader>
                    <label className="flex items-start gap-2 text-sm text-foreground">
                        <input type="checkbox" className="mt-1" checked={agreed} onChange={(event) => setAgreed(event.target.checked)} />
                        I understand this will add these records to the firm.
                    </label>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setConfirmOpen(false)}>Cancel</Button>
                        <Button
                            type="button"
                            disabled={!agreed || !shown}
                            onClick={() => {
                                if (!shown) return;
                                router.post(`/settings/import/${shown.id}/run`, { confirm: true });
                                setConfirmOpen(false);
                            }}
                        >
                            Import now
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={undoOpen} onOpenChange={setUndoOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Undo this import?</DialogTitle>
                        <DialogDescription>
                            This removes only the records this import added, and only if nobody has changed them since. Anything edited, billed or used since is left in place and listed. Records that were already here are not put back to how they were.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setUndoOpen(false)}>Cancel</Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={() => {
                                if (!shown) return;
                                router.post(`/settings/import/${shown.id}/undo`);
                                setUndoOpen(false);
                            }}
                        >
                            Undo this import
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

function Choice({ active, title, hint, onClick }: { active: boolean; title: string; hint: string; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={cn(
                'rounded-xl border p-4 text-left transition-colors',
                active ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'border-border/60 hover:border-primary/40',
            )}
        >
            <span className="block text-sm font-semibold text-foreground">{title}</span>
            <span className="mt-0.5 block text-xs text-muted-foreground">{hint}</span>
        </button>
    );
}

function Counts({ batch }: { batch: ImportBatch }) {
    if (batch.status === 'uploaded') return null;
    const label = batch.saved ? 'Added' : 'Would add';
    return (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Count label={label} value={batch.created_count} />
            <Count label={batch.saved ? 'Updated' : 'Would update'} value={batch.updated_count} />
            <Count label="Skipped" value={batch.skipped_count} />
            <Count label="Problems" value={batch.failed_count} />
        </div>
    );
}

function Count({ label, value }: { label: string; value: number }) {
    return (
        <div className="rounded-xl border border-border/60 p-3">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p className="text-xl font-semibold text-foreground">{value.toLocaleString('en-GB')}</p>
        </div>
    );
}

function ProblemList({ title, rows, truncated, total }: { title: string; rows: RowNote[]; truncated?: boolean; total: number }) {
    return (
        <div>
            <p className="text-sm font-semibold text-foreground">{title}</p>
            <ul className="mt-2 space-y-1">
                {rows.map((row) => (
                    <li key={`${row.row_number}-${row.message}`} className="text-sm text-muted-foreground">{row.message}</li>
                ))}
            </ul>
            {truncated && (
                <p className="mt-2 text-xs text-muted-foreground">Showing the first {rows.length.toLocaleString('en-GB')} of {total.toLocaleString('en-GB')}.</p>
            )}
        </div>
    );
}
