import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Mail, Paperclip } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

export interface MatterEmailRow {
    id: string;
    direction: 'outbound' | 'inbound' | string;
    from_name?: string | null;
    from_email?: string | null;
    to_recipients: string[];
    subject?: string | null;
    body_preview?: string | null;
    has_attachments: boolean;
    attachment_count: number;
    sent_or_received_at?: string | null;
    external_message_id?: string | null;
}

interface SearchHit {
    id: string;
    subject: string;
    preview: string;
    from: string;
    from_name: string;
    has_attachments: boolean;
    when: string | null;
    already_filed: boolean;
}

export default function MatterEmailsPanel({
    matterId,
    matterNumber,
    clientEmail,
    emails,
    documents,
    connected,
    canSend,
}: {
    matterId: string;
    matterNumber: string;
    clientEmail?: string | null;
    emails: MatterEmailRow[];
    documents: { id: string; name: string }[];
    connected: boolean;
    canSend: boolean;
}) {
    const [composeOpen, setComposeOpen] = useState(false);
    const [fileOpen, setFileOpen] = useState(false);
    const [reader, setReader] = useState<{ subject?: string | null; body_html?: string | null; body_text?: string | null } | null>(null);
    const [to, setTo] = useState(clientEmail ?? '');
    const [cc, setCc] = useState('');
    const [subject, setSubject] = useState(`[Ref: ${matterNumber}] `);
    const [body, setBody] = useState('');
    const [documentIds, setDocumentIds] = useState<string[]>([]);
    const [query, setQuery] = useState('');
    const [hits, setHits] = useState<SearchHit[]>([]);
    const [searchError, setSearchError] = useState<string | null>(null);
    const [saveAttachments, setSaveAttachments] = useState(true);
    const [busy, setBusy] = useState(false);

    const search = (next: string) => {
        setQuery(next);
        setSearchError(null);
        fetch(`/matters/${matterId}/emails/search?q=${encodeURIComponent(next)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(async (response) => {
                const payload = await response.json();
                if (!response.ok) {
                    setSearchError(payload.message || 'Outlook could not be searched.');
                    setHits([]);
                    return;
                }
                setHits(payload.messages || []);
            })
            .catch(() => setSearchError('Outlook could not be searched.'));
    };

    const openReader = (id: string) => {
        fetch(`/matters/${matterId}/emails/${id}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(async (response) => response.ok ? response.json() : null)
            .then((payload) => setReader(payload?.email ?? null));
    };

    return (
        <Card className="surface-card">
            <CardHeader className="flex flex-row items-center justify-between gap-3 pb-3">
                <CardTitle className="text-base tracking-tight flex items-center gap-2">
                    <Mail className="h-4 w-4" /> Emails
                </CardTitle>
                <div className="flex gap-2">
                    <Button type="button" size="sm" variant="outline" onClick={() => { setFileOpen(true); search(clientEmail || matterNumber); }} disabled={!connected}>
                        File from Outlook
                    </Button>
                    <Button type="button" size="sm" onClick={() => setComposeOpen(true)} disabled={!connected || !canSend}>
                        Send email
                    </Button>
                </div>
            </CardHeader>
            <CardContent className="p-0">
                {!connected && (
                    <p className="px-5 py-3 text-sm text-muted-foreground">
                        Connect Microsoft 365 on your <a href="/profile" className="text-primary hover:underline">profile</a> to send and file email.
                    </p>
                )}
                {emails.length === 0 ? (
                    <p className="px-5 py-8 text-center text-sm text-muted-foreground">No emails filed on this matter yet.</p>
                ) : (
                    <div className="divide-y divide-border/40">
                        {emails.map((email) => (
                            <button key={email.id} type="button" onClick={() => openReader(email.id)} className="flex w-full items-start gap-3 px-5 py-2.5 text-left hover:bg-muted/20">
                                <Badge variant={email.direction === 'outbound' ? 'info' : 'secondary'}>
                                    {email.direction === 'outbound' ? 'Sent' : 'Received'}
                                </Badge>
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{email.subject || '(No subject)'}</p>
                                    <p className="truncate text-xs text-muted-foreground">
                                        {email.direction === 'outbound' ? `To ${email.to_recipients.join(', ')}` : `From ${email.from_name || email.from_email || '—'}`}
                                        {email.sent_or_received_at ? ` · ${email.sent_or_received_at}` : ''}
                                    </p>
                                </div>
                                {email.attachment_count > 0 && (
                                    <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                        <Paperclip className="h-3.5 w-3.5" /> {email.attachment_count}
                                    </span>
                                )}
                            </button>
                        ))}
                    </div>
                )}
            </CardContent>

            <Dialog open={composeOpen} onOpenChange={setComposeOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Send email</DialogTitle>
                        <DialogDescription>Review the email, then click Send. Nothing is sent until you do.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <div className="space-y-1">
                            <Label>To</Label>
                            <Input value={to} onChange={(event) => setTo(event.target.value)} placeholder="client@example.com" />
                        </div>
                        <div className="space-y-1">
                            <Label>CC</Label>
                            <Input value={cc} onChange={(event) => setCc(event.target.value)} placeholder="Optional" />
                        </div>
                        <div className="space-y-1">
                            <Label>Subject</Label>
                            <Input value={subject} onChange={(event) => setSubject(event.target.value)} />
                        </div>
                        <div className="space-y-1">
                            <Label>Message</Label>
                            <Textarea value={body} onChange={(event) => setBody(event.target.value)} rows={6} />
                        </div>
                        {documents.length > 0 && (
                            <div className="space-y-1">
                                <Label>Attach matter documents</Label>
                                <div className="max-h-32 space-y-1 overflow-y-auto">
                                    {documents.map((document) => (
                                        <label key={document.id} className="flex items-center gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                checked={documentIds.includes(document.id)}
                                                onChange={(event) => setDocumentIds((current) => event.target.checked ? [...current, document.id] : current.filter((id) => id !== document.id))}
                                            />
                                            <span className="truncate">{document.name}</span>
                                        </label>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setComposeOpen(false)}>Cancel</Button>
                        <Button
                            type="button"
                            disabled={busy || !to.trim() || !body.trim()}
                            onClick={() => {
                                setBusy(true);
                                router.post(`/matters/${matterId}/emails/send`, {
                                    to, cc, subject, body, document_ids: documentIds,
                                }, {
                                    preserveScroll: true,
                                    onFinish: () => setBusy(false),
                                    onSuccess: () => setComposeOpen(false),
                                });
                            }}
                        >
                            Send
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={fileOpen} onOpenChange={setFileOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>File from Outlook</DialogTitle>
                        <DialogDescription>Search your mailbox and file only the emails you choose.</DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-wrap gap-2">
                        {clientEmail && <Button type="button" size="sm" variant="outline" onClick={() => search(clientEmail)}>Client email</Button>}
                        <Button type="button" size="sm" variant="outline" onClick={() => search(matterNumber)}>Matter reference</Button>
                    </div>
                    <Input value={query} onChange={(event) => setQuery(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') search(query); }} placeholder="Search Outlook" />
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={saveAttachments} onChange={(event) => setSaveAttachments(event.target.checked)} />
                        Save attachments to Matter Documents
                    </label>
                    {searchError && <p className="text-sm text-destructive">{searchError}</p>}
                    <div className="max-h-72 space-y-2 overflow-y-auto">
                        {hits.map((hit) => (
                            <div key={hit.id} className="rounded-lg border border-border/60 px-3 py-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-medium">{hit.subject}</p>
                                        <p className="truncate text-xs text-muted-foreground">{hit.from_name || hit.from} · {hit.when}</p>
                                        <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">{hit.preview}</p>
                                    </div>
                                    {hit.already_filed ? (
                                        <Badge variant="secondary">Already filed</Badge>
                                    ) : (
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={() => router.post(`/matters/${matterId}/emails/file`, {
                                                message_id: hit.id,
                                                save_attachments: hit.has_attachments ? saveAttachments : false,
                                            }, { preserveScroll: true, onSuccess: () => setFileOpen(false) })}
                                        >
                                            File to Matter
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </DialogContent>
            </Dialog>

            <Dialog open={reader !== null} onOpenChange={(open) => { if (!open) setReader(null); }}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{reader?.subject || 'Email'}</DialogTitle>
                    </DialogHeader>
                    {reader?.body_html ? (
                        <iframe title="Email" sandbox="" srcDoc={reader.body_html} className="h-80 w-full rounded-lg border border-border/60 bg-white" />
                    ) : (
                        <pre className="max-h-80 overflow-auto whitespace-pre-wrap text-sm">{reader?.body_text || 'This email has no text to show.'}</pre>
                    )}
                </DialogContent>
            </Dialog>
        </Card>
    );
}
