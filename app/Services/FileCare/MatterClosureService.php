<?php

namespace App\Services\FileCare;

use App\Models\Matter;
use App\Models\MatterClosure;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * File cannot be closed until client money is nil (taken from the client
 * ledger, not from a tick) and the fee earner has confirmed the rest.
 * Matters already closed before this existed have no checklist row.
 */
class MatterClosureService
{
    /**
     * @return array{final_bill_settled: bool, documents_filed: bool, retention_until: string, client_money_balance: string}
     */
    public function validate(Request $request, Matter $matter, User $actor): array
    {
        $balance = $this->blockingBalance($matter);

        $validator = Validator::make($request->all(), [
            'final_bill_settled' => ['accepted'],
            'documents_filed' => ['accepted'],
            'retention_until' => ['nullable', 'date', 'after_or_equal:today'],
        ], [
            'final_bill_settled.accepted' => 'Confirm the final bill has been issued and paid, or written off.',
            'documents_filed.accepted' => 'Confirm the documents have been filed.',
            'retention_until.after_or_equal' => 'The destruction date cannot be in the past.',
            'retention_until.date' => 'Enter the destruction date as a date.',
        ]);

        $validator->after(function ($validator) use ($balance, $actor) {
            if (bccomp($balance, '0.00', 2) !== 0) {
                $validator->errors()->add('client_money', $this->moneyMessage($actor, $balance));
            }
        });

        $data = $validator->validate();
        $retention = filled($data['retention_until'] ?? null)
            ? Carbon::parse($data['retention_until'])->toDateString()
            : $matter->firm->defaultRetentionDate();

        return [
            'final_bill_settled' => true,
            'documents_filed' => true,
            'retention_until' => $retention,
            'client_money_balance' => $balance,
        ];
    }

    /**
     * Recheck under the caller's row lock. Throws if money arrived after the form was shown.
     */
    public function assertNil(Matter $matter, User $actor): string
    {
        $balance = $this->blockingBalance($matter);
        if (bccomp($balance, '0.00', 2) !== 0) {
            throw ValidationException::withMessages([
                'client_money' => $this->moneyMessage($actor, $balance),
            ]);
        }

        return $balance;
    }

    /**
     * @param  array{final_bill_settled: bool, documents_filed: bool, retention_until: string, client_money_balance?: string}  $checklist
     */
    public function record(Matter $matter, User $actor, array $checklist): MatterClosure
    {
        $balance = $this->assertNil($matter, $actor);

        $closure = MatterClosure::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'closed_by_user_id' => $actor->id,
            'closed_at' => $matter->closed_at ?? now(),
            'client_money_balance' => $balance,
            'final_bill_settled' => true,
            'documents_filed' => true,
            'retention_until' => $checklist['retention_until'],
        ]);

        activity()
            ->causedBy($actor)
            ->performedOn($matter)
            ->withProperties([
                'closure_id' => $closure->id,
                'retention_until' => $checklist['retention_until'],
                'client_money_balance' => $balance,
            ])
            ->log('matter_closed');

        return $closure;
    }

    public function blockingBalance(Matter $matter): string
    {
        $ledger = (new LedgerService($matter->firm_id, $matter->responsible_user_id ?: $matter->firm_id))
            ->clientBalance($matter->id);
        $trust = number_format((float) $matter->trust_balance, 2, '.', '');

        if (bccomp($ledger, '0.00', 2) !== 0) {
            return $ledger;
        }

        return $trust;
    }

    public function isNil(Matter $matter): bool
    {
        return bccomp($this->blockingBalance($matter), '0.00', 2) === 0;
    }

    private function moneyMessage(User $actor, string $balance): string
    {
        if ($actor->canViewFinances()) {
            return 'Client money on this matter is not nil (£'.number_format((float) $balance, 2).'). Transfer or return it before the file can be closed.';
        }

        return 'Client money on this matter is not nil. Someone with finance access must clear the client ledger before this file can be closed.';
    }
}
