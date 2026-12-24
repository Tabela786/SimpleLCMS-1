import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Download, FileText, Send, Upload } from 'lucide-react';
import { formatDateTime } from '@/lib/utils';

export interface MatterLetterChaser {
    pending: boolean;
    status_label: string;
    prepared_at: string | null;
    sent_at: string | null;
    sent_by: string | null;
    prepared_count: number;
    sent_count: number;
    max: number;
    download_url: string | null;
}

export interface MatterLetterRow {
    id: string;
    kind: string;
    kind_label: string;
    status: 'draft' | 'sent' | 'posted' | 'signed' | string;
    status_label: string;
    used_sample_template: boolean;
    missing_fields: string[];
    client_email: string | null;
    client_name: string | null;
    party_details?: {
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
    } | null;
    from_email: string | null;
    can_act: boolean;
    sent_at: string | null;
    sent_by: string | null;
    sent_to: string | null;
    posted_at: string | null;
    posted_by: string | null;
    signed_at: string | null;
    signed_by: string | null;
    has_signed_copy: boolean;
    chaser: MatterLetterChaser | null;
}

interface Props {
    matterId: string;
    letters: MatterLetterRow[];
    canRaiseDraftInvoice?: boolean;
}

type ConfirmKind = 'send' | 'posted' | 'chaser' | 'discard';

const LETTER_LABELS: Record<string, string> = {
    client_care: 'Client care letter',
    authority: 'Letter of authority',
    closing: 'Closing letter',
};

function letterLabel(letter: MatterLetterRow): string {
    return LETTER_LABELS[letter.kind] ?? letter.kind_label;
}

export default function LettersToSend({ matterId, letters, canRaiseDraftInvoice = false }: Props) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<{ letter: MatterLetterRow; kind: ConfirmKind } | null>(null);
    const [preview, setPreview] = useState<{ title: string; text: string; details?: MatterLetterRow['party_details'] } | null>(null);
    const replaceRef = useRef<HTMLInputElement>(null);
    const signedRef = useRef<HTMLInputElement>(null);
    const chaserRef = useRef<HTMLInputElement>(null);
    const targetId = useRef<string | null>(null);

    function post(url: string, data: { confirmed?: boolean; file?: File } = {}, key: string) {
        setBusy(key);
        router.post(url, data, {
            preserveScroll: true,
            forceFormData: data.file instanceof File,
            onFinish: () => setBusy(null),
        });
    }

    function openPreview(letter: MatterLetterRow) {
        setBusy(`preview-${letter.id}`);
        fetch(`/matters/${matterId}/letters/${letter.id}/preview`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(async (res) => {
                if (!res.ok) {
                    setPreview({ title: letterLabel(letter), text: 'The letter could not be opened.' });
                    return;
                }
                const body = await res.json();
                setPreview({
                    title: letterLabel(letter),
                    text: body.text || 'This letter has no text to show. Download the Word file to read it.',
                    details: body.party_details || letter.party_details,
                });
            })
            .catch(() => setPreview({ title: letterLabel(letter), text: 'The letter could not be opened.' }))
            .finally(() => setBusy(null));
    }

    function onFile(kind: 'replace' | 'signed' | 'chaser', file: File | undefined) {
        const id = targetId.current;
        if (!file || !id) return;
        const url = kind === 'replace'
            ? `/matters/${matterId}/letters/${id}/replace`
            : kind === 'signed'
                ? `/matters/${matterId}/letters/${id}/signed`
                : `/matters/${matterId}/letters/${id}/chaser/replace`;
        post(url, { file }, `${kind}-${id}`);
    }

    function runConfirm() {
        if (!confirm) return;
        const { letter, kind } = confirm;
        setConfirm(null);
        if (kind === 'send') {
            post(`/matters/${matterId}/letters/${letter.id}/send`, { confirmed: true }, `send-${letter.id}`);
        } else if (kind === 'posted') {
            post(`/matters/${matterId}/letters/${letter.id}/posted`, {}, `posted-${letter.id}`);
        } else if (kind === 'discard') {
            setBusy(`discard-${letter.id}`);
            router.delete(`/matters/${matterId}/letters/${letter.id}`, {
                preserveScroll: true,
                onFinish: () => setBusy(null),
            });
        } else {
            post(`/matters/${matterId}/letters/${letter.id}/chaser/send`, { confirmed: true }, `chaser-send-${letter.id}`);
        }
    }

    const confirmCopy = (() => {
        if (!confirm) return { title: '', body: '' };
        const who = confirm.letter.client_name || 'the client';
        const email = confirm.letter.client_email;
        if (confirm.kind === 'posted') {
            return {
                title: 'Mark this letter as posted?',
                body: 'This records that you are posting the letter. No email will be sent.',
            };
        }
        if (confirm.kind === 'discard') {
            return {
                title: 'Discard this draft?',
                body: `The ${letterLabel(confirm.letter).toLowerCase()} draft will be removed. Sent letters cannot be discarded.`,
            };
        }
        if (confirm.kind === 'chaser') {
            return {
                title: 'Send this chaser?',
                body: email
                    ? `The chaser will be emailed to ${who} at ${email}, from ${confirm.letter.from_email}. Nothing is sent until you confirm.`
                    : 'This client has no email address, so the chaser cannot be emailed.',
            };
        }
        const missing = confirm.letter.missing_fields.length
            ? ` Some details are still blank: ${confirm.letter.missing_fields.join(', ')}.`
            : '';
        const sample = confirm.letter.used_sample_template
            ? ' This letter uses the system\'s sample wording, not your firm\'s own template. Upload your template in Settings → Letter templates before sending to clients.'
            : '';
        return {
            title: `Send this ${letterLabel(confirm.letter).toLowerCase()}?`,
            body: email
                ? `It will be emailed to ${who} at ${email}, from ${confirm.letter.from_email}.${missing}${sample} Nothing is sent until you confirm.`
                : `This client has no email address. Download the letter and post it instead.${missing}${sample}`,
        };
    })();

    const sentOpeningLetter = letters.find((letter) =>
        (letter.kind === 'client_care' || letter.kind === 'authority')
        && ['sent', 'posted', 'signed'].includes(letter.status)
    );

    const draftCount = letters.filter((letter) => letter.status === 'draft').length;

    return (
        <Card className="surface-card">
            <CardHeader className="flex flex-row items-center justify-between gap-3 pb-3">
                <CardTitle className="text-base tracking-tight flex items-center gap-2">
                    <FileText className="h-4 w-4" /> Letters to send
                    <Badge variant={draftCount > 0 ? 'warning' : 'secondary'}>
                        {draftCount > 0 ? `${draftCount} draft${draftCount === 1 ? '' : 's'}` : `${letters.length} letter${letters.length === 1 ? '' : 's'}`}
                    </Badge>
                </CardTitle>
                <Button type="button" size="sm" variant="outline" onClick={() => setOpen((value) => !value)}>
                    {open ? 'Hide' : 'Show more'}
                </Button>
            </CardHeader>
            {open && (
            <CardContent className="p-0">
                {canRaiseDraftInvoice && sentOpeningLetter && (
                    <div className="mx-5 mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border/60 bg-muted/20 px-3 py-2">
                        <p className="text-sm text-foreground">
                            {letterLabel(sentOpeningLetter)} is {sentOpeningLetter.status === 'posted' ? 'marked as posted' : 'sent'}. You can prepare a draft invoice for this matter. Nothing is numbered or sent until it is approved.
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={busy !== null}
                            onClick={() => post(`/matters/${matterId}/letters/${sentOpeningLetter.id}/draft-invoice`, {}, `draft-${sentOpeningLetter.id}`)}
                        >
                            Create draft invoice
                        </Button>
                    </div>
                )}
                <div className="divide-y divide-border/60">
                    {letters.map((letter) => {
                        const draft = letter.status === 'draft';
                        return (
                            <div key={letter.id} className="px-5 py-3 space-y-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-medium text-foreground">{letterLabel(letter)}</p>
                                    <Badge variant={letter.status === 'signed' ? 'success' : letter.status === 'draft' ? 'warning' : 'info'}>
                                        {letter.status_label}
                                    </Badge>
                                    {letter.used_sample_template && draft && (
                                        <Badge variant="outline">Sample template</Badge>
                                    )}
                                </div>
                                {letter.used_sample_template && draft && (
                                    <p className="text-xs text-amber-800">
                                        This letter uses the system&apos;s sample wording, not your firm&apos;s own template. Upload your template in Settings → Letter templates before sending to clients.
                                    </p>
                                )}
                                {letter.sent_at && (
                                    <p className="text-xs text-muted-foreground">
                                        Sent{letter.sent_by ? ` by ${letter.sent_by}` : ''} on {formatDateTime(letter.sent_at)}
                                        {letter.sent_to ? ` to ${letter.sent_to}` : ''}
                                    </p>
                                )}
                                {letter.posted_at && (
                                    <p className="text-xs text-muted-foreground">
                                        Posted{letter.posted_by ? ` by ${letter.posted_by}` : ''} on {formatDateTime(letter.posted_at)}
                                    </p>
                                )}
                                {letter.signed_at && (
                                    <p className="text-xs text-muted-foreground">
                                        Signed copy received{letter.signed_by ? `, recorded by ${letter.signed_by}` : ''} on {formatDateTime(letter.signed_at)}
                                    </p>
                                )}
                                {draft && letter.missing_fields.length > 0 && (
                                    <p className="text-xs text-muted-foreground">
                                        Still blank: {letter.missing_fields.join(', ')}. Check these before you send.
                                    </p>
                                )}
                                {letter.party_details && (
                                    <div className="rounded-lg border border-border/60 bg-muted/20 px-3 py-2 text-xs text-muted-foreground space-y-0.5">
                                        <p><span className="font-medium text-foreground">Client:</span> {letter.party_details.client_name || '—'}{letter.party_details.client_reference ? ` · ${letter.party_details.client_reference}` : ''}</p>
                                        <p><span className="font-medium text-foreground">Address:</span> {letter.party_details.client_address || '—'}</p>
                                        <p><span className="font-medium text-foreground">Email:</span> {letter.party_details.client_email || '—'}</p>
                                        <p><span className="font-medium text-foreground">Phone:</span> {letter.party_details.client_phone || '—'}</p>
                                        <p><span className="font-medium text-foreground">Matter:</span> {letter.party_details.matter_name || '—'} · {letter.party_details.matter_reference || '—'}</p>
                                        <p><span className="font-medium text-foreground">Practice area:</span> {letter.party_details.practice_area || '—'}</p>
                                        <p><span className="font-medium text-foreground">Fee earner:</span> {letter.party_details.fee_earner_name || '—'}</p>
                                        <p><span className="font-medium text-foreground">Date:</span> {letter.party_details.date || '—'}</p>
                                        {letter.party_details.client_email ? (
                                            <p><span className="font-medium text-foreground">To:</span> {letter.party_details.client_email}</p>
                                        ) : null}
                                    </div>
                                )}
                                {draft && !letter.client_email && (
                                    <p className="text-xs text-amber-800">
                                        No email address is recorded for this client. Download the letter to post, then mark it as posted.
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => openPreview(letter)}>
                                        Preview
                                    </Button>
                                    <Button type="button" size="sm" variant="outline" asChild>
                                        <a href={`/matters/${matterId}/letters/${letter.id}/download`}>
                                            <Download className="h-3.5 w-3.5 mr-1" /> Download
                                        </a>
                                    </Button>
                                    {letter.can_act && draft && (
                                        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => { targetId.current = letter.id; replaceRef.current?.click(); }}>
                                            <Upload className="h-3.5 w-3.5 mr-1" /> Upload corrected version
                                        </Button>
                                    )}
                                    {letter.can_act && draft && letter.client_email && (
                                        <Button type="button" size="sm" disabled={busy !== null} onClick={() => setConfirm({ letter, kind: 'send' })}>
                                            <Send className="h-3.5 w-3.5 mr-1" /> Send
                                        </Button>
                                    )}
                                    {letter.can_act && draft && (
                                        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => setConfirm({ letter, kind: 'posted' })}>
                                            Mark as posted
                                        </Button>
                                    )}
                                    {letter.can_act && draft && (
                                        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => setConfirm({ letter, kind: 'discard' })}>
                                            Discard draft
                                        </Button>
                                    )}
                                    {letter.can_act && letter.status !== 'signed' && (
                                        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => { targetId.current = letter.id; signedRef.current?.click(); }}>
                                            <Upload className="h-3.5 w-3.5 mr-1" /> Upload signed copy
                                        </Button>
                                    )}
                                    {letter.has_signed_copy && (
                                        <Button type="button" size="sm" variant="outline" asChild>
                                            <a href={`/matters/${matterId}/letters/${letter.id}/signed`}>
                                                <Download className="h-3.5 w-3.5 mr-1" /> Signed copy
                                            </a>
                                        </Button>
                                    )}
                                    {canRaiseDraftInvoice && (letter.kind === 'client_care' || letter.kind === 'authority') && ['sent', 'posted', 'signed'].includes(letter.status) && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={busy !== null}
                                            onClick={() => post(`/matters/${matterId}/letters/${letter.id}/draft-invoice`, {}, `draft-${letter.id}`)}
                                        >
                                            Create draft invoice
                                        </Button>
                                    )}
                                </div>
                                {letter.chaser && (
                                    <div className="rounded-xl border border-border/60 px-3 py-2 space-y-2">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <p className="text-sm font-medium">Chaser</p>
                                            <Badge variant={letter.chaser.pending ? 'warning' : 'info'}>{letter.chaser.status_label}</Badge>
                                        </div>
                                        {letter.chaser.pending && (
                                            <p className="text-xs text-muted-foreground">
                                                Prepared{letter.chaser.prepared_at ? ` on ${formatDateTime(letter.chaser.prepared_at)}` : ''}. It has not been sent.
                                            </p>
                                        )}
                                        {letter.chaser.sent_at && (
                                            <p className="text-xs text-muted-foreground">
                                                Chaser sent{letter.chaser.sent_by ? ` by ${letter.chaser.sent_by}` : ''} on {formatDateTime(letter.chaser.sent_at)}
                                                {letter.chaser.sent_count > 1 ? ` (${letter.chaser.sent_count} of ${letter.chaser.max})` : ''}
                                            </p>
                                        )}
                                        <div className="flex flex-wrap gap-2">
                                            {letter.chaser.download_url && (
                                                <Button type="button" size="sm" variant="outline" asChild>
                                                    <a href={letter.chaser.download_url}>
                                                        <Download className="h-3.5 w-3.5 mr-1" /> Download chaser
                                                    </a>
                                                </Button>
                                            )}
                                            {letter.can_act && letter.chaser.pending && (
                                                <>
                                                    <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={() => { targetId.current = letter.id; chaserRef.current?.click(); }}>
                                                        <Upload className="h-3.5 w-3.5 mr-1" /> Upload corrected chaser
                                                    </Button>
                                                    <Button type="button" size="sm" disabled={busy !== null || !letter.client_email} onClick={() => setConfirm({ letter, kind: 'chaser' })}>
                                                        <Send className="h-3.5 w-3.5 mr-1" /> Send chaser
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
                <p className="px-5 py-3 text-xs text-muted-foreground border-t border-border/60">
                    Nothing is emailed until you click Send. Electronic signing is a later step. For now, ask the client to sign and return a copy, then upload it here. Letters are Word files; PDF copies are a later step.
                </p>
            </CardContent>
            )}

            <input ref={replaceRef} type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" className="hidden" onChange={(e) => { onFile('replace', e.target.files?.[0]); e.target.value = ''; }} />
            <input ref={signedRef} type="file" accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff,.doc,.docx" className="hidden" onChange={(e) => { onFile('signed', e.target.files?.[0]); e.target.value = ''; }} />
            <input ref={chaserRef} type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" className="hidden" onChange={(e) => { onFile('chaser', e.target.files?.[0]); e.target.value = ''; }} />

            <Dialog open={confirm !== null} onOpenChange={(open) => { if (!open) setConfirm(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{confirmCopy.title}</DialogTitle>
                        <DialogDescription>{confirmCopy.body}</DialogDescription>
                    </DialogHeader>
                    {confirm?.letter.party_details && (
                        <div className="rounded-lg border border-border/60 bg-muted/20 px-3 py-2 text-xs text-muted-foreground space-y-0.5">
                            <p>Client: {confirm.letter.party_details.client_name || '—'}{confirm.letter.party_details.client_reference ? ` · ${confirm.letter.party_details.client_reference}` : ''}</p>
                            <p>Matter: {confirm.letter.party_details.matter_name || '—'} · {confirm.letter.party_details.matter_reference || '—'}</p>
                            <p>To: {confirm.letter.client_email || 'No email address saved'}</p>
                            {!confirm.letter.client_email && (
                                <p className="text-amber-800">This client has no email address saved. The letter cannot be emailed until one is added.</p>
                            )}
                        </div>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setConfirm(null)}>Cancel</Button>
                        <Button type="button" onClick={runConfirm} disabled={confirm?.kind === 'send' || confirm?.kind === 'chaser' ? !confirm?.letter.client_email : false}>
                            {confirm?.kind === 'posted' ? 'Mark as posted' : confirm?.kind === 'discard' ? 'Discard draft' : 'Send'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={preview !== null} onOpenChange={(open) => { if (!open) setPreview(null); }}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{preview?.title}</DialogTitle>
                        <DialogDescription>
                            This is the wording. Download the Word file to see your firm’s layout.
                        </DialogDescription>
                    </DialogHeader>
                    {preview?.details && (
                        <div className="rounded-lg border border-border/60 bg-muted/20 px-3 py-2 text-xs text-muted-foreground space-y-0.5">
                            <p>Client: {preview.details.client_name || '—'}{preview.details.client_reference ? ` · ${preview.details.client_reference}` : ''}</p>
                            <p>Address: {preview.details.client_address || '—'}</p>
                            <p>Email: {preview.details.client_email || '—'}</p>
                            <p>Phone: {preview.details.client_phone || '—'}</p>
                            <p>Matter: {preview.details.matter_name || '—'} · {preview.details.matter_reference || '—'}</p>
                            <p>Practice area: {preview.details.practice_area || '—'}</p>
                            <p>Fee earner: {preview.details.fee_earner_name || '—'}</p>
                            <p>Date: {preview.details.date || '—'}</p>
                        </div>
                    )}
                    <p className="max-h-80 overflow-y-auto whitespace-pre-wrap text-sm text-foreground">{preview?.text}</p>
                </DialogContent>
            </Dialog>
        </Card>
    );
}
