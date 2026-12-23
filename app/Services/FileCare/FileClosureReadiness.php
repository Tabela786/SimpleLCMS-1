<?php

namespace App\Services\FileCare;

use App\Models\Expense;
use App\Models\Matter;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\SraMatterReadiness;

/**
 * Green / amber / red snapshot used on the matter page and before close.
 * Client money that is not nil is always red and still blocks closure.
 */
class FileClosureReadiness
{
    public function __construct(
        private MatterClosureService $closure,
        private SraMatterReadiness $sra,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forMatter(Matter $matter, User $user): array
    {
        $balance = $this->closure->blockingBalance($matter);
        $moneyNil = bccomp($balance, '0.00', 2) === 0;
        $unbilledTime = TimeEntry::where('matter_id', $matter->id)->where('billable', true)->where('billed', false)->count();
        $unbilledExpenses = Expense::where('matter_id', $matter->id)->where('billed', false)->count();
        $openTasks = Task::where('matter_id', $matter->id)
            ->where('status', '!=', 'done')
            ->whereNull('completed_at')
            ->count();
        $sra = $this->sra->forMatter($matter);

        $items = [
            [
                'key' => 'client_money',
                'label' => 'Client account balance',
                'ok' => $moneyNil,
                'level' => $moneyNil ? 'green' : 'red',
                'detail' => $moneyNil
                    ? 'Client money on this matter is £0.00.'
                    : ($user->canViewFinances()
                        ? 'Client money is not nil (£'.number_format((float) $balance, 2).'). Under the SRA Accounts Rules this must be cleared before the file is closed.'
                        : 'Client money is not nil. Someone with finance access must clear the client ledger before this file can be closed.'),
            ],
            [
                'key' => 'unbilled',
                'label' => 'Unbilled time and disbursements',
                'ok' => $unbilledTime === 0 && $unbilledExpenses === 0,
                'level' => ($unbilledTime === 0 && $unbilledExpenses === 0) ? 'green' : 'amber',
                'detail' => ($unbilledTime === 0 && $unbilledExpenses === 0)
                    ? 'No unbilled time or disbursements are left on this matter.'
                    : $unbilledTime.' unbilled time '.($unbilledTime === 1 ? 'entry' : 'entries').' and '.$unbilledExpenses.' unbilled '.($unbilledExpenses === 1 ? 'disbursement' : 'disbursements').' are still on the file.',
            ],
            [
                'key' => 'open_tasks',
                'label' => 'Open tasks',
                'ok' => $openTasks === 0,
                'level' => $openTasks === 0 ? 'green' : 'amber',
                'detail' => $openTasks === 0
                    ? 'No open tasks remain.'
                    : $openTasks.' open '.($openTasks === 1 ? 'task remains' : 'tasks remain').' on this matter.',
            ],
            [
                'key' => 'conflict',
                'label' => 'Conflict check',
                'ok' => $sra['conflict_recorded'],
                'level' => $sra['conflict_recorded'] ? 'green' : 'amber',
                'detail' => $sra['conflict_recorded']
                    ? 'A conflict check is recorded on this matter.'
                    : 'No conflict check is recorded on this matter.',
            ],
            [
                'key' => 'aml',
                'label' => 'ID / AML check',
                'ok' => $sra['aml_recorded'],
                'level' => $sra['aml_recorded'] ? 'green' : 'amber',
                'detail' => $sra['aml_recorded']
                    ? 'An ID / AML check is recorded for the client.'
                    : 'No ID / AML check is recorded for the client.',
            ],
        ];

        $level = 'green';
        foreach ($items as $item) {
            if ($item['level'] === 'red') {
                $level = 'red';
                break;
            }
            if ($item['level'] === 'amber') {
                $level = 'amber';
            }
        }

        return [
            'level' => $level,
            'label' => match ($level) {
                'red' => 'Not ready to close',
                'amber' => 'Check before closing',
                default => 'Ready to close',
            },
            'items' => $items,
            'client_money_nil' => $moneyNil,
            'client_money_balance' => $user->canSeeMatterMoney($matter) ? $balance : null,
        ];
    }
}
