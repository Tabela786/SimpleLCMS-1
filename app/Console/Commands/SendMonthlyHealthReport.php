<?php

namespace App\Console\Commands;

use App\Models\Firm;
use App\Services\Compliance\HealthCheckMailer;
use App\Services\Compliance\HealthCheckScanner;
use App\Services\Compliance\MonthlyHealthReportBuilder;
use Illuminate\Console\Command;

class SendMonthlyHealthReport extends Command
{
    protected $signature = 'app:health-check-monthly';

    protected $description = 'Build the monthly compliance report and email it to partners and the COFA';

    public function handle(HealthCheckScanner $scanner, MonthlyHealthReportBuilder $builder, HealthCheckMailer $mailer): int
    {
        foreach (Firm::query()->orderBy('name')->get() as $firm) {
            $scanner->scan($firm);
            $report = $builder->persist($firm);
            $mailer->queueMonthly($firm, $report);
        }

        $this->info('Monthly compliance reports queued.');

        return self::SUCCESS;
    }
}
