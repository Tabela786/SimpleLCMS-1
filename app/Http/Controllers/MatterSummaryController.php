<?php

namespace App\Http\Controllers;

use App\Models\Matter;
use App\Services\FileCare\MatterSummaryData;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MatterSummaryController extends Controller
{
    public function __construct(private MatterSummaryData $summary) {}

    public function show(Request $request, Matter $matter): Response
    {
        $this->authorize('view', $matter);

        activity()->causedBy($request->user())->performedOn($matter)->log('matter_summary_opened');

        return response()->view('matters.summary', [
            'forPdf' => false,
            'summary' => $this->summary->for($matter, $request->user()),
            'pdfUrl' => route('matters.summary.pdf', $matter),
        ]);
    }

    public function pdf(Request $request, Matter $matter): Response
    {
        $this->authorize('view', $matter);

        activity()->causedBy($request->user())->performedOn($matter)->log('matter_summary_downloaded');

        $pdf = Pdf::loadView('matters.summary', [
            'forPdf' => true,
            'summary' => $this->summary->for($matter, $request->user()),
            'pdfUrl' => null,
        ])->setPaper('a4');

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $matter->matter_number) ?: 'matter';

        return $pdf->download('matter-summary-'.$safe.'.pdf');
    }
}
