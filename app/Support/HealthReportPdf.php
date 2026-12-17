<?php

namespace App\Support;

use App\Models\Firm;
use Barryvdh\DomPDF\Facade\Pdf;

class HealthReportPdf
{
    /**
     * @param  array<string, mixed>  $report
     */
    public static function output(Firm $firm, array $report): string
    {
        return Pdf::loadView('compliance.monthly-report-pdf', [
            'firm' => $firm,
            'report' => $report,
        ])->setPaper('a4')->output();
    }
}
