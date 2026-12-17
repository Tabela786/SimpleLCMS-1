<?php

namespace App\Console\Commands;

use App\Models\Firm;
use App\Services\Compliance\HealthCheckMailer;
use App\Services\Compliance\HealthCheckScanner;
use Illuminate\Console\Command;

class ScanHealthCheck extends Command
{
    protected $signature = 'app:health-check-scan';

    protected $description = 'Look over each firm\'s records and email staff about new serious problems';

    public function handle(HealthCheckScanner $scanner, HealthCheckMailer $mailer): int
    {
        $firms = Firm::query()->orderBy('name')->get();
        foreach ($firms as $firm) {
            $scanner->scan($firm);
            $mailer->queueSerious($firm);
        }

        $this->info('Health check scanned '.$firms->count().' '.($firms->count() === 1 ? 'firm' : 'firms').'.');

        return self::SUCCESS;
    }
}
