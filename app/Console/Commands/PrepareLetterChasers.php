<?php

namespace App\Console\Commands;

use App\Services\MatterLetterService;
use Illuminate\Console\Command;

class PrepareLetterChasers extends Command
{
    protected $signature = 'app:prepare-letter-chasers';

    protected $description = 'Prepare chaser letters that are due. Does not send any email.';

    public function handle(MatterLetterService $letters): int
    {
        $count = $letters->prepareDueChasers();
        $this->info("Prepared {$count} chaser ".($count === 1 ? 'letter' : 'letters').'. None were sent.');

        return self::SUCCESS;
    }
}
