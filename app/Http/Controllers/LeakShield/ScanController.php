<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Finding;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;
use App\Services\LeakShield\LeakShieldAccess;
use App\Services\LeakShield\LeakShieldPresenter;
use App\Services\LeakShield\ScanService;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ScanController extends LeakShieldController
{
    public function index(Request $request): Response
    {
        $filters = [
            'status'  => in_array($request->query('status'), ['running', 'completed', 'failed'], true) ? $request->query('status') : null,
            'trigger' => array_key_exists((string) $request->query('trigger'), Scan::TRIGGERS) ? $request->query('trigger') : null,
        ];
        [$page, $pagination] = $this->paginate(
            Scan::with('starter')
                ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
                ->when($filters['trigger'], fn ($q, $v) => $q->where('trigger', $v))
                ->latest('id'),
            $request
        );

        return Inertia::render('leakshield/scans/Index', [
            'scans'      => collect($page->items())->map(fn (Scan $s) => LeakShieldPresenter::scan($s))->values(),
            'pagination' => $pagination,
            'filters'    => $filters,
            'folders'    => LeakShieldAccess::can($request->user(), 'scan')
                ? Folder::where('is_active', true)->orderBy('id')->get()->map(fn (Folder $f) => LeakShieldPresenter::folder($f))->values()
                : [],
        ]);
    }

    /** On-demand scan of approved folders (Security Analyst) */
    public function store(Request $request, ScanService $scanner): RedirectResponse
    {
        $data = $request->validate([
            'folder_ids'   => 'required|array|min:1',
            'folder_ids.*' => 'integer|exists:' . LeakShieldDb::table('leakshield_folders') . ',id',
        ], [
            'folder_ids.required' => 'Choose at least one approved folder to scan.',
        ]);

        $folders = Folder::whereIn('id', $data['folder_ids'])->where('is_active', true)->orderBy('id')->get();
        if ($folders->isEmpty()) {
            return back()->with('error', 'The selected folders are not active.');
        }

        try {
            $scan = $scanner->run($folders, $request->user(), 'on_demand');
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect("/leakshield/scans/{$scan->id}")->with(
            $scan->status === 'completed' ? 'success' : 'error',
            $scan->status === 'completed'
                ? "Scan #{$scan->id} finished: {$scan->files_scanned} file(s) scanned, {$scan->files_flagged} flagged, {$scan->alerts_raised} new alert(s)."
                : "Scan #{$scan->id} failed: {$scan->error}"
        );
    }

    public function show(Request $request, int $id): Response
    {
        $scan = Scan::with('starter')->findOrFail($id);
        $labels = Detector::labels();
        $view = in_array($request->query('view'), ['flagged', 'clean', 'problems'], true) ? $request->query('view') : 'all';

        $files = $scan->files()->with('folder')
            ->when($view === 'flagged', fn ($q) => $q->where('is_flagged', true))
            ->when($view === 'clean', fn ($q) => $q->where('status', 'scanned')->where('is_flagged', false))
            ->when($view === 'problems', fn ($q) => $q->whereIn('status', ['failed', 'skipped']))
            ->orderByDesc('is_flagged')->orderBy('folder_id')->orderBy('relative_path')
            ->get();

        $alertCounts = Alert::whereIn('scan_file_id', $files->pluck('id'))->selectRaw('scan_file_id, COUNT(*) as total')->groupBy('scan_file_id')->pluck('total', 'scan_file_id');

        return Inertia::render('leakshield/scans/Show', [
            'scan'  => LeakShieldPresenter::scan($scan),
            'files' => $files->map(fn (ScanFile $f) => LeakShieldPresenter::scanFile($f, $labels) + ['alerts' => (int) ($alertCounts[$f->id] ?? 0)])->values(),
            'view'  => $view,
            'tally' => [
                'all'      => $scan->files()->count(),
                'flagged'  => $scan->files()->where('is_flagged', true)->count(),
                'clean'    => $scan->files()->where('status', 'scanned')->where('is_flagged', false)->count(),
                'problems' => $scan->files()->whereIn('status', ['failed', 'skipped'])->count(),
            ],
            'alerts' => $scan->alerts()->with('folder')->orderByRaw("CASE severity WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")->get()
                ->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels))->values(),
        ]);
    }

    /** Masked findings of one scanned file (raw values are never stored, so never shown) */
    public function file(Request $request, int $id): Response
    {
        $file = ScanFile::with(['folder', 'scan'])->findOrFail($id);
        $labels = Detector::labels();
        $type = is_string($request->query('type')) && preg_match('/^[A-Z_]{2,40}$/', $request->query('type')) ? $request->query('type') : null;

        [$page, $pagination] = $this->paginate(
            Finding::where('scan_file_id', $file->id)->when($type, fn ($q, $v) => $q->where('entity_type', $v))->orderBy('id'),
            $request,
            50
        );

        return Inertia::render('leakshield/scans/File', [
            'file'       => LeakShieldPresenter::scanFile($file, $labels) + ['scanned_at' => $file->created_at?->toIso8601String()],
            'findings'   => collect($page->items())->map(fn ($f) => [
                'id'              => $f->id,
                'entity_type'     => $f->entity_type,
                'label'           => $labels[$f->entity_type] ?? $f->entity_type,
                'masked_value'    => $f->masked_value,
                'score'           => $f->score,
                'location'        => $f->location,
                'method'          => $f->method,
                'context_boosted' => $f->context_boosted,
            ])->values(),
            'pagination' => $pagination,
            'type'       => $type,
            'stored'     => $file->findings()->count(),
            'alerts'     => $file->alerts()->with('folder')->get()->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels))->values(),
        ]);
    }
}
