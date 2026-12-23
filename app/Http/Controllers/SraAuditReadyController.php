<?php

namespace App\Http\Controllers;

use App\Services\Compliance\UkDate;
use App\Services\SraAuditReady\SraAuditPackExporter;
use App\Services\SraAuditReady\SraAuditReadyAccess;
use App\Services\SraAuditReady\SraAuditReadyDashboard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SraAuditReadyController extends Controller
{
    public function __construct(
        private SraAuditReadyAccess $access,
        private SraAuditReadyDashboard $dashboard,
        private SraAuditPackExporter $exporter,
    ) {}

    public function index(Request $request): Response
    {
        $firm = $this->access->abortUnlessOverseer($request->user());
        $dashboard = $this->dashboard->build($firm);
        $to = Carbon::now('Europe/London');
        $from = $to->copy()->subYear();

        return Inertia::render('Compliance/SraAuditReady', [
            'dashboard' => $dashboard,
            'default_from' => UkDate::format($from),
            'default_to' => UkDate::format($to),
            'default_from_iso' => $from->toDateString(),
            'default_to_iso' => $to->toDateString(),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $user = $request->user();
        $firm = $this->access->abortUnlessOverseer($user);

        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $to = isset($data['to']) ? Carbon::parse($data['to'], 'Europe/London') : Carbon::now('Europe/London');
        $from = isset($data['from']) ? Carbon::parse($data['from'], 'Europe/London') : $to->copy()->subYear();

        $pack = $this->exporter->export($firm, $user, $from, $to);

        return response()->download($pack['path'], $pack['filename'], [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }
}
