<?php

namespace App\Http\Controllers\LeakShield;

use App\Services\LeakShield\LeakShieldReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Masked reports: on screen for every LeakShield role; CSV / PDF export for the DPO and the Security Analyst. */
class ReportController extends LeakShieldController
{
    public function __construct(protected LeakShieldReports $reports) {}

    public function index(Request $request): Response
    {
        $filters = $this->reports->filters($request->query());

        return Inertia::render('leakshield/reports/Index', [
            'report'  => $this->reports->build($filters),
            'filters' => $filters,
            'options' => $this->reports->options(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->reports->exportCsv($this->reports->filters($request->query()), $request->user());
    }

    /** The PDF is drawn in the browser from the on-screen (masked) report; the export is recorded here first */
    public function pdfExported(Request $request): JsonResponse
    {
        $filters = $this->reports->filters($request->all());
        $this->reports->logExport($filters, 'PDF', (int) $request->integer('rows'), $request->user());

        return response()->json(['ok' => true]);
    }
}
