<?php

namespace App\Console\Commands;

use App\Models\Firm;
use App\Services\Compliance\HealthCheckMailer;
use App\Services\Compliance\HealthCheckScanner;
use Illuminate\Console\Command;

class SendWeeklyHealthCheck extends Command
{
    protected $signature = 'app:health-check-weekly';

    protected $description = 'Email each firm\'s chosen staff a weekly compliance summary';

    public function handle(HealthCheckScanner $scanner, HealthCheckMailer $mailer): int
    {
        foreach (Firm::query()->orderBy('name')->get() as $firm) {
            $scanner->scan($firm);
            $mailer->queueWeekly($firm);
        }

        $this->info('Weekly compliance summaries queued.');

        return self::SUCCESS;
    }
}
