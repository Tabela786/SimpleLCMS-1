export interface Firm {
    id: string;
    name: string;
    slug: string;
    plan: 'starter' | 'professional' | 'enterprise';
    vat_number: string | null;
    sra_number: string | null;
    company_number: string | null;
    logo_path: string | null;
    signature_path: string | null;
    subscription_status: 'trial' | 'active' | 'past_due' | 'cancelled';
    trial_ends_at: string | null;
    address_line1: string | null;
    address_line2: string | null;
    city: string | null;
    county: string | null;
    postcode: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    timezone: string;
    default_hourly_rate: number;
    invoice_prefix: string;
    matter_prefix?: string | null;
    matter_reference_format?: string | null;
    invoice_sequence: number;
    vat_rate: number;
    vat_registered?: boolean;
    payment_terms_days: number;
    file_retention_years?: number;
    client_update_interval_days?: number;
    invoice_reminders_enabled: boolean;
    invoice_from_email?: string | null;
    bank_name: string | null;
    bank_sort_code: string | null;
    bank_account_number: string | null;
    bank_account_name: string | null;
    bank_iban: string | null;
    bank_swift_code: string | null;
    payment_instructions: string | null;
    settings?: {
        allow_client_payment_self_approval?: boolean;
    } | null;
}

export interface User {
    id: string;
    firm_id: string;
    full_name: string;
    email: string;
    role: 'super_admin' | 'firm_admin' | 'admin' | 'solicitor' | 'lawyer' | 'barrister' | 'paralegal' | 'secretary' | 'clerk' | 'consultant' | 'administrator' | 'manager' | 'accounts';
    roles?: string[];
    permissions?: string[];
    phone: string | null;
    rate_per_hour: number | null;
    totp_enabled: boolean;
    is_active: boolean;
    last_login_at: string | null;
    avatar_url: string | null;
    firm?: Pick<Firm, 'id' | 'name' | 'logo_path' | 'plan' | 'vat_rate' | 'invoice_prefix'> & { logo_url?: string | null };
    can_view_health_report?: boolean;
    can_view_sra_audit_ready?: boolean;
    sra_audit_ready_enabled?: boolean;
}

export interface Contact {
    id: string;
    firm_id: string;
    type: 'individual' | 'company' | 'other_party';
    reference?: string | null;
    prefix: string | null;
    first_name: string | null;
    middle_name: string | null;
    last_name: string | null;
    name: string;
    full_name?: string;
    email: string | null;
    email_secondary: string | null;
    phone: string | null;
    phone_secondary: string | null;
    company_number: string | null;
    contact_person_name: string | null;
    contact_person_email: string | null;
    contact_person_phone: string | null;
    lead_status: 'enquiry' | 'consultation_booked' | 'engaged' | 'matter_opened' | 'declined' | null;
    gdpr_consent_at: string | null;
    created_at: string;
    address?: {
        line1?: string;
        line2?: string;
        city?: string;
        county?: string;
        postcode?: string;
        country?: string;
    };
    national_insurance_number?: string | null;
    dob?: string | null;
    source?: string | null;
    source_detail?: string | null;
    tags?: string[] | null;
    matters?: Matter[];
}

export interface Matter {
    id: string;
    firm_id: string;
    matter_number: string;
    name: string;
    description: string | null;
    status: 'open' | 'pending_court_date' | 'awaiting_client' | 'awaiting_opponent' | 'on_hold' | 'closed' | 'archived' | 'actively_progressing' | 'reviewing' | 'being_worked' | 'in_progress' | 'in_review' | 'awaiting_response' | 'awaiting_third_party' | 'awaiting_respondent_solicitors' | 'awaiting_claimant_solicitors';
    priority: 'low' | 'medium' | 'high';
    practice_area: 'conveyancing' | 'family_law' | 'litigation' | 'employment' | 'wills_probate' | 'corporate' | 'immigration' | 'criminal' | 'personal_injury' | 'discrimination' | 'civil_litigation' | 'sar' | 'custom';
    starter_pack?: string | null;
    imported_via?: string | null;
    fee_arrangement: 'hourly_rate' | 'fixed_fee' | 'contingency' | 'retainer';
    responsible_user_id: string | null;
    opened_at: string | null;
    closed_at: string | null;
    responsible_user?: User;
    assignees?: { id: string; full_name: string }[];
    contacts?: Contact[];
    tasks?: Task[];
    notes?: Note[];
    time_entries?: TimeEntry[];
    expenses?: Expense[];
    invoices?: Invoice[];
    documents?: Document[];
    trust_entries?: TrustEntry[];
    trust_balance?: number;
    unbilled_time_value?: number;
    pivot?: {
        role?: string;
    };
    next_step?: string | null;
    next_step_due?: string | null;
    deadline?: string | null;
    next_deadline?: string | null;
    client_names?: string | null;
    hearing_date?: string | null;
    court?: string | null;
    court_reference?: string | null;
    created_at: string;
}

export interface Task {
    id: string;
    firm_id: string;
    matter_id: string | null;
    assignee_id: string | null;
    title: string;
    description: string | null;
    due_date: string | null;
    priority: 'high' | 'medium' | 'low';
    status: 'todo' | 'in_progress' | 'review' | 'done';
    completed_at: string | null;
    assignee?: User;
}

export interface Invoice {
    id: string;
    firm_id: string;
    matter_id: string;
    invoice_number: string | null;
    status: 'draft' | 'approved' | 'sent' | 'partial' | 'paid' | 'written_off' | 'cancelled' | 'credited';
    subtotal: number;
    vat_amount: number;
    vat_rate: number;
    total: number;
    discount_amount: number;
    discount_reason?: string | null;
    due_date: string | null;
    sent_at: string | null;
    paid_at: string | null;
    last_emailed_at?: string | null;
    last_emailed_to?: string | null;
    emails_sent_count?: number;
    created_at: string;
    notes?: string;
    amount_paid?: number;
    amount_outstanding?: number;
    matter?: Matter;
    lineItems?: InvoiceLineItem[];
    payments?: Payment[];
    emails?: InvoiceEmail[];
}

export interface InvoiceEmail {
    id: string;
    invoice_id: string;
    type: 'invoice' | 'reminder_manual' | 'reminder_due_soon' | 'reminder_due_today' | 'reminder_overdue_7' | 'reminder_overdue_14' | 'reminder_overdue_30' | 'payment_receipt';
    recipient_email: string;
    recipient_name: string | null;
    subject: string;
    message: string | null;
    status: 'queued' | 'sent' | 'failed' | 'ready_to_send' | 'not_sent';
    attempts: number;
    last_error: string | null;
    sent_at: string | null;
    declined_at?: string | null;
    created_at: string;
    payment?: { id: string; amount: number | string } | null;
    sent_by?: { id: string; full_name: string } | null;
    declined_by?: { id: string; full_name: string } | null;
}

export interface InvoiceLineItem {
    id: string;
    invoice_id: string;
    description: string;
    quantity: number;
    unit_rate: number;
    amount: number;
    vat_amount: number;
    type: 'time' | 'expense' | 'fixed';
}

export interface Payment {
    id: string;
    firm_id: string;
    invoice_id: string;
    amount: number;
    method: 'cash' | 'cheque' | 'bank_transfer' | 'stripe_card' | 'stripe_sepa';
    stripe_charge_id: string | null;
    paid_at: string;
    notes: string | null;
}

export interface TimeEntry {
    id: string;
    firm_id: string;
    matter_id: string;
    user_id: string;
    date: string;
    description: string | null;
    duration_minutes: number;
    duration_formatted?: string;
    rate: number;
    amount: number;
    billable: boolean;
    billed: boolean;
    is_locked: boolean;
    activity_type: 'advising' | 'drafting' | 'research' | 'court_attendance' | 'travel' | 'telephone' | 'correspondence' | 'meeting' | 'other';
    invoice_id: string | null;
    matter?: Matter;
    user?: User;
}

export interface Expense {
    id: string;
    firm_id: string;
    matter_id: string;
    user_id?: string;
    date: string;
    vendor?: string | null;
    description: string;
    amount: number;
    vat_amount?: number | null;
    vatable?: boolean;
    category?: string | null;
    billable: boolean;
    billed: boolean;
    invoice_id: string | null;
    matter?: Matter;
    user?: User;
}

export interface Document {
    id: string;
    firm_id: string;
    matter_id: string;
    uploaded_by_id: string;
    parent_id: string | null;
    name: string;
    original_name: string | null;
    folder: string | null;
    version: number | null;
    mime_type: string | null;
    size_bytes: number | null;
    is_client_visible: boolean;
    is_signed: boolean;
    signed_at: string | null;
    created_at?: string;
    uploadedBy?: User;
}

export interface TrustEntry {
    id: string;
    firm_id: string;
    matter_id: string;
    type: 'receipt' | 'disbursement' | 'transfer';
    amount: number;
    description: string | null;
    date: string;
    reference: string | null;
    balance_after: number;
}

export interface FinancialTransaction {
    id: string;
    firm_id: string;
    matter_id: string;
    transaction_date: string;
    reference: string | null;
    narrative: string;
    transaction_type: 'client_receipt' | 'client_payment' | 'client_to_office_transfer' | 'reversal';
    reversal_of_id: string | null;
    created_by: string;
    amount?: string | null;
    approval_status?: 'posted' | 'awaiting_approval' | 'rejected';
    payee_kind?: 'client' | 'third_party' | 'refund' | null;
    created_at?: string | null;
    approved_at?: string | null;
    self_approved?: boolean;
    self_approval_reason?: string | null;
    rejected_at?: string | null;
    rejection_reason?: string | null;
    creator?: Pick<User, 'id' | 'full_name'> | null;
    approver?: Pick<User, 'id' | 'full_name'> | null;
    rejector?: Pick<User, 'id' | 'full_name'> | null;
}

export interface LedgerPosting {
    id: string;
    firm_id: string;
    transaction_id: string;
    matter_id: string;
    account_type: 'matter_client' | 'matter_business' | 'cash_sheet_client' | 'cash_sheet_business';
    entry_type: 'debit' | 'credit';
    amount: string;
    value_date: string;
    balance_after: string | null;
    transaction?: FinancialTransaction;
    matter?: Pick<Matter, 'id' | 'name' | 'matter_number'>;
}

export interface BankReconciliation {
    id: string;
    firm_id: string;
    as_at_date: string;
    reconciliation_date: string;
    paper_statement_balance: string;
    system_cash_sheet_balance: string;
    aggregate_client_ledger_balance: string;
    discrepancy: string;
    status: 'balanced' | 'discrepancy_found';
    workflow_status?: 'snapshot' | 'draft' | 'signed_off';
    notes: string | null;
    performer?: Pick<User, 'id' | 'full_name'>;
}

export interface Note {
    id: string;
    matter_id: string;
    user_id: string;
    body: string;
    type: 'note' | 'call_log' | 'email_log' | 'meeting_log';
    logged_at: string;
    user?: User;
}

export interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number;
    to: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    links: { url: string | null; label: string; active: boolean }[];
}

export interface ConflictMatch {
    kind: string;
    record_id: string;
    label: string;
    detail?: string;
    matched_on: string[];
    reasons: string[];
}

export interface ConflictCheckView {
    id: string;
    result: 'clear' | 'conflict_found' | 'reviewed_and_cleared' | 'conflict_confirmed';
    result_label: string;
    search_term: string;
    search_terms?: { subjects?: { name: string; role?: string; email?: string; phone?: string }[] };
    matches: ConflictMatch[];
    notes?: string | null;
    review_reason?: string | null;
    performed_at?: string | null;
    reviewed_at?: string | null;
    performed_by?: string | null;
    reviewed_by?: string | null;
    contact_id?: string | null;
    matter_id?: string | null;
    matter?: { id: string; matter_number: string; name: string } | null;
}

export interface OtherPartyView {
    id: string;
    name: string;
    type: 'individual' | 'company';
    role: string;
    role_label: string;
    company_number?: string | null;
    email?: string | null;
    phone?: string | null;
    postcode?: string | null;
    date_of_birth?: string | null;
    notes?: string | null;
}

export interface PageProps {
    [key: string]: unknown;
    auth: {
        user: User | null;
    };
    flash: {
        success: string | null;
        error: string | null;
        warning: string | null;
        conflict_check?: ConflictCheckView | null;
    };
    ziggy: {
        location: string;
        url: string;
        port: number | null;
        defaults: Record<string, unknown>;
        routes: Record<string, unknown>;
    };
    unreadNotificationsCount: number;
    sraAuditReadyAlert?: {
        show: boolean;
        status: string;
        message: string;
        href: string;
    } | null;
    theme: string;
    /** True when every user must set up two-step login before using the app. */
    twoFactorRequired: boolean;
    /** Running (or paused) timer, if any — shared on every response so the header pill follows it across pages. */
    activeTimer: {
        matter_id: string;
        matter_name: string;
        matter_number: string;
        started_at: string;
        activity_type: string;
        description?: string;
        paused_at?: string | null;
        total_paused_seconds?: number;
        rate?: number;
    } | null;
}
