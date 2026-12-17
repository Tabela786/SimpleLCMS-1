<?php

namespace App\Http\Controllers;

use App\Models\FinancialTransaction;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Support\ClientPaymentAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Second check before money leaves the client account. Approving posts the
 * ledger. Nothing here moves money at the bank.
 */
class ClientAccountPaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->canViewFinances(), 403);

        $with = [
            'matter:id,name,matter_number',
            'creator:id,full_name',
            'approver:id,full_name',
            'rejector:id,full_name',
        ];

        $selfOpen = $user->canApproveClientAccountPayments()
            && $user->firm?->allowsClientPaymentSelfApproval()
            && $user->firm->clientPaymentApproverCount() === 1;

        $awaiting = FinancialTransaction::awaitingFor($user)
            ->with($with)
            ->orderBy('created_at')
            ->get()
            ->map(fn (FinancialTransaction $txn) => $this->present($txn, $user, $selfOpen));

        $decided = $this->decidedQuery($user)
            ->with($with)
            ->orderByRaw('COALESCE(approved_at, rejected_at) DESC')
            ->limit(30)
            ->get()
            ->map(fn (FinancialTransaction $txn) => $this->present($txn, $user, $selfOpen));

        return Inertia::render('Ledger/AwaitingApproval', [
            'awaiting' => $awaiting,
            'decided' => $decided,
            'selfApprovalEnabled' => (bool) $user->firm?->allowsClientPaymentSelfApproval(),
            'soleApprover' => $user->canApproveClientAccountPayments()
                && $user->firm?->clientPaymentApproverCount() === 1,
        ]);
    }

    public function approve(Request $request, string $transaction): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->canViewFinances() && $user->canApproveClientAccountPayments(), 403);

        $txn = $this->findOutflow($user, $transaction);
        $request->validate([
            'self_approval_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $self = $txn->created_by === $user->id;
        if ($self) {
            $reason = trim((string) $request->input('self_approval_reason', ''));
            if (! $user->firm?->allowsClientPaymentSelfApproval()) {
                return back()->withErrors([
                    'self_approval_reason' => 'Someone else has to approve this. A payment out of the client account cannot be approved by the person who entered it.',
                ])->withInput();
            }
            if ($user->firm->clientPaymentApproverCount() !== 1) {
                return back()->withErrors([
                    'self_approval_reason' => 'Another authorised person must approve this payment.',
                ])->withInput();
            }
            if (mb_strlen($reason) < 10) {
                return back()->withErrors([
                    'self_approval_reason' => 'Write the reason you are approving your own payment. It is kept on the record and flagged.',
                ])->withInput();
            }

            $posted = $this->service($user)->postQueuedOutflow($txn, [
                'approved_by' => $user->id,
                'self_approved' => true,
                'self_approval_reason' => $reason,
            ]);

            ClientPaymentAudit::log('Self-approved a client account payment', $posted, $user, [
                'approved_by' => $user->id,
                'approved_by_name' => $user->full_name,
                'approved_at' => $posted->approved_at?->toIso8601String(),
                'self_approved' => true,
                'self_approval_reason' => $reason,
                'flagged' => true,
            ]);

            return back()->with('success', 'Approved by you and flagged. The payment is now on the ledger. No money has moved at the bank.');
        }

        $posted = $this->service($user)->postQueuedOutflow($txn, [
            'approved_by' => $user->id,
            'self_approved' => false,
        ]);

        ClientPaymentAudit::log('Approved a client account payment', $posted, $user, [
            'approved_by' => $user->id,
            'approved_by_name' => $user->full_name,
            'approved_at' => $posted->approved_at?->toIso8601String(),
            'self_approved' => false,
            'flagged' => false,
        ]);

        return back()->with('success', 'Approved. The payment is now on the ledger. No money has moved at the bank.');
    }

    public function reject(Request $request, string $transaction): RedirectResponse
    {
        $user = $request->user();
        $txn = $this->findOutflow($user, $transaction);
        $isCreator = $txn->created_by === $user->id;
        abort_unless($user->is_active && $user->canViewFinances() && ($isCreator || $user->canApproveClientAccountPayments()), 403);

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'rejection_reason.required' => 'Write the reason. It is kept on the payment.',
            'rejection_reason.min' => 'Write the reason. It is kept on the payment.',
        ]);

        $rejected = $this->service($user)->rejectQueuedOutflow($txn, $user->id, $validated['rejection_reason']);

        ClientPaymentAudit::log(
            $isCreator ? 'Withdrew a client account payment' : 'Rejected a client account payment',
            $rejected,
            $user,
            [
                'rejected_by' => $user->id,
                'rejected_by_name' => $user->full_name,
                'rejected_at' => $rejected->rejected_at?->toIso8601String(),
                'rejection_reason' => $rejected->rejection_reason,
            ],
        );

        return back()->with(
            'success',
            $isCreator
                ? 'Withdrawn. Nothing was taken from the client account.'
                : 'Rejected. Nothing was taken from the client account.',
        );
    }

    private function service(User $user): LedgerService
    {
        return new LedgerService($user->firm_id, $user->id);
    }

    private function findOutflow(User $user, string $id): FinancialTransaction
    {
        return FinancialTransaction::where('firm_id', $user->firm_id)
            ->whereIn('transaction_type', FinancialTransaction::CLIENT_OUTFLOW_TYPES)
            ->findOrFail($id);
    }

    private function decidedQuery(User $user)
    {
        $query = FinancialTransaction::query()
            ->where('firm_id', $user->firm_id)
            ->whereIn('transaction_type', FinancialTransaction::CLIENT_OUTFLOW_TYPES)
            ->where(function ($inner) {
                $inner->where('approval_status', 'rejected')
                    ->orWhere(function ($posted) {
                        $posted->where('approval_status', 'posted')->whereNotNull('approved_by');
                    });
            });

        if (! $user->isFirmAdmin() && ! $user->canApproveClientAccountPayments()) {
            $query->whereHas('matter', fn ($matter) => $matter->visibleTo($user));
        }

        return $query;
    }

    private function present(FinancialTransaction $txn, User $viewer, bool $selfOpen): array
    {
        $isCreator = $txn->created_by === $viewer->id;
        $canApproveRole = $viewer->canApproveClientAccountPayments();
        $waiting = $txn->approval_status === 'awaiting_approval';

        return [
            'id' => $txn->id,
            'label' => $txn->outflowLabel(),
            'transaction_type' => $txn->transaction_type,
            'payee_kind' => $txn->payee_kind,
            'accounts' => $txn->transaction_type === 'client_to_office_transfer' ? ['client', 'office'] : ['client'],
            'amount' => $txn->amount,
            'narrative' => $txn->narrative,
            'reference' => $txn->reference,
            'transaction_date' => $txn->transaction_date?->toDateString(),
            'approval_status' => $txn->approval_status,
            'created_at' => $txn->created_at?->toIso8601String(),
            'creator' => $txn->creator?->only(['id', 'full_name']),
            'approved_at' => $txn->approved_at?->toIso8601String(),
            'approver' => $txn->approver?->only(['id', 'full_name']),
            'rejected_at' => $txn->rejected_at?->toIso8601String(),
            'rejector' => $txn->rejector?->only(['id', 'full_name']),
            'rejection_reason' => $txn->rejection_reason,
            'self_approved' => (bool) $txn->self_approved,
            'self_approval_reason' => $txn->self_approval_reason,
            'matter' => $txn->matter?->only(['id', 'name', 'matter_number']),
            'can_approve' => $waiting && $canApproveRole && (! $isCreator || $selfOpen),
            'needs_reason' => $waiting && $isCreator && $selfOpen,
            'can_reject' => $waiting && ($isCreator || $canApproveRole),
            'reject_label' => $isCreator ? 'Withdraw' : 'Reject',
        ];
    }
}
