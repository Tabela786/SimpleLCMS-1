import { FormEvent, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { PageTabs } from '@/components/ui/page-tabs';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

interface MatterOption {
    id: string;
    matter_number: string;
    name: string;
}

interface Entry {
    id: string;
    type: string;
    title: string;
    details: string;
    status: string;
    occurred_on: string;
    due_on: string | null;
    resolved_on: string | null;
    signed_off_on: string | null;
    sign_off_name: string | null;
    resolution_notes: string | null;
    recorded_by: string | null;
    matter: { id: string; number: string; name: string } | null;
}

interface Props {
    type: 'breach' | 'complaint' | 'undertaking';
    entries: Entry[];
    matters: MatterOption[];
    counts: { breach: number; complaint: number; undertaking: number };
}

const labels = {
    breach: 'Breaches',
    complaint: 'Complaints',
    undertaking: 'Undertakings',
};

export default function Registers({ type, entries, matters, counts }: Props) {
    const [title, setTitle] = useState('');
    const [details, setDetails] = useState('');
    const [occurredOn, setOccurredOn] = useState('');
    const [dueOn, setDueOn] = useState('');
    const [matterId, setMatterId] = useState('');
    const [saving, setSaving] = useState(false);

    function submit(event: FormEvent) {
        event.preventDefault();
        setSaving(true);
        router.post('/compliance/registers', {
            type,
            title,
            details,
            occurred_on: occurredOn,
            due_on: dueOn || null,
            matter_id: matterId || null,
        }, {
            preserveScroll: true,
            onFinish: () => setSaving(false),
            onSuccess: () => {
                setTitle('');
                setDetails('');
                setOccurredOn('');
                setDueOn('');
                setMatterId('');
            },
        });
    }

    return (
        <AppLayout title="Compliance registers">
            <Head title="Compliance registers" />

            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Compliance registers</h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        Record, track, resolve and sign off breaches, complaints and undertakings. Dates are shown as dd.mm.yyyy.
                    </p>
                </div>
                <Button asChild variant="outline" size="sm">
                    <Link href="/compliance/sra-audit-ready">SRA Audit Ready</Link>
                </Button>
            </div>

            <PageTabs
                tabs={[
                    { key: 'breach', label: 'Breaches', count: counts.breach },
                    { key: 'complaint', label: 'Complaints', count: counts.complaint },
                    { key: 'undertaking', label: 'Undertakings', count: counts.undertaking },
                ]}
                value={type}
                onChange={(key) => router.get('/compliance/registers', { type: key }, { preserveScroll: true })}
            />

            <Card className="mb-5 rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="p-6">
                    <p className="text-base font-semibold">Record a {type}</p>
                    <form onSubmit={submit} className="mt-4 grid gap-3 sm:grid-cols-2">
                        <div className="sm:col-span-2">
                            <Label htmlFor="title">Title</Label>
                            <Input id="title" value={title} onChange={(event) => setTitle(event.target.value)} required />
                        </div>
                        <div className="sm:col-span-2">
                            <Label htmlFor="details">Details</Label>
                            <Textarea id="details" value={details} onChange={(event) => setDetails(event.target.value)} required />
                        </div>
                        <div>
                            <Label htmlFor="occurred_on">Date (dd.mm.yyyy)</Label>
                            <Input id="occurred_on" type="date" value={occurredOn} onChange={(event) => setOccurredOn(event.target.value)} required />
                        </div>
                        <div>
                            <Label htmlFor="due_on">Due date, if any</Label>
                            <Input id="due_on" type="date" value={dueOn} onChange={(event) => setDueOn(event.target.value)} />
                        </div>
                        <div className="sm:col-span-2">
                            <Label htmlFor="matter_id">Matter, if any</Label>
                            <select
                                id="matter_id"
                                className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                value={matterId}
                                onChange={(event) => setMatterId(event.target.value)}
                            >
                                <option value="">No matter</option>
                                {matters.map((matter) => (
                                    <option key={matter.id} value={matter.id}>{matter.matter_number} — {matter.name}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Button type="submit" disabled={saving}>{saving ? 'Saving…' : `Record ${labels[type].slice(0, -1).toLowerCase()}`}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div className="space-y-3">
                {entries.length === 0 ? (
                    <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                        <CardContent className="p-6 text-sm text-muted-foreground">No {labels[type].toLowerCase()} recorded yet.</CardContent>
                    </Card>
                ) : entries.map((entry) => (
                    <RegisterCard key={entry.id} entry={entry} />
                ))}
            </div>
        </AppLayout>
    );
}

function RegisterCard({ entry }: { entry: Entry }) {
    const [note, setNote] = useState(entry.resolution_notes ?? '');
    const [signOffName, setSignOffName] = useState(entry.sign_off_name ?? '');

    return (
        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
            <CardContent className="space-y-3 p-6">
                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <span className="rounded-full bg-muted px-2 py-0.5 font-semibold uppercase">{entry.status.replace('_', ' ')}</span>
                    <span>{entry.occurred_on}</span>
                    {entry.due_on && <span>Due {entry.due_on}</span>}
                    {entry.recorded_by && <span>Recorded by {entry.recorded_by}</span>}
                </div>
                <p className="text-base font-semibold">{entry.title}</p>
                <p className="text-sm">{entry.details}</p>
                {entry.matter && (
                    <Link href={`/matters/${entry.matter.id}`} className="text-sm text-primary hover:underline">
                        {entry.matter.number} — {entry.matter.name}
                    </Link>
                )}
                {entry.resolution_notes && <p className="text-sm text-muted-foreground">Resolution: {entry.resolution_notes}</p>}
                {entry.signed_off_on && <p className="text-sm text-muted-foreground">Signed off {entry.signed_off_on} by {entry.sign_off_name}</p>}
                {entry.status !== 'signed_off' && (
                    <div className="space-y-2">
                        <Textarea value={note} onChange={(event) => setNote(event.target.value)} placeholder="Resolution note" />
                        {entry.status !== 'resolved' && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={note.trim().length < 3}
                                onClick={() => router.post(`/compliance/registers/${entry.id}/resolve`, { resolution_notes: note })}
                            >
                                Mark resolved
                            </Button>
                        )}
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <Input value={signOffName} onChange={(event) => setSignOffName(event.target.value)} placeholder="Sign-off name" />
                            <Button
                                type="button"
                                size="sm"
                                disabled={signOffName.trim().length < 2}
                                onClick={() => router.post(`/compliance/registers/${entry.id}/sign-off`, { sign_off_name: signOffName, resolution_notes: note || null })}
                            >
                                Sign off
                            </Button>
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
