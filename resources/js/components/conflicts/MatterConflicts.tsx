import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import ConflictCheckPanel from '@/components/conflicts/ConflictCheckPanel';
import ConflictHistory from '@/components/conflicts/ConflictHistory';
import { formatUkDate } from '@/lib/utils';
import type { ConflictCheckView, OtherPartyView } from '@/types';

const ROLES = [
    { value: 'opponent', label: 'Other Party' },
    { value: 'respondent', label: 'Respondent' },
    { value: 'employer', label: 'Employer' },
    { value: 'other_side_solicitor', label: "Other side's solicitor" },
    { value: 'related_party', label: 'Related party' },
    { value: 'witness', label: 'Witness' },
    { value: 'other', label: 'Other' },
];

const emptyParty = {
    name: '',
    type: 'individual',
    role: 'opponent',
    company_number: '',
    notes: '',
};

export default function MatterConflicts({
    matterId,
    checks,
    parties,
    canClear,
    canEdit,
    embedded = false,
}: {
    matterId: string;
    checks: ConflictCheckView[];
    parties: OtherPartyView[];
    canClear: boolean;
    canEdit: boolean;
    embedded?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [party, setParty] = useState(emptyParty);
    const [checkId, setCheckId] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const latest = checks[0];
    const statusLabel = latest?.result_label || 'No check recorded';

    const addParty = () => {
        if (!checkId || !party.name.trim()) return;
        setSaving(true);
        router.post(`/matters/${matterId}/other-parties`, {
            ...party,
            name: party.name.trim(),
            company_number: party.company_number || null,
            notes: party.notes || null,
            conflict_check_id: checkId,
        }, {
            preserveScroll: true,
            onFinish: () => setSaving(false),
            onSuccess: () => {
                setParty(emptyParty);
                setCheckId(null);
            },
        });
    };

    const details = open ? (
            <CardContent className="p-0">
                <ConflictHistory checks={checks} emptyLabel="No conflict check recorded" />

                <div className="border-t border-border/60 px-6 py-4 space-y-3">
                    <p className="text-sm font-semibold text-foreground">Other parties</p>
                    {parties.length === 0 && (
                        <p className="text-xs text-muted-foreground">No other parties recorded on this matter.</p>
                    )}
                    {parties.map((row) => (
                        <div key={row.id} className="rounded-lg border border-border/60 px-3 py-2">
                            <p className="text-sm font-medium text-foreground">{row.name}</p>
                            <p className="text-xs text-muted-foreground">
                                {row.role_label} · {row.type === 'company' ? 'Company' : 'Individual'}
                                {row.company_number ? ` · ${row.company_number}` : ''}
                                {row.date_of_birth ? ` · ${formatUkDate(row.date_of_birth)}` : ''}
                            </p>
                            {row.notes && <p className="text-xs text-muted-foreground mt-1">{row.notes}</p>}
                        </div>
                    ))}

                    {canEdit && (
                        <div className="space-y-3 pt-2">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-2 sm:col-span-2">
                                    <Label className="text-sm font-medium">Name</Label>
                                    <Input value={party.name} onChange={(event) => setParty({ ...party, name: event.target.value })} className="h-10" placeholder="Other party’s name" />
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Type</Label>
                                    <Select value={party.type} onValueChange={(value) => setParty({ ...party, type: value })}>
                                        <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="individual">Individual</SelectItem>
                                            <SelectItem value="company">Company</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Role</Label>
                                    <Select value={party.role} onValueChange={(value) => setParty({ ...party, role: value })}>
                                        <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            {ROLES.map((role) => (
                                                <SelectItem key={role.value} value={role.value}>{role.label}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-2">
                                    <Label className="text-sm font-medium">Company number</Label>
                                    <Input value={party.company_number} onChange={(event) => setParty({ ...party, company_number: event.target.value })} className="h-10" placeholder="If a company" />
                                </div>
                                <div className="space-y-2 sm:col-span-2">
                                    <Label className="text-sm font-medium">Notes</Label>
                                    <Textarea value={party.notes} onChange={(event) => setParty({ ...party, notes: event.target.value })} rows={2} className="text-sm" />
                                </div>
                            </div>
                            <ConflictCheckPanel
                                subjects={[{ name: party.name, role: party.role, type: party.type, company_number: party.company_number }]}
                                matterId={matterId}
                                canClear={canClear}
                                onResolved={(next) => setCheckId(next?.id ?? null)}
                            />
                            <Button type="button" size="sm" onClick={addParty} disabled={saving || !checkId || !party.name.trim()}>
                                {saving ? 'Adding…' : 'Add other party'}
                            </Button>
                            {!checkId && party.name.trim() && (
                                <p className="text-xs text-muted-foreground">Run a conflict check, and clear it if anything matches, before this party can be added.</p>
                            )}
                        </div>
                    )}
                </div>
            </CardContent>
    ) : null;

    if (embedded) {
        return (
            <div className="px-4 py-2.5 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="font-medium">Conflict checks</p>
                    <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-foreground">{statusLabel}</span>
                    <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={() => setOpen((value) => !value)}>
                        {open ? 'Hide' : 'Show more'}
                    </Button>
                </div>
                {details}
            </div>
        );
    }

    return (
        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
            <CardHeader className="flex flex-row items-center justify-between gap-3 py-4 px-6 border-b border-border/60 bg-muted/[0.12]">
                <CardTitle className="text-sm font-bold tracking-tight flex items-center gap-2">
                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-foreground text-background">
                        <ShieldCheck className="h-3.5 w-3.5" />
                    </span>
                    Conflict checks
                    <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-foreground">{statusLabel}</span>
                </CardTitle>
                <Button type="button" size="sm" variant="outline" onClick={() => setOpen((value) => !value)}>
                    {open ? 'Hide' : 'Show more'}
                </Button>
            </CardHeader>
            {details}
        </Card>
    );
}
