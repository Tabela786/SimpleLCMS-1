import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableHeaderRow, TableRow } from '@/components/ui/table';
import { formatDmy } from '@/lib/utils';

interface Item {
    key: string;
    item_type: 'task' | 'calendar_event';
    item_id: string;
    kind: string;
    title: string;
    when_label: string;
    matter_id: string | null;
    matter_name: string | null;
    matter_number: string | null;
    cover_user_id: string | null;
    cover_name: string | null;
}

interface Colleague {
    id: string;
    full_name: string;
}

interface Props {
    feeEarner: { id: string; full_name: string };
    from: string;
    to: string;
    items: Item[];
    colleagues: Colleague[];
    feeEarners: Colleague[];
    canGrantAccess: boolean;
}

export default function HolidayCover({ feeEarner, from, to, items, colleagues, feeEarners, canGrantAccess }: Props) {
    const [userId, setUserId] = useState(feeEarner.id);
    const [fromDate, setFromDate] = useState(from);
    const [toDate, setToDate] = useState(to);
    const [coverAll, setCoverAll] = useState('');
    const [saving, setSaving] = useState(false);

    const query = { user_id: userId, from: fromDate, to: toDate };
    const printHref = `/holiday-cover/print?user_id=${encodeURIComponent(userId)}&from=${encodeURIComponent(fromDate)}&to=${encodeURIComponent(toDate)}`;
    const pdfHref = `/holiday-cover/pdf?user_id=${encodeURIComponent(userId)}&from=${encodeURIComponent(fromDate)}&to=${encodeURIComponent(toDate)}`;

    function showList(e: React.FormEvent) {
        e.preventDefault();
        router.get('/holiday-cover', query, { preserveState: true });
    }

    function assignOne(item: Item, coverUserId: string) {
        setSaving(true);
        router.post('/holiday-cover/assign', {
            ...query,
            item_type: item.item_type,
            item_id: item.item_id,
            cover_user_id: coverUserId || null,
        }, { preserveScroll: true, onFinish: () => setSaving(false) });
    }

    function assignAll() {
        setSaving(true);
        router.post('/holiday-cover/assign-all', {
            ...query,
            cover_user_id: coverAll || null,
        }, { preserveScroll: true, onFinish: () => setSaving(false) });
    }

    return (
        <AppLayout title="Holiday cover">
            <Head title="Holiday cover" />
            <div className="space-y-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold text-foreground">Holiday cover</h1>
                        <p className="text-sm text-muted-foreground">
                            {feeEarner.full_name} · {formatDmy(from)} to {formatDmy(to)}
                        </p>
                    </div>
                    <div className="no-print flex gap-2">
                        <Button asChild variant="outline" size="sm"><a href={printHref} target="_blank" rel="noreferrer">Print</a></Button>
                        <Button asChild size="sm"><a href={pdfHref}>Download PDF</a></Button>
                    </div>
                </div>

                <Card className="no-print">
                    <CardContent className="pt-6">
                        <form onSubmit={showList} className="flex flex-wrap items-end gap-3">
                            {feeEarners.length > 0 && (
                                <div className="space-y-1">
                                    <Label htmlFor="fee_earner">Fee earner</Label>
                                    <select id="fee_earner" className="flex h-10 min-w-[12rem] rounded-md border border-input bg-background px-3 text-sm" value={userId} onChange={(e) => setUserId(e.target.value)}>
                                        {feeEarners.map((person) => <option key={person.id} value={person.id}>{person.full_name}</option>)}
                                    </select>
                                </div>
                            )}
                            <div className="space-y-1">
                                <Label htmlFor="from">From</Label>
                                <Input id="from" type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="to">To</Label>
                                <Input id="to" type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} />
                            </div>
                            <Button type="submit">Show list</Button>
                        </form>
                        <p className="mt-3 text-xs text-muted-foreground">
                            {canGrantAccess
                                ? 'Naming a colleague puts them on this list and lets them open the file. Removing the name leaves their access as it is.'
                                : 'Naming a colleague puts them on this list and the PDF. It does not change who can open the file — a manager can grant that.'}
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0">
                        <CardTitle className="text-base">Deadlines, hearings, key dates and open tasks</CardTitle>
                        {items.length > 0 && (
                            <div className="no-print flex items-center gap-2">
                                <select className="flex h-9 rounded-md border border-input bg-background px-2 text-sm" value={coverAll} onChange={(e) => setCoverAll(e.target.value)} aria-label="Colleague for every item">
                                    <option value="">No one named</option>
                                    {colleagues.map((person) => <option key={person.id} value={person.id}>{person.full_name}</option>)}
                                </select>
                                <Button type="button" size="sm" variant="outline" disabled={saving} onClick={assignAll}>Apply to all</Button>
                            </div>
                        )}
                    </CardHeader>
                    <CardContent>
                        {items.length === 0 ? (
                            <p className="text-sm text-muted-foreground">Nothing falls in these dates.</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableHeaderRow>
                                        <TableHead>Date</TableHead>
                                        <TableHead>Kind</TableHead>
                                        <TableHead>Matter</TableHead>
                                        <TableHead>What</TableHead>
                                        <TableHead>Cover</TableHead>
                                    </TableHeaderRow>
                                </TableHeader>
                                <TableBody>
                                    {items.map((item) => (
                                        <TableRow key={item.key}>
                                            <TableCell className="whitespace-nowrap">{item.when_label}</TableCell>
                                            <TableCell>{item.kind}</TableCell>
                                            <TableCell>
                                                {item.matter_id ? (
                                                    <Link href={`/matters/${item.matter_id}`} className="hover:underline">
                                                        <span className="block text-xs text-muted-foreground">{item.matter_number}</span>
                                                        {item.matter_name}
                                                    </Link>
                                                ) : '—'}
                                            </TableCell>
                                            <TableCell>{item.title}</TableCell>
                                            <TableCell>
                                                <select
                                                    className="no-print flex h-9 max-w-[14rem] rounded-md border border-input bg-background px-2 text-sm"
                                                    value={item.cover_user_id ?? ''}
                                                    disabled={saving}
                                                    aria-label={`Cover for ${item.title}`}
                                                    onChange={(e) => assignOne(item, e.target.value)}
                                                >
                                                    <option value="">Not named</option>
                                                    {colleagues.map((person) => <option key={person.id} value={person.id}>{person.full_name}</option>)}
                                                </select>
                                                <span className="hidden print:inline">{item.cover_name ?? '—'}</span>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
