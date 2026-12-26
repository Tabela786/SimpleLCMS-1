import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';

interface CloudConnection {
    connected: boolean;
    email_address?: string | null;
    display_name?: string | null;
    connected_at?: string | null;
    last_error?: string | null;
}

export interface CloudImportProps {
    enabled: boolean;
    configured: boolean;
    demo?: boolean;
    callback_url: string;
    scopes: string[];
    connection?: CloudConnection | null;
    can_use: boolean;
}

interface BrowseItem {
    id: string;
    name: string;
    kind: 'folder' | 'file' | 'site' | 'drive';
    size_display?: string | null;
    modified_at?: string | null;
}

interface BrowseState {
    source: 'onedrive' | 'sharepoint';
    view: string;
    site_id?: string | null;
    drive_id?: string | null;
    item_id?: string | null;
    breadcrumbs: { id: string | null; name: string }[];
    items: BrowseItem[];
}

interface PreviewRow {
    id: string;
    drive_id?: string | null;
    name: string;
    size_display: string;
    modified_at?: string | null;
    status: string;
    reason?: string | null;
    matter_id?: string | null;
    skip: boolean;
}

interface MatterOption {
    id: string;
    name: string;
    matter_number: string | null;
}

function csrfToken(): string {
    return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? '';
}

async function jsonFetch(url: string, init?: RequestInit) {
    const response = await fetch(url, {
        ...init,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
            ...(init?.body ? { 'Content-Type': 'application/json' } : {}),
            ...(init?.headers ?? {}),
        },
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(typeof payload.message === 'string' ? payload.message : 'That request could not be completed.');
    }
    return payload;
}

export function CloudImportPanel({ cloud }: { cloud: CloudImportProps }) {
    const [source, setSource] = useState<'onedrive' | 'sharepoint'>('onedrive');
    const [browse, setBrowse] = useState<BrowseState | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const [preview, setPreview] = useState<PreviewRow[] | null>(null);
    const [matters, setMatters] = useState<MatterOption[]>([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<string | null>(null);

    const connected = Boolean(cloud.connection?.connected);

    const loadBrowse = async (next: Partial<BrowseState> & { source?: 'onedrive' | 'sharepoint' } = {}) => {
        setBusy(true);
        setError(null);
        try {
            const params = new URLSearchParams();
            params.set('source', next.source ?? source);
            if (next.site_id) params.set('site_id', next.site_id);
            if (next.drive_id) params.set('drive_id', next.drive_id);
            if (next.item_id) params.set('item_id', next.item_id);
            const payload = await jsonFetch(`/settings/import/cloud/browse?${params.toString()}`) as BrowseState;
            setBrowse(payload);
            setSelected([]);
            setPreview(null);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Could not browse Microsoft 365.');
        } finally {
            setBusy(false);
        }
    };

    useEffect(() => {
        if (cloud.enabled && cloud.configured && connected) {
            void loadBrowse({ source });
        }
        // Load the root when the connected tab opens or the source changes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cloud.enabled, cloud.configured, connected, source]);

    const openItem = (item: BrowseItem) => {
        if (!browse) return;
        if (item.kind === 'site') {
            void loadBrowse({ source: 'sharepoint', site_id: item.id });
            return;
        }
        if (item.kind === 'drive') {
            void loadBrowse({ source: 'sharepoint', site_id: browse.site_id, drive_id: item.id });
            return;
        }
        if (item.kind === 'folder') {
            void loadBrowse({
                source: browse.source,
                site_id: browse.site_id,
                drive_id: browse.drive_id,
                item_id: item.id,
            });
        }
    };

    const runPreview = async () => {
        if (!browse) return;
        setBusy(true);
        setError(null);
        try {
            const payload = await jsonFetch('/settings/import/cloud/preview', {
                method: 'POST',
                body: JSON.stringify({
                    source: browse.source,
                    drive_id: browse.drive_id,
                    folder_id: selected.length === 0 ? browse.item_id : undefined,
                    item_ids: selected.length > 0 ? selected : undefined,
                }),
            }) as { files: PreviewRow[]; matters: MatterOption[] };
            setPreview(payload.files);
            setMatters(payload.matters);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Could not preview those files.');
        } finally {
            setBusy(false);
        }
    };

    const confirmImport = async () => {
        if (!preview || !browse) return;
        setBusy(true);
        setError(null);
        try {
            const payload = await jsonFetch('/settings/import/cloud/import', {
                method: 'POST',
                body: JSON.stringify({
                    source: browse.source,
                    items: preview.map((row) => ({
                        id: row.id,
                        drive_id: row.drive_id,
                        matter_id: row.matter_id,
                        skip: row.skip || !row.matter_id,
                    })),
                }),
            }) as { imported: number; skipped: number; source: string };
            setResult(`Imported ${payload.imported} file${payload.imported === 1 ? '' : 's'} from ${payload.source}. ${payload.skipped} skipped.`);
            setPreview(null);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'The import could not be completed.');
        } finally {
            setBusy(false);
        }
    };

    if (!cloud.can_use) {
        return (
            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="p-6 text-sm text-muted-foreground">
                    OneDrive / SharePoint import is available to Firm Admins and Partners.
                </CardContent>
            </Card>
        );
    }

    if (!cloud.enabled) {
        return (
            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-2 p-6">
                    <div className="flex items-center gap-2">
                        <p className="text-sm font-semibold text-foreground">OneDrive / SharePoint</p>
                        <Badge variant="secondary">Read-only</Badge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Cloud Drive Import is not enabled for this firm yet. Contact the platform administrator.
                    </p>
                </CardContent>
            </Card>
        );
    }

    return (
        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
            <CardContent className="space-y-4 p-6">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="text-sm font-semibold text-foreground">OneDrive / SharePoint</p>
                    <Badge variant="secondary">Read-only</Badge>
                    {cloud.demo && <Badge variant="outline">Dummy data</Badge>}
                </div>
                <p className="text-sm text-muted-foreground">
                    Browse this firm’s OneDrive or SharePoint, preview the files, then import them onto matching matters. Simple Case Management never edits, renames, or deletes files in Microsoft 365.
                </p>

                {!cloud.configured && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                        <p className="font-medium">Microsoft 365 credentials are not configured on this server yet.</p>
                        <p className="mt-1">Ask the person who looks after the system to add the Microsoft app details. When they do, register this callback URL and grant read-only Microsoft Graph permissions:</p>
                        <p className="mt-2 font-mono text-xs break-all">{cloud.callback_url}</p>
                        <p className="mt-1 text-xs">Required permissions: {cloud.scopes.join(', ')}. Also keep User.Read and offline_access.</p>
                    </div>
                )}

                {cloud.configured && !connected && (
                    <Button type="button" onClick={() => { window.location.href = '/integrations/microsoft/cloud/connect'; }}>
                        Connect Microsoft 365
                    </Button>
                )}

                {connected && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border/60 p-3">
                        <div>
                            <p className="text-sm font-medium">Connected as {cloud.connection?.email_address ?? cloud.connection?.display_name ?? 'Microsoft 365'}</p>
                            {cloud.connection?.connected_at && (
                                <p className="text-xs text-muted-foreground">Connected on {cloud.connection.connected_at}</p>
                            )}
                        </div>
                        <Button type="button" variant="outline" onClick={() => router.delete('/integrations/microsoft/cloud/disconnect')}>
                            Disconnect
                        </Button>
                    </div>
                )}

                {connected && (
                    <>
                        <div className="flex gap-2">
                            <Button type="button" variant={source === 'onedrive' ? 'default' : 'outline'} onClick={() => setSource('onedrive')}>My Drive</Button>
                            <Button type="button" variant={source === 'sharepoint' ? 'default' : 'outline'} onClick={() => setSource('sharepoint')}>SharePoint</Button>
                        </div>

                        {browse && (
                            <div className="space-y-3">
                                <p className="text-xs text-muted-foreground">
                                    {browse.breadcrumbs.map((crumb) => crumb.name).join(' › ')}
                                </p>
                                <div className="overflow-x-auto rounded-xl border border-border/60">
                                    <table className="w-full text-sm">
                                        <thead className="bg-muted/30 text-left text-xs uppercase tracking-wide text-muted-foreground">
                                            <tr>
                                                <th className="px-3 py-2"> </th>
                                                <th className="px-3 py-2">Name</th>
                                                <th className="px-3 py-2">Size</th>
                                                <th className="px-3 py-2">Modified</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {browse.items.map((item) => (
                                                <tr key={item.id} className="border-t border-border/50">
                                                    <td className="px-3 py-2">
                                                        {item.kind === 'file' || item.kind === 'folder' ? (
                                                            <input
                                                                type="checkbox"
                                                                checked={selected.includes(item.id)}
                                                                onChange={(event) => setSelected((current) => event.target.checked ? [...current, item.id] : current.filter((id) => id !== item.id))}
                                                            />
                                                        ) : null}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {item.kind === 'file' ? item.name : (
                                                            <button type="button" className="font-medium text-primary hover:underline" onClick={() => openItem(item)}>
                                                                {item.name}
                                                            </button>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">{item.size_display ?? '—'}</td>
                                                    <td className="px-3 py-2 text-muted-foreground">{item.modified_at ?? '—'}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                <Button type="button" onClick={() => void runPreview()} disabled={busy}>
                                    Preview import
                                </Button>
                            </div>
                        )}
                    </>
                )}

                {preview && (
                    <div className="space-y-3">
                        <p className="text-sm font-semibold">Preview before import</p>
                        <div className="overflow-x-auto rounded-xl border border-border/60">
                            <table className="w-full text-sm">
                                <thead className="bg-muted/30 text-left text-xs uppercase tracking-wide text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2">File</th>
                                        <th className="px-3 py-2">Matter</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2">Skip</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {preview.map((row, index) => (
                                        <tr key={row.id} className="border-t border-border/50">
                                            <td className="px-3 py-2">
                                                <p className="font-medium">{row.name}</p>
                                                <p className="text-xs text-muted-foreground">{row.size_display}{row.modified_at ? ` · ${row.modified_at}` : ''}</p>
                                            </td>
                                            <td className="px-3 py-2">
                                                <select
                                                    className="h-9 w-full rounded-lg border border-input bg-card px-2 text-sm"
                                                    value={row.matter_id ?? ''}
                                                    onChange={(event) => setPreview((current) => current?.map((item, i) => i === index ? { ...item, matter_id: event.target.value || null } : item) ?? null)}
                                                >
                                                    <option value="">Choose a matter</option>
                                                    {matters.map((matter) => (
                                                        <option key={matter.id} value={matter.id}>
                                                            {matter.matter_number ? `${matter.matter_number} · ` : ''}{matter.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </td>
                                            <td className="px-3 py-2">
                                                <span className={cn('text-xs font-medium', row.status === 'ready' ? 'text-emerald-700' : 'text-amber-800')}>
                                                    {row.reason ?? 'Ready to import'}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2">
                                                <input
                                                    type="checkbox"
                                                    checked={row.skip}
                                                    onChange={(event) => setPreview((current) => current?.map((item, i) => i === index ? { ...item, skip: event.target.checked } : item) ?? null)}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Button type="button" onClick={() => void confirmImport()} disabled={busy}>
                            Confirm import
                        </Button>
                    </div>
                )}

                {error && <p className="text-sm text-destructive">{error}</p>}
                {result && <p className="text-sm text-emerald-700">{result}</p>}
                {busy && <p className="text-xs text-muted-foreground">Working…</p>}
            </CardContent>
        </Card>
    );
}
