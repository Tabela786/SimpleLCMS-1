<?php

namespace App\Services\Compliance\Checks;

use App\Models\Firm;
use App\Services\Compliance\Finding;

interface Check
{
    /**
     * @param  array<string, mixed>  $settings
     * @return list<Finding>
     */
    public function find(Firm $firm, array $settings): array;
}
