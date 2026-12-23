import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import ConflictCheckPanel, { type ConflictSubjectInput } from '@/components/conflicts/ConflictCheckPanel';
import { Badge } from '@/components/ui/badge';
import { formatUkDate } from '@/lib/utils';
import type { ConflictCheckView, PageProps } from '@/types';

interface Props {
    awaiting: ConflictCheckView[];
    recent: ConflictCheckView[];
    canClearConflicts: boolean;
}

const emptySubject = (): ConflictSubjectInput => ({
    name: '',
    role: 'client',
    type: 'individual',
    email: '',
    phone: '',
    date_of_birth: '',
    postcode: '',
    company_number: '',
});

export default function ConflictChecksIndex({ awaiting, recent, canClearConflicts }: Props) {
    const { flash } = usePage<PageProps>().props;
    const [subjects, setSubjects] = useState<ConflictSubjectInput[]>([emptySubject()]);

    const update = (index: number, field: keyof ConflictSubjectInput, value: string) => {
        setSubjects((current) => current.map((subject, i) => i === index ? { ...subject, [field]: value } : subject));
    };

    return (
        <AppLayout title="Conflict checks">
            <Head title="Conflict checks" />
            <div className="max-w-4xl mx-auto space-y-6">
                <div>
                    <h1 className="text-xl font-semibold tracking-tight text-foreground">Conflict checks</h1>
                    <p className="text-sm text-muted-foreground mt-1">
                        Run a search before taking instructions. It looks only at this firm’s own records.
                    </p>
                </div>

                {flash?.success && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{flash.success}</div>
                )}

                <Card className="surface-card">
                    <CardHeader className="pb-2">
                        <CardTitle className="text-base flex items-center gap-2">
                            <ShieldCheck className="h-4 w-4" />
                            Search before taking instructions
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {subjects.map((subject, index) => (
                            <div key={index} className="grid grid-cols-1 gap-3 sm:grid-cols-2 rounded-lg border border-border/60 p-3">
                                <div className="space-y-2 sm:col-span-2">
                                    <Label className="text-sm font-medium">{index === 0 ? 'Prospective client' : 'Other party'}</Label>
                                    <Input value={subject.name} onChange={(event) => update(index, 'name', event.target.value)} className="h-10" placeholder="Name" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Role</Label>
                                    <Select value={subject.role} onValueChange={(value) => update(index, 'role', value)}>
                                        <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="client">Prospective client</SelectItem>
                                            <SelectItem value="opponent">Other Party</SelectItem>
                                            <SelectItem value="respondent">Respondent</SelectItem>
                                            <SelectItem value="employer">Employer</SelectItem>
                                            <SelectItem value="other_side_solicitor">Other side’s solicitor</SelectItem>
                                            <SelectItem value="related_party">Related party</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Type</Label>
                                    <Select value={subject.type} onValueChange={(value) => update(index, 'type', value)}>
                                        <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="individual">Individual</SelectItem>
                                            <SelectItem value="company">Company</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Email</Label>
                                    <Input value={subject.email} onChange={(event) => update(index, 'email', event.target.value)} className="h-10" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Phone</Label>
                                    <Input value={subject.phone} onChange={(event) => update(index, 'phone', event.target.value)} className="h-10" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Date of birth</Label>
                                    <Input type="date" value={subject.date_of_birth} onChange={(event) => update(index, 'date_of_birth', event.target.value)} className="h-10" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Postcode</Label>
                                    <Input value={subject.postcode} onChange={(event) => update(index, 'postcode', event.target.value)} className="h-10" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Company number</Label>
                                    <Input value={subject.company_number} onChange={(event) => update(index, 'company_number', event.target.value)} className="h-10" />
                                </div>
                            </div>
                        ))}
                        <Button type="button" variant="outline" size="sm" onClick={() => setSubjects((current) => [...current, { ...emptySubject(), role: 'opponent' }])}>
                            Add another person
                        </Button>
                        <ConflictCheckPanel
                            subjects={subjects}
                            canClear={canClearConflicts}
                            onResolved={() => undefined}
                            onRecorded={() => router.reload({ only: ['awaiting', 'recent'] })}
                        />
                    </CardContent>
                </Card>

                <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                    <CardHeader className="py-4 px-6 border-b border-border/60">
                        <CardTitle className="text-sm font-bold">Awaiting review</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        {awaiting.length === 0 ? (
                            <p className="px-6 py-8 text-sm text-muted-foreground">No conflict checks are waiting for a decision.</p>
                        ) : (
                            <div className="divide-y divide-border/40">
                                {awaiting.map((check) => (
                                    <Link key={check.id} href={`/conflict-checks/${check.id}`} className="flex items-center justify-between gap-3 px-6 py-4 hover:bg-muted/10">
                                        <div className="min-w-0">
                                            <p className="text-sm font-medium text-foreground truncate">{check.search_term}</p>
                                            <p className="text-xs text-muted-foreground">{formatUkDate(check.performed_at)} · {check.performed_by ?? 'Unknown'} · {check.matches?.length ?? 0} match{(check.matches?.length ?? 0) === 1 ? '' : 'es'}</p>
                                        </div>
                                        <Badge variant="outline" className="shrink-0 rounded-full bg-amber-50 text-amber-900 border-amber-200">Review</Badge>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                    <CardHeader className="py-4 px-6 border-b border-border/60">
                        <CardTitle className="text-sm font-bold">Recent checks</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        {recent.length === 0 ? (
                            <p className="px-6 py-8 text-sm text-muted-foreground">No conflict checks recorded yet.</p>
                        ) : (
                            <div className="divide-y divide-border/40">
                                {recent.map((check) => (
                                    <Link key={check.id} href={`/conflict-checks/${check.id}`} className="flex items-center justify-between gap-3 px-6 py-3 hover:bg-muted/10">
                                        <div className="min-w-0">
                                            <p className="text-sm font-medium text-foreground truncate">{check.search_term}</p>
                                            <p className="text-xs text-muted-foreground">{formatUkDate(check.performed_at)} · {check.performed_by ?? 'Unknown'}</p>
                                        </div>
                                        <span className="text-xs text-muted-foreground shrink-0">{check.result_label}</span>
                                    </Link>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
