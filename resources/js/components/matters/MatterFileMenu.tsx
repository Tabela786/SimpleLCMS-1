import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { ChevronDown, ClipboardList } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Textarea } from '@/components/ui/textarea';
import { formatDmy } from '@/lib/utils';

export interface HandoverNote {
    id: string;
    body: string;
    status: 'pending' | 'read';
    read_at: string | null;
    created_at: string;
    from_user_id: string | null;
    to_user_id: string | null;
    from_user?: { id: string; full_name: string } | null;
    to_user?: { id: string; full_name: string } | null;
}

export interface FileReviewRow {
    id: string;
    reviewed_on: string;
    rating: 'red' | 'amber' | 'green';
    comments: string;
    reviewer?: { id: string; full_name: string } | null;
    actions?: { id: string; description: string; task_id: string | null }[];
}

export interface ClosureRecord {
    id: string;
    closed_at: string;
    retention_until: string;
    final_bill_settled: boolean;
    documents_filed: boolean;
    closed_by?: { id: string; full_name: string } | null;
}

export interface ClosureDefaults {
    retention_until: string;
    retention_years: number;
    client_money_nil: boolean;
    client_money_balance: string | null;
}

const RATING_LABEL: Record<string, string> = { red: 'Red', amber: 'Amber', green: 'Green' };

export function ClosureChecklistFields({
    bill, docs, retention, clientMoneyNil, clientMoneyBalance, retentionYears,
    onBill, onDocs, onRetention,
}: {
    bill: boolean;
    docs: boolean;
    retention: string;
    clientMoneyNil: boolean;
    clientMoneyBalance: string | null;
    retentionYears: number;
    onBill: (v: boolean) => void;
    onDocs: (v: boolean) => void;
    onRetention: (v: string) => void;
}) {
    return (
        <div className="space-y-3">
            <p className={`text-sm ${clientMoneyNil ? 'text-emerald-700' : 'text-destructive'}`}>
                {clientMoneyNil
                    ? 'Client money is nil.'
                    : clientMoneyBalance
                        ? `Client money is not nil (£${Number(clientMoneyBalance).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}). Clear the client ledger before closing.`
                        : 'Client money is not nil. Someone with finance access must clear the client ledger before this file can be closed.'}
            </p>
            <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-0.5 h-4 w-4" checked={bill} onChange={(e) => onBill(e.target.checked)} />
                <span>Final bill has been issued and paid, or written off</span>
            </label>
            <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-0.5 h-4 w-4" checked={docs} onChange={(e) => onDocs(e.target.checked)} />
                <span>Documents have been filed</span>
            </label>
            <div className="space-y-1">
                <Label htmlFor="retention_until">Destruction date</Label>
                <Input id="retention_until" type="date" value={retention} onChange={(e) => onRetention(e.target.value)} />
                <p className="text-xs text-muted-foreground">Starts at {retentionYears} years, the period set for the firm. Shown to staff as dd.mm.yyyy.</p>
            </div>
        </div>
    );
}

export function UnreadHandoverBanner({ handovers, userId, onOpen }: { handovers: HandoverNote[]; userId?: string; onOpen: () => void }) {
    const pending = handovers.filter((h) => h.status === 'pending' && h.to_user_id === userId);
    if (pending.length === 0) return null;
    const note = pending[0];
    return (
        <div className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
            <span>
                Handover note from {note.from_user?.full_name ?? 'the previous fee earner'} is waiting for you to read it.
            </span>
            <Button size="sm" variant="outline" type="button" onClick={onOpen}>
                Read it
            </Button>
        </div>
    );
}

export default function MatterFileMenu({
    matterId, matterNumber, isClosed, canEdit, canSupervise, isFirmAdmin, userId,
    handovers, reviews, closureDefaults, onCloseFile, onReopen, bindOpenHandover,
}: {
    matterId: string;
    matterNumber: string;
    isClosed: boolean;
    canEdit: boolean;
    canSupervise: boolean;
    isFirmAdmin: boolean;
    userId?: string;
    handovers: HandoverNote[];
    reviews: FileReviewRow[];
    closureDefaults: ClosureDefaults;
    onCloseFile: () => void;
    onReopen: () => void;
    bindOpenHandover?: (open: () => void) => void;
}) {
    const [open, setOpen] = useState(false);
    const [handoverOpen, setHandoverOpen] = useState(false);
    const [reviewOpen, setReviewOpen] = useState(false);
    const pendingForMe = handovers.find((h) => h.status === 'pending' && h.to_user_id === userId);
    const current = pendingForMe ?? handovers[0] ?? null;
    const [body, setBody] = useState(current?.body ?? '');
    const [saving, setSaving] = useState(false);
    const [reviewedOn, setReviewedOn] = useState(() => new Date().toISOString().slice(0, 10));
    const [rating, setRating] = useState<'red' | 'amber' | 'green'>('green');
    const [comments, setComments] = useState('');
    const [actions, setActions] = useState<{ text: string; make_task: boolean }[]>([{ text: '', make_task: false }]);

    const canEditNote = !!current && (isFirmAdmin || current.to_user_id === userId) && (!isClosed || isFirmAdmin);
    const canMarkRead = !!current && (isFirmAdmin || current.to_user_id === userId);

    function openHandover() {
        setBody((pendingForMe ?? handovers[0])?.body ?? '');
        setHandoverOpen(true);
        setOpen(false);
    }

    useEffect(() => {
        bindOpenHandover?.(openHandover);
    });

    function saveHandover(markRead: boolean) {
        if (!current) return;
        setSaving(true);
        const url = markRead
            ? `/matters/${matterId}/handovers/${current.id}/read`
            : `/matters/${matterId}/handovers/${current.id}`;
        const method = markRead ? 'post' : 'put';
        router[method](url, { body }, {
            preserveScroll: true,
            onSuccess: () => setHandoverOpen(false),
            onFinish: () => setSaving(false),
        });
    }

    function saveReview() {
        setSaving(true);
        router.post(`/matters/${matterId}/reviews`, {
            reviewed_on: reviewedOn,
            rating,
            comments,
            actions: actions.filter((a) => a.text.trim() !== ''),
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setReviewOpen(false);
                setComments('');
                setActions([{ text: '', make_task: false }]);
            },
            onFinish: () => setSaving(false),
        });
    }

    return (
        <>
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <Button size="sm" variant="outline" type="button">
                        <ClipboardList className="h-4 w-4 mr-1" />
                        File
                        <ChevronDown className="h-3.5 w-3.5 ml-1" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" className="w-56 p-1">
                    {handovers.length > 0 && (
                        <button type="button" className="flex w-full rounded-md px-3 py-2 text-left text-sm hover:bg-muted" onClick={openHandover}>
                            Handover note{pendingForMe ? ' (unread)' : ''}
                        </button>
                    )}
                    {canEdit && !isClosed && (
                        <button type="button" className="flex w-full rounded-md px-3 py-2 text-left text-sm hover:bg-muted" onClick={() => { setOpen(false); onCloseFile(); }}>
                            Close file
                        </button>
                    )}
                    {isClosed && isFirmAdmin && (
                        <button type="button" className="flex w-full rounded-md px-3 py-2 text-left text-sm hover:bg-muted" onClick={() => { setOpen(false); onReopen(); }}>
                            Reopen file
                        </button>
                    )}
                    {(canSupervise || reviews.length > 0) && (
                        <button type="button" className="flex w-full rounded-md px-3 py-2 text-left text-sm hover:bg-muted" onClick={() => { setOpen(false); setReviewOpen(true); }}>
                            {canSupervise ? 'File review' : 'Review history'}
                        </button>
                    )}
                    <a className="flex w-full rounded-md px-3 py-2 text-left text-sm hover:bg-muted" href={`/matters/${matterId}/summary`} target="_blank" rel="noreferrer">
                        One-page summary
                    </a>
                </PopoverContent>
            </Popover>

            <Dialog open={handoverOpen} onOpenChange={setHandoverOpen}>
                <DialogContent className="max-w-lg max-h-[85vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Handover note</DialogTitle>
                        <DialogDescription>
                            {matterNumber}
                            {current?.from_user ? ` · from ${current.from_user.full_name}` : ''}
                            {current?.status === 'read' && current.read_at ? ` · read ${formatDmy(current.read_at)}` : ' · not yet read'}
                        </DialogDescription>
                    </DialogHeader>
                    <Textarea value={body} onChange={(e) => setBody(e.target.value)} rows={14} readOnly={!canEditNote} className="text-sm" />
                    {handovers.length > 1 && (
                        <details className="text-sm">
                            <summary className="cursor-pointer text-muted-foreground">Earlier handover notes</summary>
                            <div className="mt-2 space-y-3">
                                {handovers.filter((h) => h.id !== current?.id).map((h) => (
                                    <div key={h.id} className="rounded-md border p-2">
                                        <p className="text-xs text-muted-foreground">{formatDmy(h.created_at)} · {h.from_user?.full_name ?? 'Previous fee earner'} to {h.to_user?.full_name ?? 'new fee earner'} · {h.status === 'read' ? 'Read' : 'Not read'}</p>
                                        <p className="mt-1 whitespace-pre-wrap">{h.body}</p>
                                    </div>
                                ))}
                            </div>
                        </details>
                    )}
                    <DialogFooter className="gap-2">
                        <Button variant="outline" type="button" onClick={() => setHandoverOpen(false)}>Close</Button>
                        {canEditNote && (
                            <Button type="button" variant="outline" disabled={saving} onClick={() => saveHandover(false)}>
                                {saving ? 'Saving…' : 'Save'}
                            </Button>
                        )}
                        {canMarkRead && current?.status !== 'read' && (
                            <Button type="button" disabled={saving} onClick={() => saveHandover(true)}>
                                {saving ? 'Saving…' : 'Mark as read'}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={reviewOpen} onOpenChange={setReviewOpen}>
                <DialogContent className="max-w-lg max-h-[85vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>File review</DialogTitle>
                        <DialogDescription>{matterNumber}</DialogDescription>
                    </DialogHeader>
                    {canSupervise && (
                        <div className="space-y-3">
                            <div className="grid grid-cols-2 gap-3">
                                <div className="space-y-1">
                                    <Label htmlFor="reviewed_on">Date of review</Label>
                                    <Input id="reviewed_on" type="date" value={reviewedOn} onChange={(e) => setReviewedOn(e.target.value)} />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="rating">Rating</Label>
                                    <select id="rating" className="flex h-10 w-full rounded-md border border-input bg-background px-3 text-sm" value={rating} onChange={(e) => setRating(e.target.value as 'red' | 'amber' | 'green')}>
                                        <option value="green">Green</option>
                                        <option value="amber">Amber</option>
                                        <option value="red">Red</option>
                                    </select>
                                </div>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="review_comments">Comments</Label>
                                <Textarea id="review_comments" value={comments} onChange={(e) => setComments(e.target.value)} rows={4} />
                            </div>
                            <div className="space-y-2">
                                <Label>Follow-up actions</Label>
                                {actions.map((action, index) => (
                                    <div key={index} className="space-y-1">
                                        <Input value={action.text} placeholder="What needs doing" onChange={(e) => setActions((rows) => rows.map((row, i) => i === index ? { ...row, text: e.target.value } : row))} />
                                        <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                            <input type="checkbox" className="h-3.5 w-3.5" checked={action.make_task} onChange={(e) => setActions((rows) => rows.map((row, i) => i === index ? { ...row, make_task: e.target.checked } : row))} />
                                            Also add this as a task for the fee earner
                                        </label>
                                    </div>
                                ))}
                                <Button type="button" variant="outline" size="sm" onClick={() => setActions((rows) => [...rows, { text: '', make_task: false }])}>Add action</Button>
                            </div>
                            <Button type="button" disabled={saving || comments.trim().length < 3} onClick={saveReview}>
                                {saving ? 'Saving…' : 'Record review'}
                            </Button>
                        </div>
                    )}
                    <div className="space-y-2">
                        <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">History</p>
                        {reviews.length === 0 && <p className="text-sm text-muted-foreground">No reviews yet.</p>}
                        {reviews.map((review) => (
                            <div key={review.id} className="rounded-md border p-2 text-sm">
                                <p className="text-xs text-muted-foreground">{formatDmy(review.reviewed_on)} · {review.reviewer?.full_name ?? 'Supervisor'} · {RATING_LABEL[review.rating] ?? review.rating}</p>
                                <p className="mt-1 whitespace-pre-wrap">{review.comments}</p>
                                {(review.actions ?? []).length > 0 && (
                                    <ul className="mt-1 list-disc pl-4 text-xs">
                                        {review.actions!.map((action) => (
                                            <li key={action.id}>{action.description}{action.task_id ? ' (task added)' : ''}</li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ))}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
