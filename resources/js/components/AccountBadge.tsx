import { cn, formatUkDate } from '@/lib/utils';

/** One colour pair already used for client and office money on the matter ledger. */
const STYLES = {
    client: 'border-emerald-200 bg-emerald-50 text-emerald-700',
    office: 'border-amber-200 bg-amber-50 text-amber-800',
} as const;

export function AccountBadge({ account }: { account: 'client' | 'office' }) {
    return (
        <span className={cn(
            'inline-flex items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium',
            STYLES[account],
        )}>
            {account === 'client' ? 'Client account' : 'Office account'}
        </span>
    );
}

export function AccountBadges({ accounts }: { accounts: Array<'client' | 'office'> }) {
    return (
        <span className="inline-flex flex-wrap items-center gap-1">
            {accounts.map((account) => <AccountBadge key={account} account={account} />)}
        </span>
    );
}

interface TrailProps {
    creator?: string | null;
    createdAt?: string | null;
    approver?: string | null;
    approvedAt?: string | null;
    rejector?: string | null;
    rejectedAt?: string | null;
    rejectionReason?: string | null;
    selfApproved?: boolean;
    selfApprovalReason?: string | null;
    withdrawn?: boolean;
    paymentDate?: string | null;
}

/** Who entered a client-account payment, who decided it, and why. */
export function ApprovalTrail({
    creator, createdAt, approver, approvedAt, rejector, rejectedAt,
    rejectionReason, selfApproved, selfApprovalReason, withdrawn, paymentDate,
}: TrailProps) {
    if (!creator && !approver && !rejector) return null;

    return (
        <div className="mt-1 space-y-0.5 text-xs text-muted-foreground">
            {paymentDate && <p>Payment date {formatUkDate(paymentDate)}</p>}
            {creator && createdAt && (
                <p>Entered by {creator} on {formatUkDate(createdAt, true)}</p>
            )}
            {approver && approvedAt && (
                <p>
                    Approved by {approver} on {formatUkDate(approvedAt, true)}
                    {selfApproved ? '. Flagged: the same person entered and approved this.' : ''}
                </p>
            )}
            {selfApproved && selfApprovalReason && <p>Reason: {selfApprovalReason}</p>}
            {rejector && (
                <p>
                    {withdrawn ? 'Withdrawn' : 'Rejected'} by {rejector}
                    {rejectedAt ? ` on ${formatUkDate(rejectedAt, true)}` : ''}
                </p>
            )}
            {rejectionReason && <p>Reason: {rejectionReason}</p>}
        </div>
    );
}
