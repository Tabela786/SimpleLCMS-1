import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

export interface AmlVerificationView {
    id: string;
    entity_type: 'individual' | 'company';
    company_number?: string | null;
    ubo_notes?: string | null;
    id_document_type?: string | null;
    id_document_reference?: string | null;
    id_issued_at?: string | null;
    id_expires_at?: string | null;
    document_id?: string | null;
    document_name?: string | null;
    proof_of_address_type?: string | null;
    proof_of_address_date?: string | null;
    aml_risk_level: string;
    source_of_funds_notes?: string | null;
    pep_sanctions_status: string;
    pep_sanctions_checked_at?: string | null;
    verification_status: string;
    effective_status: string;
    expiring_soon: boolean;
    days_until_expiry?: number | null;
    verified_by_name?: string | null;
    verified_at?: string | null;
    next_review_at?: string | null;
    notes?: string | null;
    summary: string;
}

const emptyForm = {
    entity_type: 'individual',
    company_number: '',
    ubo_notes: '',
    id_document_type: 'passport',
    id_document_reference: '',
    id_issued_at: '',
    id_expires_at: '',
    document_id: '',
    proof_of_address_type: '',
    proof_of_address_date: '',
    aml_risk_level: 'low',
    source_of_funds_notes: '',
    pep_sanctions_status: 'pending',
    pep_sanctions_checked_at: '',
    verification_status: 'unverified',
    next_review_at: '',
    notes: '',
};

function pillClass(record: AmlVerificationView | null): string {
    if (!record) return 'bg-slate-100 text-slate-700 border-slate-200';
    if (record.effective_status === 'verified' && record.expiring_soon) return 'bg-amber-50 text-amber-900 border-amber-200';
    if (record.effective_status === 'verified') return 'bg-emerald-50 text-emerald-800 border-emerald-200';
    if (record.effective_status === 'expired' || record.effective_status === 'failed') return 'bg-rose-50 text-rose-800 border-rose-200';
    return 'bg-amber-50 text-amber-900 border-amber-200';
}

export default function AmlVerificationCard({
    contactId,
    record,
    documents,
    canEdit,
}: {
    contactId: string;
    record: AmlVerificationView | null;
    documents: { id: string; name: string }[];
    canEdit: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState({ ...emptyForm, ...(record ?? {}) });

    const set = (key: string, value: string) => setForm((current) => ({ ...current, [key]: value }));

    return (
        <Card id="aml" className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden mb-4">
            <CardHeader className="flex flex-row items-center justify-between gap-3 py-4 px-6 border-b border-border/60 bg-muted/[0.12]">
                <CardTitle className="text-sm font-bold tracking-tight flex items-center gap-2">
                    <ShieldCheck className="h-4 w-4" />
                    ID & AML
                    <span className={`rounded-full border px-2 py-0.5 text-xs font-semibold ${pillClass(record)}`}>
                        {record?.summary ?? 'Not yet verified'}
                    </span>
                </CardTitle>
                {canEdit && (
                    <Button type="button" size="sm" variant="outline" onClick={() => { setForm({ ...emptyForm, ...(record ?? {}) }); setOpen(true); }}>
                        {record ? 'Edit / Update check' : 'Record check'}
                    </Button>
                )}
            </CardHeader>
            <CardContent className="px-6 py-4 text-sm text-muted-foreground space-y-1">
                {record ? (
                    <>
                        <p>{record.entity_type === 'company' ? 'Company' : 'Individual'}{record.id_document_type ? ` · ${record.id_document_type.replace(/_/g, ' ')}` : ''}{record.id_document_reference ? ` · ${record.id_document_reference}` : ''}</p>
                        <p>Risk: {record.aml_risk_level} · PEP and sanctions: {record.pep_sanctions_status.replace(/_/g, ' ')}</p>
                        {record.verified_by_name && record.verified_at && (
                            <p>Verified by {record.verified_by_name} on {record.verified_at}</p>
                        )}
                    </>
                ) : (
                    <p>No ID and AML check recorded yet.</p>
                )}
            </CardContent>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-lg max-h-[85vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>ID & AML check</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-3">
                        <div className="flex gap-2">
                            <Button type="button" size="sm" variant={form.entity_type === 'individual' ? 'default' : 'outline'} onClick={() => set('entity_type', 'individual')}>Individual</Button>
                            <Button type="button" size="sm" variant={form.entity_type === 'company' ? 'default' : 'outline'} onClick={() => set('entity_type', 'company')}>Company</Button>
                        </div>
                        {form.entity_type === 'company' && (
                            <>
                                <Field label="Companies House number" value={form.company_number ?? ''} onChange={(value) => set('company_number', value)} />
                                <div className="space-y-1">
                                    <Label>Beneficial owners / PSCs</Label>
                                    <Textarea value={form.ubo_notes ?? ''} onChange={(event) => set('ubo_notes', event.target.value)} rows={2} />
                                </div>
                            </>
                        )}
                        <SelectField label="Photo ID" value={form.id_document_type ?? ''} onChange={(value) => set('id_document_type', value)} options={[
                            ['passport', 'Passport'],
                            ['uk_driving_licence', 'UK driving licence'],
                            ['brp_evisa', 'BRP / eVisa'],
                            ['national_id', 'National ID'],
                            ['certificate_of_incorporation', 'Certificate of incorporation'],
                            ['other', 'Other'],
                        ]} />
                        <Field label="ID reference" value={form.id_document_reference ?? ''} onChange={(value) => set('id_document_reference', value)} />
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Issued" type="date" value={form.id_issued_at ?? ''} onChange={(value) => set('id_issued_at', value)} />
                            <Field label="Expires" type="date" value={form.id_expires_at ?? ''} onChange={(value) => set('id_expires_at', value)} />
                        </div>
                        <SelectField label="Linked document" value={form.document_id || '_none'} onChange={(value) => set('document_id', value === '_none' ? '' : value)} options={[['_none', 'None'], ...documents.map((document) => [document.id, document.name] as [string, string])]} />
                        <SelectField label="Proof of address" value={form.proof_of_address_type || '_none'} onChange={(value) => set('proof_of_address_type', value === '_none' ? '' : value)} options={[
                            ['_none', 'None'],
                            ['utility_bill', 'Utility bill'],
                            ['bank_statement', 'Bank statement'],
                            ['council_tax', 'Council tax'],
                            ['hmrc_letter', 'HMRC letter'],
                        ]} />
                        <Field label="Proof of address date" type="date" value={form.proof_of_address_date ?? ''} onChange={(value) => set('proof_of_address_date', value)} />
                        <SelectField label="AML risk" value={form.aml_risk_level} onChange={(value) => set('aml_risk_level', value)} options={[['low', 'Low'], ['medium', 'Medium'], ['high', 'High']]} />
                        <div className="space-y-1">
                            <Label>Source of funds / wealth</Label>
                            <Textarea value={form.source_of_funds_notes ?? ''} onChange={(event) => set('source_of_funds_notes', event.target.value)} rows={2} />
                        </div>
                        <SelectField label="PEP and sanctions" value={form.pep_sanctions_status} onChange={(value) => set('pep_sanctions_status', value)} options={[
                            ['pending', 'Pending'],
                            ['clear', 'Clear'],
                            ['possible_match', 'Possible match'],
                            ['referred', 'Referred'],
                        ]} />
                        <Field label="PEP checked" type="date" value={form.pep_sanctions_checked_at ?? ''} onChange={(value) => set('pep_sanctions_checked_at', value)} />
                        <SelectField label="Overall status" value={form.verification_status} onChange={(value) => set('verification_status', value)} options={[
                            ['unverified', 'Unverified'],
                            ['pending', 'Pending'],
                            ['verified', 'Verified'],
                            ['expired', 'Expired'],
                            ['failed', 'Failed'],
                        ]} />
                        <Field label="Next review" type="date" value={form.next_review_at ?? ''} onChange={(value) => set('next_review_at', value)} />
                        <div className="space-y-1">
                            <Label>Notes</Label>
                            <Textarea value={form.notes ?? ''} onChange={(event) => set('notes', event.target.value)} rows={2} />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>Cancel</Button>
                        <Button type="button" onClick={() => router.post(`/contacts/${contactId}/aml`, form, { preserveScroll: true, onSuccess: () => setOpen(false) })}>
                            Save check
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

function Field({ label, value, onChange, type = 'text' }: { label: string; value: string; onChange: (value: string) => void; type?: string }) {
    return (
        <div className="space-y-1">
            <Label>{label}</Label>
            <Input type={type} value={value} onChange={(event) => onChange(event.target.value)} />
        </div>
    );
}

function SelectField({ label, value, onChange, options }: { label: string; value: string; onChange: (value: string) => void; options: [string, string][] }) {
    return (
        <div className="space-y-1">
            <Label>{label}</Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                    {options.map(([id, text]) => <SelectItem key={id} value={id}>{text}</SelectItem>)}
                </SelectContent>
            </Select>
        </div>
    );
}
