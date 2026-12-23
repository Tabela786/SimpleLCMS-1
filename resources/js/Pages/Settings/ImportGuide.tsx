import { FormEvent, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface TokenRow {
    id: number;
    name: string;
    created_at_display: string | null;
    last_used_at_display: string | null;
}

interface ApiKeyRow {
    id: string;
    name: string;
    prefix: string;
    created_at_display: string | null;
    last_used_at_display: string | null;
    revoked: boolean;
    revoked_at_display: string | null;
}

interface Props {
    tokens: TokenRow[];
    newToken: string | null;
    apiKeys?: ApiKeyRow[];
    newApiKey?: string | null;
    canManageApiKeys?: boolean;
    canImportTokens?: boolean;
    baseUrl: string;
    canOpeningBalances: boolean;
}

export default function ImportGuide({ tokens, newToken, apiKeys = [], newApiKey = null, canManageApiKeys = false, canImportTokens = true, baseUrl, canOpeningBalances }: Props) {
    const [name, setName] = useState('');
    const [apiKeyName, setApiKeyName] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const root = `${baseUrl}/api/v1/import`;
    const bulkRoot = `${baseUrl}/api/v1/bulk-upload`;

    function createToken(event: FormEvent) {
        event.preventDefault();
        setSaving(true);
        setError(null);
        router.post('/settings/import/tokens', { name }, {
            preserveScroll: true,
            onError: (errors) => setError(errors.name ?? 'The token could not be created.'),
            onFinish: () => setSaving(false),
        });
    }

    return (
        <AppLayout title="API guide">
            <Head title="API guide" />

            <div className="mb-6 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">API guide</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        A token lets another program send the same records as the spreadsheet. It can only import, and only into your firm.
                    </p>
                </div>
                <Button variant="outline" asChild>
                    <Link href="/settings/import">Import data</Link>
                </Button>
            </div>

            {newApiKey && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-2 p-6">
                        <p className="text-sm font-semibold text-foreground">Copy this API key now. It will not be shown again.</p>
                        <Input readOnly value={newApiKey} aria-label="New firm API key" />
                        <p className="text-xs text-muted-foreground">The key is stored hashed. It only works for your firm. If it is lost, revoke it and create a new one.</p>
                    </CardContent>
                </Card>
            )}

            {canManageApiKeys && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-4 p-6">
                        <div>
                            <p className="text-sm font-semibold text-foreground">Firm API keys</p>
                            <p className="mt-0.5 text-sm text-muted-foreground">A firm admin or partner can create a key for bulk upload. The key is shown once, stored hashed, and can be revoked.</p>
                        </div>
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                router.post('/settings/import/api-keys', { name: apiKeyName }, { preserveScroll: true });
                            }}
                            className="flex flex-col gap-3 sm:flex-row sm:items-end"
                        >
                            <div className="flex-1 space-y-1.5">
                                <Label htmlFor="api-key-name">Name</Label>
                                <Input id="api-key-name" value={apiKeyName} onChange={(event) => setApiKeyName(event.target.value)} placeholder="Case migration bot" />
                            </div>
                            <Button type="submit" disabled={apiKeyName.trim() === ''}>Create API key</Button>
                        </form>
                        {apiKeys.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No firm API keys yet.</p>
                        ) : (
                            <ul className="divide-y divide-border/60">
                                {apiKeys.map((key) => (
                                    <li key={key.id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                        <div>
                                            <p className="text-sm font-medium text-foreground">{key.name} · {key.prefix}…</p>
                                            <p className="text-xs text-muted-foreground">
                                                Created {key.created_at_display ?? '—'}
                                                {key.revoked ? ` · Revoked ${key.revoked_at_display ?? ''}` : (key.last_used_at_display ? ` · Last used ${key.last_used_at_display}` : ' · Not used yet')}
                                            </p>
                                        </div>
                                        {!key.revoked && (
                                            <Button type="button" variant="destructiveGhost" onClick={() => router.delete(`/settings/import/api-keys/${key.id}`)}>
                                                Revoke
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            )}

            {newToken && (
                <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                    <CardContent className="space-y-2 p-6">
                        <p className="text-sm font-semibold text-foreground">Copy this token now. It will not be shown again.</p>
                        <Input readOnly value={newToken} aria-label="New import token" />
                        <p className="text-xs text-muted-foreground">Treat it like a password. If it is lost, revoke it and create a new one.</p>
                    </CardContent>
                </Card>
            )}

            {canImportTokens && (
            <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-4 p-6">
                    <div>
                        <p className="text-sm font-semibold text-foreground">Tokens</p>
                        <p className="mt-0.5 text-sm text-muted-foreground">Create a token for the old system, or for whoever is helping you move. Revoke it when the move is finished.</p>
                    </div>
                    <form onSubmit={createToken} className="flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div className="flex-1 space-y-1.5">
                            <Label htmlFor="token-name">Name</Label>
                            <Input id="token-name" value={name} onChange={(event) => setName(event.target.value)} placeholder="Old system" />
                            {error && <p className="text-xs text-destructive">{error}</p>}
                        </div>
                        <Button type="submit" disabled={saving || name.trim() === ''}>
                            {saving ? 'Creating…' : 'Create token'}
                        </Button>
                    </form>
                    {tokens.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No tokens yet.</p>
                    ) : (
                        <ul className="divide-y divide-border/60">
                            {tokens.map((token) => (
                                <li key={token.id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <p className="text-sm font-medium text-foreground">{token.name}</p>
                                        <p className="text-xs text-muted-foreground">
                                            Created {token.created_at_display ?? '—'}
                                            {token.last_used_at_display ? ` · Last used ${token.last_used_at_display}` : ' · Not used yet'}
                                        </p>
                                    </div>
                                    <Button type="button" variant="destructiveGhost" onClick={() => router.delete(`/settings/import/tokens/${token.id}`)}>
                                        Revoke
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>
            )}

            <Card className="mb-6 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-4 p-6">
                    <div>
                        <p className="text-sm font-semibold text-foreground">Bulk upload API</p>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Send clients, matters and documents in one call. Use <span className="font-medium text-foreground">dry_run: true</span> to preview what would be created or matched. Leave dry_run off, or set it to false, to save. Clients are matched by reference or email inside your firm. Missing CL- and matter references are filled in on commit. Documents can be base64 or a multipart file. Nothing is emailed.
                        </p>
                    </div>
                    <Example title="Preview a bulk upload" text={bulkPreviewExample(bulkRoot)} />
                    <Example title="Commit a bulk upload" text={bulkCommitExample(bulkRoot)} />
                </CardContent>
            </Card>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-4 p-6">
                    <div>
                        <p className="text-sm font-semibold text-foreground">How to send records</p>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Send a list of records as JSON. The field names are the same as the spreadsheet headings. Up to 1,000 records per call. Add <span className="font-medium text-foreground">dry_run: true</span> to see what would happen without saving anything. By default a record that is already here is skipped. Send <span className="font-medium text-foreground">duplicate_mode: "update"</span> to fill in the existing record instead. Nothing is ever deleted.
                        </p>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Dates can be dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd. Do clients first, then matters, then tasks, then time
                        {canOpeningBalances ? ', then opening balances' : ''}. Opening balances are one new dated entry per matter and never change entries already on the ledger.
                    </p>
                    <Example title="Clients" text={clientsExample(root)} />
                    <Example title="Matters" text={mattersExample(root)} />
                    <Example title="Tasks and key dates" text={tasksExample(root)} />
                    <Example title="Time" text={timeExample(root)} />
                    {canOpeningBalances && <Example title="Opening balances" text={balancesExample(root)} />}
                    <p className="text-sm text-muted-foreground">
                        Each reply lists every row as added, updated, skipped or failed, in plain English, together with the counts. A revoked token is refused. The token only works for your firm.
                    </p>
                </CardContent>
            </Card>
        </AppLayout>
    );
}

function Example({ title, text }: { title: string; text: string }) {
    return (
        <div>
            <p className="text-sm font-semibold text-foreground">{title}</p>
            <pre className="mt-2 overflow-x-auto rounded-xl bg-muted p-4 text-sm text-foreground">{text}</pre>
        </div>
    );
}

function bulkPreviewExample(root: string): string {
    return `POST ${root}
Authorization: Bearer your-firm-api-key
Content-Type: application/json

{
  "dry_run": true,
  "clients": [
    {
      "first_name": "Jane",
      "last_name": "Smith",
      "email": "jane.smith@example.com"
    }
  ],
  "matters": [
    {
      "name": "Example employment advice",
      "client_email": "jane.smith@example.com",
      "practice_area": "employment"
    }
  ],
  "documents": [
    {
      "matter_reference": "MAT-0045",
      "filename": "example-letter.pdf",
      "content_base64": "JVBERi0xLjQK"
    }
  ]
}`;
}

function bulkCommitExample(root: string): string {
    return `POST ${root}
Authorization: Bearer your-firm-api-key
Content-Type: application/json

{
  "dry_run": false,
  "clients": [
    {
      "first_name": "Jane",
      "last_name": "Smith",
      "email": "jane.smith@example.com"
    }
  ],
  "matters": [
    {
      "name": "Example employment advice",
      "client_email": "jane.smith@example.com",
      "practice_area": "employment"
    }
  ]
}`;
}

function clientsExample(root: string): string {
    return `POST ${root}/contacts
Authorization: Bearer your-token-here
Content-Type: application/json

{
  "dry_run": true,
  "duplicate_mode": "skip",
  "records": [
    {
      "reference": "CLI-0001",
      "type": "individual",
      "prefix": "Mrs",
      "first_name": "Jane",
      "last_name": "Smith",
      "email": "jane.smith@example.com",
      "postcode": "SW1A 1AA"
    }
  ]
}`;
}

function mattersExample(root: string): string {
    return `POST ${root}/matters

{
  "records": [
    {
      "reference": "MAT-0045",
      "name": "Purchase of 1 Example Street",
      "client_reference": "CLI-0001",
      "matter_type": "conveyancing",
      "status": "open",
      "fee_earner_email": "fee.earner@example.com",
      "open_date": "01.03.2026",
      "deadline": "15.04.2026"
    }
  ]
}`;
}

function tasksExample(root: string): string {
    return `POST ${root}/tasks

{
  "records": [
    {
      "reference": "TSK-0001",
      "matter_reference": "MAT-0045",
      "kind": "task",
      "title": "Chase example search results",
      "date": "20.04.2026",
      "priority": "medium",
      "status": "todo"
    }
  ]
}`;
}

function timeExample(root: string): string {
    return `POST ${root}/time-entries

{
  "records": [
    {
      "reference": "TE-0001",
      "matter_reference": "MAT-0045",
      "user_email": "fee.earner@example.com",
      "date": "02.03.2026",
      "duration_minutes": 90,
      "description": "Review of an example contract",
      "activity_type": "advising",
      "billable": "yes",
      "rate": "250"
    }
  ]
}`;
}

function balancesExample(root: string): string {
    return `POST ${root}/opening-balances

{
  "records": [
    {
      "matter_reference": "MAT-0045",
      "date": "01.03.2026",
      "amount": "1500.00",
      "narrative": "Opening balance brought forward from the old system"
    }
  ]
}`;
}
