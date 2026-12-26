import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Combobox, type ComboboxOption } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Separator } from '@/components/ui/separator';
import { ArrowLeft, Plus, Info } from 'lucide-react';
import type { User, Contact, PageProps } from '@/types';
import { PREFIX_OPTIONS, hasAnyPermission } from '@/lib/utils';
import { allowNextNavigation, useUnsavedChanges } from '@/hooks/useUnsavedChanges';

interface OtherPartyInput {
    name: string;
    type: 'individual' | 'company';
    role: string;
    company_number: string;
    notes: string;
}

interface Props {
    users: User[];
    contacts: Contact[];
    prefill_contact_id?: string | null;
    viewFinancial: boolean;
    canClearConflicts?: boolean;
    starterPacks?: Record<string, string>;
}

const FEE_ARRANGEMENT_HINTS: Record<string, string> = {
    hourly_rate: 'Work is billed at an agreed rate per hour. Set the default rate below.',
    fixed_fee:   'A single agreed fee for the entire matter regardless of time spent.',
    contingency: 'No fee unless successful. Set the percentage of the recovered amount.',
    retainer:    'Client pays an upfront amount held on account, topped up as required.',
};

export default function CreateMatter({ users, contacts, prefill_contact_id, viewFinancial, canClearConflicts = false, starterPacks = {} }: Props) {
    const { auth } = usePage<PageProps>().props;
    // Only firm admins may staff others at creation (backend enforces the
    // same): everyone else opens the matter for themselves, and the admin
    // assigns the team afterwards.
    const isFirmAdmin = auth.user?.roles?.includes('firm_admin') || auth.user?.roles?.includes('super_admin') || false;
    // Backend creation gate mirrors this (firm admin or manage_assignments).
    const canManageAssignment = isFirmAdmin
        || hasAnyPermission(auth.user?.permissions, ['manage_assignments']);
    const ownId = auth.user?.id ?? '';
    const [contactList, setContactList] = useState<Contact[]>(contacts);
    const [clientMode, setClientMode] = useState<'existing' | 'new'>(prefill_contact_id ? 'existing' : 'existing');
    const [contactModalOpen, setContactModalOpen] = useState(false);
    const [contactSaving, setContactSaving] = useState(false);
    const [contactModalError, setContactModalError] = useState<string | null>(null);
    const [contactConflict, setContactConflict] = useState<{ id: string; result: string; result_label: string; matches: { label: string; reasons: string[] }[] } | null>(null);
    const [contactConflictReason, setContactConflictReason] = useState('');

    const [newContact, setNewContact] = useState({
        type: 'individual' as 'individual' | 'company' | 'other_party',
        prefix: '',
        first_name: '',
        middle_name: '',
        last_name: '',
        name: '',
        email: '',
        email_secondary: '',
        phone: '',
        phone_secondary: '',
        address: { line1: '', line2: '', city: '', county: '', postcode: '', country: '' },
    });

    const { data, setData, post, processing, errors, isDirty, transform } = useForm({
        name: '',
        description: '',
        practice_area: '',
        fee_arrangement: '',
        priority: 'medium' as string,
        status: 'open' as string,
        responsible_user_id: canManageAssignment ? '' : ownId,
        assignee_ids: [] as string[],
        contact_ids: (prefill_contact_id ? [prefill_contact_id] : []) as string[],
        court: '',
        court_reference: '',
        conflict_check_id: '',
        conflict_note: '',
        starter_pack: '',
        new_client: {
            type: 'individual' as 'individual' | 'company',
            prefix: '',
            first_name: '',
            middle_name: '',
            last_name: '',
            name: '',
            email: '',
            phone: '',
            company_number: '',
            address: { line1: '', line2: '', city: '', county: '', postcode: '', country: '' },
        },
        other_parties: [] as OtherPartyInput[],
        custom_fields: {
            hourly_rate: '',
            fixed_amount: '',
            contingency_percentage: '',
            retainer_amount: '',
            retainer_replenish: '',
            fee_notes: '',
            custom_practice_area: '',
        } as Record<string, string>,
    });

    const setCustomField = (key: string, value: string) =>
        setData('custom_fields', { ...data.custom_fields, [key]: value });

    const [precheck, setPrecheck] = useState<{ id: string; result: string; summary: string; matches: { kind: string; record_id: string; label: string; detail?: string | null; reasons: string[] }[] } | null>(null);
    const [precheckBusy, setPrecheckBusy] = useState(false);
    const [precheckError, setPrecheckError] = useState<string | null>(null);

    const selectedClientId = data.contact_ids?.[0] ?? '';
    const selectedClient = useMemo(
        () => contactList.find((c) => c.id === selectedClientId) ?? null,
        [contactList, selectedClientId],
    );
    const clientOptions: ComboboxOption[] = useMemo(
        () => contactList.map((c) => ({
            value: c.id,
            label: c.full_name || c.name,
            description: c.email ?? undefined,
        })),
        [contactList],
    );

    const openContactModal = () => {
        setContactModalError(null);
        setContactConflict(null);
        setContactConflictReason('');
        setNewContact({ type: 'individual', prefix: '', first_name: '', middle_name: '', last_name: '', name: '', email: '', email_secondary: '', phone: '', phone_secondary: '', address: { line1: '', line2: '', city: '', county: '', postcode: '', country: '' } });
        setContactModalOpen(true);
    };

    const composeQuickName = (prefix: string, first: string, middle: string, last: string, type: string) => {
        if (type === 'company') return '';
        return [prefix, first, middle, last].filter(Boolean).join(' ');
    };

    const saveNewContact = async (conflictCheckId?: string) => {
        setContactSaving(true);
        setContactModalError(null);
        try {
            const composedName = newContact.type === 'company'
                ? newContact.name
                : composeQuickName(newContact.prefix, newContact.first_name, newContact.middle_name, newContact.last_name, newContact.type);

            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch('/contacts', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify({
                    type: newContact.type,
                    prefix: newContact.prefix || null,
                    first_name: newContact.first_name || null,
                    middle_name: newContact.middle_name || null,
                    last_name: newContact.last_name || null,
                    name: composedName,
                    email: newContact.email || null,
                    email_secondary: newContact.email_secondary || null,
                    phone: newContact.phone || null,
                    phone_secondary: newContact.phone_secondary || null,
                    address: newContact.address,
                    conflict_check_id: conflictCheckId || null,
                }),
            });

            if (!res.ok) {
                const payload = await res.json().catch(() => null);
                if (payload?.conflict_check) {
                    setContactConflict(payload.conflict_check);
                }
                const validationMsg = payload?.errors
                    ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0]
                    : null;
                const msg = validationMsg || payload?.message || 'Unable to create contact.';
                setContactModalError(msg);
                return;
            }

            const payload = await res.json();
            const created: Contact = payload.contact;
            setContactList((prev) => [created, ...prev]);
            setData('contact_ids', [created.id]);
            setContactConflict(null);
            setContactModalOpen(false);
        } catch {
            setContactModalError('Unable to create contact. Please try again.');
        } finally {
            setContactSaving(false);
        }
    };

    useUnsavedChanges(isDirty);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        allowNextNavigation();
        transform((current) => {
            if (clientMode !== 'new') {
                return { ...current, new_client: undefined };
            }
            const composed = current.new_client.type === 'company'
                ? current.new_client.name
                : composeQuickName(current.new_client.prefix, current.new_client.first_name, current.new_client.middle_name, current.new_client.last_name, current.new_client.type);
            return {
                ...current,
                contact_ids: [],
                new_client: { ...current.new_client, name: composed },
            };
        });
        post('/matters');
    };

    return (
        <AppLayout title="New Matter">
            <Head title="New Matter" />

            <div className="max-w-2xl mx-auto">
                <div className="mb-8">
                    <Button asChild variant="ghost" size="sm" className="text-muted-foreground hover:text-foreground">
                        <Link href="/matters">
                            <ArrowLeft className="h-4 w-4 mr-2" />
                            Back to Matters
                        </Link>
                    </Button>
                </div>

                <h1 className="mb-4 text-2xl font-extrabold tracking-tight">New Matter</h1>
                <Card className="surface-card">
                    <CardHeader className="pb-6">
                        <CardTitle className="text-xl tracking-tight">Open New Matter</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-8">
                        <form onSubmit={submit} className="space-y-6">
                            {Object.keys(errors).length > 0 && (
                                <div className="rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive">
                                    <p className="font-medium">This matter was not saved. Please check:</p>
                                    <ul className="mt-1 list-disc pl-5">
                                        {Object.entries(errors).map(([key, message]) => (
                                            <li key={key}>{message}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {/* ── Matter basics ── */}
                            <div className="space-y-3">
                                <Label htmlFor="name" className="text-sm font-medium">Matter name *</Label>
                                <Input
                                    id="name"
                                    autoFocus
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    placeholder="e.g. Murphy v Jones — Conveyancing"
                                    className="h-11"
                                />
                                {errors.name && <p className="text-xs text-destructive mt-1">{errors.name}</p>}
                            </div>

                            <div className="space-y-3">
                                <Label className="text-sm font-medium">Client *</Label>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="button" size="sm" variant={clientMode === 'existing' ? 'default' : 'outline'} onClick={() => setClientMode('existing')}>
                                        Existing client
                                    </Button>
                                    <Button type="button" size="sm" variant={clientMode === 'new' ? 'default' : 'outline'} onClick={() => { setClientMode('new'); setData('contact_ids', []); }}>
                                        New client on this form
                                    </Button>
                                </div>
                                {clientMode === 'existing' ? (
                                    <>
                                        <div className="flex items-center justify-between gap-3">
                                            <p className="text-xs text-muted-foreground">Pick a client already on the system.</p>
                                            <Button type="button" size="sm" variant="outline" onClick={openContactModal}>
                                                <Plus className="h-4 w-4 mr-2" />
                                                New contact
                                            </Button>
                                        </div>
                                        <Combobox
                                            options={clientOptions}
                                            value={selectedClientId}
                                            onChange={(v) => setData('contact_ids', v ? [v] : [])}
                                            placeholder="Search or select a client…"
                                            searchPlaceholder="Search by name or email…"
                                            emptyText="No clients match your search."
                                            className="h-11"
                                        />
                                        {errors.contact_ids && <p className="text-xs text-destructive mt-1">{errors.contact_ids}</p>}
                                    </>
                                ) : (
                                    <div className="space-y-3 rounded-lg border border-border/60 p-4">
                                        <p className="text-xs text-muted-foreground">Enter the client once. On save the system creates the client with the next CL- number, opens the matter, runs the conflict check, and prepares the letters for review.</p>
                                        <Select value={data.new_client.type} onValueChange={(v) => setData('new_client', { ...data.new_client, type: v as 'individual' | 'company' })}>
                                            <SelectTrigger className="h-11"><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="individual">Individual</SelectItem>
                                                <SelectItem value="company">Company</SelectItem>
                                            </SelectContent>
                                        </Select>
                                        {data.new_client.type === 'company' ? (
                                            <Input value={data.new_client.name} onChange={(e) => setData('new_client', { ...data.new_client, name: e.target.value })} placeholder="Company name" className="h-11" />
                                        ) : (
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                <Input value={data.new_client.first_name} onChange={(e) => setData('new_client', { ...data.new_client, first_name: e.target.value })} placeholder="First name" className="h-11" />
                                                <Input value={data.new_client.last_name} onChange={(e) => setData('new_client', { ...data.new_client, last_name: e.target.value })} placeholder="Last name" className="h-11" />
                                            </div>
                                        )}
                                        <Input value={data.new_client.email} onChange={(e) => setData('new_client', { ...data.new_client, email: e.target.value })} placeholder="Email" className="h-11" />
                                        <Input value={data.new_client.phone} onChange={(e) => setData('new_client', { ...data.new_client, phone: e.target.value })} placeholder="Phone" className="h-11" />
                                        {(errors as Record<string, string>)['new_client.last_name'] && <p className="text-xs text-destructive">{(errors as Record<string, string>)['new_client.last_name']}</p>}
                                    </div>
                                )}
                            </div>

                            <div className="space-y-3">
                                <Label htmlFor="description" className="text-sm font-medium">Description</Label>
                                <Textarea
                                    id="description"
                                    value={data.description}
                                    onChange={(e) => setData('description', e.target.value)}
                                    placeholder="Brief description of this matter…"
                                    rows={3}
                                    className="resize-none"
                                />
                            </div>

                            <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Priority</Label>
                                    <Select value={data.priority} onValueChange={(v) => setData('priority', v)}>
                                        <SelectTrigger className="h-11">
                                            <SelectValue placeholder="Select priority…" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="low">Low</SelectItem>
                                            <SelectItem value="medium">Medium</SelectItem>
                                            <SelectItem value="high">High</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    {errors.priority && <p className="text-xs text-destructive mt-1">{errors.priority}</p>}
                                </div>
                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Status</Label>
                                    <Select value={data.status} onValueChange={(v) => setData('status', v)}>
                                        <SelectTrigger className="h-11">
                                            <SelectValue placeholder="Select status…" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="open">Open</SelectItem>
                                            <SelectItem value="in_progress">In Progress</SelectItem>
                                            <SelectItem value="in_review">In Review</SelectItem>
                                            <SelectItem value="pending_court_date">Pending</SelectItem>
                                            <SelectItem value="awaiting_client">Awaiting Client</SelectItem>
                                            <SelectItem value="awaiting_opponent">Awaiting Other Party</SelectItem>
                                            <SelectItem value="awaiting_response">Awaiting Response</SelectItem>
                                            <SelectItem value="awaiting_third_party">Awaiting Third Party</SelectItem>
                                            <SelectItem value="awaiting_respondent_solicitors">Awaiting Respondent Solicitors</SelectItem>
                                            <SelectItem value="awaiting_claimant_solicitors">Awaiting Claimant Solicitors</SelectItem>
                                            <SelectItem value="on_hold">On Hold</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    {errors.status && <p className="text-xs text-destructive mt-1">{errors.status}</p>}
                                </div>
                            </div>

                            <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Practice area *</Label>
                                    <Select
                                        value={data.practice_area}
                                        onValueChange={(v) => setData('practice_area', v)}
                                    >
                                        <SelectTrigger className="h-11">
                                            <SelectValue placeholder="Select area…" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="conveyancing">Conveyancing</SelectItem>
                                            <SelectItem value="family_law">Family Law</SelectItem>
                                            <SelectItem value="litigation">Litigation</SelectItem>
                                            <SelectItem value="employment">Employment</SelectItem>
                                            <SelectItem value="wills_probate">Wills &amp; Probate</SelectItem>
                                            <SelectItem value="corporate">Corporate</SelectItem>
                                            <SelectItem value="immigration">Immigration</SelectItem>
                                            <SelectItem value="criminal">Criminal</SelectItem>
                                            <SelectItem value="personal_injury">Personal Injury</SelectItem>
                                            <SelectItem value="discrimination">Discrimination</SelectItem>
                                            <SelectItem value="civil_litigation">Civil Litigation</SelectItem>
                                            <SelectItem value="sar">Subject access request (SAR)</SelectItem>
                                            <SelectItem value="custom">Custom</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    {errors.practice_area && <p className="text-xs text-destructive mt-1">{errors.practice_area}</p>}
                                    {data.practice_area === 'custom' && (
                                        <div className="space-y-2 pt-1">
                                            <Input
                                                value={data.custom_fields.custom_practice_area ?? ''}
                                                onChange={(e) => setCustomField('custom_practice_area', e.target.value)}
                                                placeholder="Enter custom practice area…"
                                                className="h-10"
                                            />
                                            {(errors as any)['custom_fields.custom_practice_area'] && (
                                                <p className="text-xs text-destructive mt-1">{(errors as any)['custom_fields.custom_practice_area']}</p>
                                            )}
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Responsible User *</Label>
                                    {!canManageAssignment && (
                                        <p className="text-xs text-muted-foreground">You open the matter for yourself — a firm admin assigns the team.</p>
                                    )}
                                    <Select
                                        value={data.responsible_user_id}
                                        onValueChange={(v) => setData('responsible_user_id', v)}
                                        disabled={!canManageAssignment}
                                    >
                                        <SelectTrigger className="h-11">
                                            <SelectValue placeholder="Assign to…" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {users.map((u) => (
                                                <SelectItem key={u.id} value={u.id}>{u.full_name}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {errors.responsible_user_id && <p className="text-xs text-destructive mt-1">{errors.responsible_user_id}</p>}
                                </div>

                                {canManageAssignment && (
                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Additional Team <span className="font-normal text-muted-foreground">(responsible user is always assigned)</span></Label>
                                    <div className="space-y-1.5 rounded-lg border border-border/60 bg-muted/20 p-3">
                                        {users.filter((u) => u.id !== data.responsible_user_id).map((u) => (
                                            <label key={u.id} className="flex cursor-pointer items-center gap-2.5 text-sm">
                                                <input
                                                    type="checkbox"
                                                    className="h-4 w-4 rounded accent-primary"
                                                    checked={data.assignee_ids.includes(u.id)}
                                                    onChange={(e) => setData('assignee_ids',
                                                        e.target.checked
                                                            ? [...data.assignee_ids, u.id]
                                                            : data.assignee_ids.filter((id: string) => id !== u.id)
                                                    )}
                                                />
                                                <span>{u.full_name}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                                )}
                            </div>

                            <Separator />

                            {/* Fee arrangement is matter setup, not firm finances. */}
                            <div className="space-y-4">
                                <h3 className="text-sm font-semibold text-foreground">Fee Arrangement</h3>

                                <div className="space-y-3">
                                    <Label className="text-sm font-medium">Billing type *</Label>
                                    <Select
                                        value={data.fee_arrangement}
                                        onValueChange={(v) => setData('fee_arrangement', v)}
                                    >
                                        <SelectTrigger className="h-11">
                                            <SelectValue placeholder="Select…" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="hourly_rate">Hourly Rate</SelectItem>
                                            <SelectItem value="fixed_fee">Fixed Fee</SelectItem>
                                            <SelectItem value="contingency">Contingency</SelectItem>
                                            <SelectItem value="retainer">Retainer</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    {errors.fee_arrangement && <p className="text-xs text-destructive mt-1">{errors.fee_arrangement}</p>}
                                    {data.fee_arrangement && FEE_ARRANGEMENT_HINTS[data.fee_arrangement] && (
                                        <p className="flex items-start gap-1.5 text-xs text-muted-foreground">
                                            <Info className="h-3.5 w-3.5 mt-0.5 shrink-0" />
                                            {FEE_ARRANGEMENT_HINTS[data.fee_arrangement]}
                                        </p>
                                    )}
                                </div>

                                {/* Hourly Rate sub-fields */}
                                {data.fee_arrangement === 'hourly_rate' && (
                                    <div className="rounded-lg border bg-muted/30 p-4 space-y-4">
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Default hourly rate (£)</Label>
                                            <Input
                                                type="number"
                                                min="0"
                                                step="0.01"
                                                placeholder="e.g. 250.00"
                                                value={data.custom_fields.hourly_rate}
                                                onChange={(e) => setCustomField('hourly_rate', e.target.value)}
                                                className="h-10"
                                            />
                                            <p className="text-xs text-muted-foreground">This rate will be pre-filled when logging time for this matter.</p>
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Fee notes</Label>
                                            <Textarea
                                                rows={2}
                                                placeholder="e.g. Senior partner rate applies for court hearings…"
                                                value={data.custom_fields.fee_notes}
                                                onChange={(e) => setCustomField('fee_notes', e.target.value)}
                                                className="resize-none text-sm"
                                            />
                                        </div>
                                    </div>
                                )}

                                {/* Fixed Fee sub-fields */}
                                {data.fee_arrangement === 'fixed_fee' && (
                                    <div className="rounded-lg border bg-muted/30 p-4 space-y-4">
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Agreed fixed fee (£)</Label>
                                            <Input
                                                type="number"
                                                min="0"
                                                step="0.01"
                                                placeholder="e.g. 1500.00"
                                                value={data.custom_fields.fixed_amount}
                                                onChange={(e) => setCustomField('fixed_amount', e.target.value)}
                                                className="h-10"
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Fee notes</Label>
                                            <Textarea
                                                rows={2}
                                                placeholder="e.g. Excludes disbursements and VAT…"
                                                value={data.custom_fields.fee_notes}
                                                onChange={(e) => setCustomField('fee_notes', e.target.value)}
                                                className="resize-none text-sm"
                                            />
                                        </div>
                                    </div>
                                )}

                                {/* Contingency sub-fields */}
                                {data.fee_arrangement === 'contingency' && (
                                    <div className="rounded-lg border bg-muted/30 p-4 space-y-4">
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Contingency percentage (%)</Label>
                                            <Input
                                                type="number"
                                                min="0"
                                                max="100"
                                                step="0.1"
                                                placeholder="e.g. 25"
                                                value={data.custom_fields.contingency_percentage}
                                                onChange={(e) => setCustomField('contingency_percentage', e.target.value)}
                                                className="h-10"
                                            />
                                            <p className="text-xs text-muted-foreground">Percentage of the recovered amount payable as fee.</p>
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Fee notes</Label>
                                            <Textarea
                                                rows={2}
                                                placeholder="e.g. No win, no fee — CFA terms apply…"
                                                value={data.custom_fields.fee_notes}
                                                onChange={(e) => setCustomField('fee_notes', e.target.value)}
                                                className="resize-none text-sm"
                                            />
                                        </div>
                                    </div>
                                )}

                                {/* Retainer sub-fields */}
                                {data.fee_arrangement === 'retainer' && (
                                    <div className="rounded-lg border bg-muted/30 p-4 space-y-4">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label className="text-sm font-medium">Initial retainer amount (£)</Label>
                                                <Input
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    placeholder="e.g. 2000.00"
                                                    value={data.custom_fields.retainer_amount}
                                                    onChange={(e) => setCustomField('retainer_amount', e.target.value)}
                                                    className="h-10"
                                                />
                                            </div>
                                            <div className="space-y-2">
                                                <Label className="text-sm font-medium">Replenishment threshold (£)</Label>
                                                <Input
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    placeholder="e.g. 500.00"
                                                    value={data.custom_fields.retainer_replenish}
                                                    onChange={(e) => setCustomField('retainer_replenish', e.target.value)}
                                                    className="h-10"
                                                />
                                                <p className="text-xs text-muted-foreground">Top up retainer when balance falls below this amount.</p>
                                            </div>
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Fee notes</Label>
                                            <Textarea
                                                rows={2}
                                                placeholder="e.g. Monthly retainer reviewed quarterly…"
                                                value={data.custom_fields.fee_notes}
                                                onChange={(e) => setCustomField('fee_notes', e.target.value)}
                                                className="resize-none text-sm"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>

                            <Separator />

                            {/* ── Court / Case details ── */}
                            <div className="space-y-4">
                                <h3 className="text-sm font-semibold text-foreground">Court &amp; Case Details <span className="font-normal text-muted-foreground">(optional)</span></h3>
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="court" className="text-sm font-medium">Court / Tribunal</Label>
                                        <Input
                                            id="court"
                                            value={data.court}
                                            onChange={(e) => setData('court', e.target.value)}
                                            placeholder="e.g. Dublin Circuit Court"
                                            className="h-10"
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="court_reference" className="text-sm font-medium">Court reference number</Label>
                                        <Input
                                            id="court_reference"
                                            value={data.court_reference}
                                            onChange={(e) => setData('court_reference', e.target.value)}
                                            placeholder="e.g. 2025/1234"
                                            className="h-10"
                                        />
                                    </div>
                                </div>
                            </div>

                            <Separator />

                            <div className="space-y-4">
                                <h3 className="text-sm font-semibold text-foreground">Other parties <span className="font-normal text-muted-foreground">(optional)</span></h3>
                                <p className="text-xs text-muted-foreground">Other parties, respondents, employers and the other side’s solicitor. They are included in the conflict check.</p>
                                {data.other_parties.map((party, index) => (
                                    <div key={index} className="grid grid-cols-1 gap-3 sm:grid-cols-2 rounded-lg border border-border/60 p-3">
                                        <div className="space-y-2 sm:col-span-2">
                                            <Label className="text-sm font-medium">Name</Label>
                                            <Input value={party.name} onChange={(e) => {
                                                const next = [...data.other_parties];
                                                next[index] = { ...party, name: e.target.value };
                                                setData('other_parties', next);
                                            }} className="h-10" />
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Type</Label>
                                            <Select value={party.type} onValueChange={(v) => {
                                                const next = [...data.other_parties];
                                                next[index] = { ...party, type: v as 'individual' | 'company' };
                                                setData('other_parties', next);
                                            }}>
                                                <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="individual">Individual</SelectItem>
                                                    <SelectItem value="company">Company</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Role</Label>
                                            <Select value={party.role} onValueChange={(v) => {
                                                const next = [...data.other_parties];
                                                next[index] = { ...party, role: v };
                                                setData('other_parties', next);
                                            }}>
                                                <SelectTrigger className="h-10"><SelectValue /></SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="opponent">Other Party</SelectItem>
                                                    <SelectItem value="respondent">Respondent</SelectItem>
                                                    <SelectItem value="employer">Employer</SelectItem>
                                                    <SelectItem value="other_side_solicitor">Other side’s solicitor</SelectItem>
                                                    <SelectItem value="related_party">Related party</SelectItem>
                                                    <SelectItem value="other">Other</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="space-y-2">
                                            <Label className="text-sm font-medium">Company number</Label>
                                            <Input value={party.company_number} onChange={(e) => {
                                                const next = [...data.other_parties];
                                                next[index] = { ...party, company_number: e.target.value };
                                                setData('other_parties', next);
                                            }} className="h-10" />
                                        </div>
                                        <div className="space-y-2 sm:col-span-2">
                                            <Label className="text-sm font-medium">Notes</Label>
                                            <Textarea value={party.notes} rows={2} onChange={(e) => {
                                                const next = [...data.other_parties];
                                                next[index] = { ...party, notes: e.target.value };
                                                setData('other_parties', next);
                                            }} className="text-sm" />
                                        </div>
                                        <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => setData('other_parties', data.other_parties.filter((_, i) => i !== index))}>
                                            Remove
                                        </Button>
                                    </div>
                                ))}
                                <Button type="button" variant="outline" size="sm" onClick={() => setData('other_parties', [...data.other_parties, { name: '', type: 'individual', role: 'opponent', company_number: '', notes: '' }])}>
                                    <Plus className="h-4 w-4 mr-1" />
                                    Add other party
                                </Button>
                            </div>

                            <Separator />

                            <div className="space-y-3 rounded-xl border border-border/60 bg-muted/20 p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <div>
                                        <h3 className="text-sm font-semibold text-foreground">Conflict check</h3>
                                        <p className="text-xs text-muted-foreground mt-1">
                                            Searches this firm’s contacts and matters. You can create the matter now and check later, or add a note if you have reviewed a possible match.
                                        </p>
                                    </div>
                                    <Button type="button" variant="outline" size="sm" disabled={precheckBusy} onClick={async () => {
                                        const clientName = clientMode === 'new'
                                            ? (data.new_client.type === 'company' ? data.new_client.name : composeQuickName(data.new_client.prefix, data.new_client.first_name, data.new_client.middle_name, data.new_client.last_name, data.new_client.type))
                                            : (selectedClient?.full_name || selectedClient?.name || '');
                                        const subjects = [
                                            clientName.trim() ? {
                                                name: clientName.trim(),
                                                role: 'client',
                                                type: (clientMode === 'new' ? data.new_client.type : selectedClient?.type) === 'company' ? 'company' : 'individual',
                                                email: clientMode === 'new' ? data.new_client.email : (selectedClient?.email ?? ''),
                                                phone: clientMode === 'new' ? data.new_client.phone : (selectedClient?.phone ?? ''),
                                                contact_id: clientMode === 'existing' ? selectedClient?.id : undefined,
                                            } : null,
                                            ...data.other_parties.filter((party) => party.name.trim() !== '').map((party) => ({
                                                name: party.name.trim(),
                                                role: party.role,
                                                type: party.type,
                                                company_number: party.company_number,
                                            })),
                                        ].filter(Boolean);
                                        if (subjects.length === 0) {
                                            setPrecheckError('Enter the client or another party before running the check.');
                                            return;
                                        }
                                        setPrecheckBusy(true);
                                        setPrecheckError(null);
                                        try {
                                            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? '';
                                            const res = await fetch('/conflict-checks/precheck', {
                                                method: 'POST',
                                                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
                                                body: JSON.stringify({ contact_id: clientMode === 'existing' ? selectedClient?.id ?? null : null, subjects }),
                                            });
                                            const payload = await res.json().catch(() => null);
                                            if (!res.ok || !payload?.conflict_check) {
                                                setPrecheckError(payload?.message || 'The conflict check could not be run.');
                                                return;
                                            }
                                            setPrecheck({
                                                id: payload.conflict_check.id,
                                                result: payload.conflict_check.result,
                                                summary: payload.summary,
                                                matches: payload.conflict_check.matches ?? [],
                                            });
                                            setData('conflict_check_id', payload.conflict_check.id);
                                        } catch {
                                            setPrecheckError('The conflict check could not be run. Please try again.');
                                        } finally {
                                            setPrecheckBusy(false);
                                        }
                                    }}>
                                        {precheckBusy ? 'Checking…' : 'Run conflict check'}
                                    </Button>
                                </div>
                                {precheck && (
                                    <div className={`rounded-lg border p-3 space-y-2 ${precheck.result === 'clear' ? 'border-emerald-200 bg-emerald-50 text-emerald-950' : 'border-amber-200 bg-amber-50 text-amber-950'}`}>
                                        <p className="text-sm font-semibold">{precheck.summary}</p>
                                        {precheck.matches.length === 0 && <p className="text-sm">Nothing in this firm’s contacts or matters matched.</p>}
                                        {precheck.matches.map((match) => (
                                            <div key={`${match.kind}-${match.record_id}`} className="text-sm">
                                                <p className="font-medium">{match.label}{match.detail ? ` · ${match.detail}` : ''}</p>
                                                <ul className="mt-1 list-disc pl-4 text-xs">
                                                    {match.reasons.map((reason) => <li key={reason}>{reason}</li>)}
                                                </ul>
                                            </div>
                                        ))}
                                    </div>
                                )}
                                <div className="space-y-2">
                                    <Label htmlFor="conflict_note" className="text-sm font-medium">Note or outcome <span className="font-normal text-muted-foreground">(optional)</span></Label>
                                    <Textarea id="conflict_note" value={data.conflict_note} onChange={(e) => setData('conflict_note', e.target.value)} rows={2} placeholder="For example: checked later, or why a possible match is not a conflict." className="text-sm" />
                                </div>
                                {precheckError && <p className="text-sm text-destructive">{precheckError}</p>}
                                {errors.conflict_check_id && <p className="text-xs text-destructive">{errors.conflict_check_id}</p>}
                            </div>

                            <div className="space-y-3">
                                <h3 className="text-sm font-semibold text-foreground">Starter pack <span className="font-normal text-muted-foreground">(optional)</span></h3>
                                <p className="text-xs text-muted-foreground">Add a standard UK checklist of tasks and key dates, or skip this. You can also add a pack later on the matter.</p>
                                <Select value={data.starter_pack || 'none'} onValueChange={(v) => setData('starter_pack', v === 'none' ? '' : v)}>
                                    <SelectTrigger className="h-11"><SelectValue placeholder="Skip starter pack" /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">Skip — no starter pack</SelectItem>
                                        {Object.entries(starterPacks).map(([key, label]) => (
                                            <SelectItem key={key} value={key}>{label}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="flex gap-3 justify-end pt-4">
                                <Button type="button" variant="outline" asChild>
                                    <Link href="/matters">Cancel</Link>
                                </Button>
                                <Button type="submit" disabled={processing || (clientMode === 'existing' && !selectedClientId) || (clientMode === 'new' && data.new_client.type === 'individual' && !data.new_client.last_name) || (clientMode === 'new' && data.new_client.type === 'company' && !data.new_client.name)}>
                                    {processing ? 'Creating…' : 'Create matter'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>

            {/* Quick-create contact modal */}
            <Dialog open={contactModalOpen} onOpenChange={setContactModalOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New contact</DialogTitle>
                        <DialogDescription>Create a contact and link it as the client for this matter.</DialogDescription>
                    </DialogHeader>

                    <div className="space-y-5">
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">Type</Label>
                            <Select
                                value={newContact.type}
                                onValueChange={(v) => setNewContact((p) => ({ ...p, type: v as any }))}
                            >
                                <SelectTrigger className="h-11">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="individual">Individual</SelectItem>
                                    <SelectItem value="company">Company</SelectItem>
                                    <SelectItem value="other_party">Other Party</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        {newContact.type === 'company' ? (
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Company Name *</Label>
                                <Input
                                    value={newContact.name}
                                    onChange={(e) => setNewContact((p) => ({ ...p, name: e.target.value }))}
                                    className="h-11"
                                    placeholder="Company name"
                                />
                            </div>
                        ) : (
                            <>
                                <div className="grid grid-cols-4 gap-2">
                                    <div className="space-y-2">
                                        <Label className="text-sm font-medium">Prefix</Label>
                                        <Select
                                            value={newContact.prefix}
                                            onValueChange={(v) => setNewContact((p) => ({ ...p, prefix: v }))}
                                        >
                                            <SelectTrigger className="h-11">
                                                <SelectValue placeholder="—" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {PREFIX_OPTIONS.map((p) => (
                                                    <SelectItem key={p} value={p}>{p}</SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-2 col-span-3">
                                        <Label className="text-sm font-medium">First Name *</Label>
                                        <Input
                                            value={newContact.first_name}
                                            onChange={(e) => setNewContact((p) => ({ ...p, first_name: e.target.value }))}
                                            className="h-11"
                                            placeholder="First name"
                                        />
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-2">
                                    <div className="space-y-2">
                                        <Label className="text-sm font-medium">Middle Name</Label>
                                        <Input
                                            value={newContact.middle_name}
                                            onChange={(e) => setNewContact((p) => ({ ...p, middle_name: e.target.value }))}
                                            className="h-11"
                                            placeholder="Middle name"
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label className="text-sm font-medium">Last Name{newContact.type === 'individual' ? ' *' : ''}</Label>
                                        <Input
                                            value={newContact.last_name}
                                            onChange={(e) => setNewContact((p) => ({ ...p, last_name: e.target.value }))}
                                            className="h-11"
                                            placeholder="Last name"
                                        />
                                    </div>
                                </div>
                            </>
                        )}

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Email</Label>
                                <Input
                                    value={newContact.email}
                                    onChange={(e) => setNewContact((p) => ({ ...p, email: e.target.value }))}
                                    className="h-11"
                                    placeholder="name@example.com"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Secondary Email</Label>
                                <Input
                                    value={newContact.email_secondary}
                                    onChange={(e) => setNewContact((p) => ({ ...p, email_secondary: e.target.value }))}
                                    className="h-11"
                                    placeholder="name@example.com"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Phone</Label>
                                <Input
                                    value={newContact.phone}
                                    onChange={(e) => setNewContact((p) => ({ ...p, phone: e.target.value }))}
                                    className="h-11"
                                    placeholder="Phone number"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Secondary Phone</Label>
                                <Input
                                    value={newContact.phone_secondary}
                                    onChange={(e) => setNewContact((p) => ({ ...p, phone_secondary: e.target.value }))}
                                    className="h-11"
                                    placeholder="Phone number"
                                />
                            </div>
                        </div>

                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Address</Label>
                                <Input
                                    value={newContact.address.line1}
                                    onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, line1: e.target.value } }))}
                                    className="h-11 mb-2"
                                    placeholder="Address Line 1"
                                />
                                <Input
                                    value={newContact.address.line2}
                                    onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, line2: e.target.value } }))}
                                    className="h-11 mb-2"
                                    placeholder="Address Line 2"
                                />
                                <div className="grid grid-cols-3 gap-2">
                                    <Input
                                        value={newContact.address.city}
                                        onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, city: e.target.value } }))}
                                        className="h-11"
                                        placeholder="City"
                                    />
                                    <Input
                                        value={newContact.address.county}
                                        onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, county: e.target.value } }))}
                                        className="h-11"
                                        placeholder="County"
                                    />
                                    <Input
                                        value={newContact.address.postcode}
                                        onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, postcode: e.target.value } }))}
                                        className="h-11"
                                        placeholder="Postcode"
                                    />
                                </div>
                                <Input
                                    value={newContact.address.country}
                                    onChange={(e) => setNewContact((p) => ({ ...p, address: { ...p.address, country: e.target.value } }))}
                                    className="h-11"
                                    placeholder="Country"
                                />
                            </div>

                        {contactConflict && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950 space-y-2">
                                <p className="font-medium">{contactConflict.result_label}</p>
                                {contactConflict.matches?.map((match) => (
                                    <p key={match.label}>{match.label}: {match.reasons.join('. ')}</p>
                                ))}
                                {canClearConflicts && contactConflict.result === 'conflict_found' && (
                                    <div className="space-y-2">
                                        <Textarea value={contactConflictReason} onChange={(e) => setContactConflictReason(e.target.value)} rows={2} placeholder="Written reason" className="bg-background text-sm" />
                                        <Button type="button" size="sm" disabled={contactSaving || contactConflictReason.trim().length < 10} onClick={async () => {
                                            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
                                            const res = await fetch(`/conflict-checks/${contactConflict.id}/review`, {
                                                method: 'POST',
                                                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
                                                body: JSON.stringify({ decision: 'reviewed_and_cleared', reason: contactConflictReason.trim() }),
                                            });
                                            if (res.ok) {
                                                await saveNewContact(contactConflict.id);
                                            }
                                        }}>
                                            Reviewed and cleared — save contact
                                        </Button>
                                    </div>
                                )}
                                {contactConflict.result === 'conflict_found' && !canClearConflicts && (
                                    <p>A partner must review this before the client can be added.</p>
                                )}
                            </div>
                        )}
                        {contactModalError && <p className="text-sm text-destructive">{contactModalError}</p>}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setContactModalOpen(false)} disabled={contactSaving}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={() => saveNewContact()} disabled={contactSaving || (newContact.type === 'company' ? !newContact.name.trim() : !newContact.first_name.trim() || (newContact.type === 'individual' && !newContact.last_name.trim()))}>
                            {contactSaving ? 'Saving…' : 'Save contact'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
