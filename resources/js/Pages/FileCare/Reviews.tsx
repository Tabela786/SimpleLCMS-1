import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableHeaderRow, TableRow } from '@/components/ui/table';
import { formatDmy } from '@/lib/utils';

interface Review {
    id: string;
    reviewed_on: string;
    rating: 'red' | 'amber' | 'green';
    comments: string;
    matter?: { id: string; matter_number: string; name: string } | null;
    reviewer?: { id: string; full_name: string } | null;
}

interface MatterRow {
    id: string;
    matter_number: string;
    name: string;
    status?: string;
    opened_at?: string | null;
    responsible_user?: { id: string; full_name: string } | null;
}

interface Props {
    reviews: Review[];
    neverReviewed: MatterRow[];
    neverReviewedCount: number;
    matters: { id: string; matter_number: string; name: string }[];
}

const RATING: Record<string, string> = { red: 'Red', amber: 'Amber', green: 'Green' };

export default function FileReviews({ reviews, neverReviewed, neverReviewedCount, matters }: Props) {
    const [matterId, setMatterId] = useState(matters[0]?.id ?? '');
    const [reviewedOn, setReviewedOn] = useState(() => new Date().toISOString().slice(0, 10));
    const [rating, setRating] = useState<'red' | 'amber' | 'green'>('green');
    const [comments, setComments] = useState('');
    const [action, setAction] = useState('');
    const [makeTask, setMakeTask] = useState(false);
    const [saving, setSaving] = useState(false);

    function submit(e: React.FormEvent) {
        e.preventDefault();
        if (!matterId) return;
        setSaving(true);
        router.post(`/matters/${matterId}/reviews`, {
            reviewed_on: reviewedOn,
            rating,
            comments,
            actions: action.trim() ? [{ text: action.trim(), make_task: makeTask }] : [],
        }, {
            preserveScroll: true,
            onSuccess: () => { setComments(''); setAction(''); setMakeTask(false); },
            onFinish: () => setSaving(false),
        });
    }

    return (
        <AppLayout title="File reviews">
            <Head title="File reviews" />
            <div className="space-y-4">
                <div>
                    <h1 className="text-xl font-semibold text-foreground">File reviews</h1>
                    <p className="text-sm text-muted-foreground">Supervision notes on the firm’s files, and files that have never been reviewed.</p>
                </div>

                <Card>
                    <CardHeader><CardTitle className="text-base">Record a review</CardTitle></CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="space-y-3">
                            <div className="grid gap-3 md:grid-cols-3">
                                <div className="space-y-1 md:col-span-1">
                                    <Label htmlFor="matter_id">Matter</Label>
                                    <select id="matter_id" className="flex h-10 w-full rounded-md border border-input bg-background px-3 text-sm" value={matterId} onChange={(e) => setMatterId(e.target.value)} required>
                                        {matters.length === 0 && <option value="">No open matters</option>}
                                        {matters.map((matter) => <option key={matter.id} value={matter.id}>{matter.matter_number} — {matter.name}</option>)}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="reviewed_on">Date</Label>
                                    <Input id="reviewed_on" type="date" value={reviewedOn} onChange={(e) => setReviewedOn(e.target.value)} required />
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
                                <Label htmlFor="comments">Comments</Label>
                                <Textarea id="comments" value={comments} onChange={(e) => setComments(e.target.value)} rows={3} required />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="action">Follow-up action (optional)</Label>
                                <Input id="action" value={action} onChange={(e) => setAction(e.target.value)} placeholder="What needs doing" />
                                <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <input type="checkbox" className="h-3.5 w-3.5" checked={makeTask} onChange={(e) => setMakeTask(e.target.checked)} />
                                    Also add this as a task for the fee earner
                                </label>
                            </div>
                            <Button type="submit" disabled={saving || !matterId || comments.trim().length < 3}>
                                {saving ? 'Saving…' : 'Record review'}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle className="text-base">Reviews</CardTitle></CardHeader>
                    <CardContent>
                        {reviews.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No reviews recorded yet.</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Matter</TableHead>
                                        <TableHead>Rating</TableHead>
                                        <TableHead>Reviewer</TableHead>
                                        <TableHead>Comments</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {reviews.map((review) => (
                                        <TableRow key={review.id}>
                                            <TableCell className="whitespace-nowrap">{formatDmy(review.reviewed_on)}</TableCell>
                                            <TableCell>
                                                {review.matter ? (
                                                    <Link href={`/matters/${review.matter.id}`} className="hover:underline">
                                                        <span className="block text-xs text-muted-foreground">{review.matter.matter_number}</span>
                                                        {review.matter.name}
                                                    </Link>
                                                ) : '—'}
                                            </TableCell>
                                            <TableCell>{RATING[review.rating] ?? review.rating}</TableCell>
                                            <TableCell>{review.reviewer?.full_name ?? '—'}</TableCell>
                                            <TableCell className="max-w-md whitespace-pre-wrap">{review.comments}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Never reviewed ({neverReviewedCount})</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {neverReviewed.length === 0 ? (
                            <p className="text-sm text-muted-foreground">Every open file has a review.</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Matter</TableHead>
                                        <TableHead>Fee earner</TableHead>
                                        <TableHead>Opened</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {neverReviewed.map((matter) => (
                                        <TableRow key={matter.id}>
                                            <TableCell>
                                                <Link href={`/matters/${matter.id}`} className="hover:underline">
                                                    <span className="block text-xs text-muted-foreground">{matter.matter_number}</span>
                                                    {matter.name}
                                                </Link>
                                            </TableCell>
                                            <TableCell>{matter.responsible_user?.full_name ?? '—'}</TableCell>
                                            <TableCell>{formatDmy(matter.opened_at)}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                        {neverReviewedCount > neverReviewed.length && (
                            <p className="mt-2 text-xs text-muted-foreground">Showing the first {neverReviewed.length}.</p>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
