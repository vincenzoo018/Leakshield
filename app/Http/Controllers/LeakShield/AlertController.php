<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AuditLog;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Finding;
use App\Models\LeakShield\Policy;
use App\Services\LeakShield\AlertService;
use App\Services\LeakShield\LeakShieldBell;
use App\Services\LeakShield\LeakShieldPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AlertController extends LeakShieldController
{
    public function index(Request $request): Response
    {
        $status = array_key_exists((string) $request->query('status'), Alert::STATUSES) ? $request->query('status') : ($request->query('status') === 'all' ? 'all' : 'open');
        $filters = [
            'status'   => $status,
            'severity' => array_key_exists((string) $request->query('severity'), Policy::SEVERITIES) ? $request->query('severity') : null,
            'policy'   => is_numeric($request->query('policy')) ? (int) $request->query('policy') : null,
            'search'   => trim((string) $request->query('search', '')),
        ];

        $base = Alert::query()
            ->when($filters['severity'], fn ($q, $v) => $q->where('severity', $v))
            ->when($filters['policy'], fn ($q, $v) => $q->where('policy_id', $v))
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('file_name', 'like', $this->like($filters['search']))
                ->orWhere('file_path', 'like', $this->like($filters['search']))
                ->orWhere('policy_name', 'like', $this->like($filters['search']))));

        $tally = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        [$page, $pagination] = $this->paginate(
            (clone $base)->with('folder')
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))
                ->orderByRaw("CASE severity WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")
                ->latest('last_seen_at')->latest('id'),
            $request
        );
        $labels = Detector::labels();

        return Inertia::render('leakshield/alerts/Index', [
            'alerts'     => collect($page->items())->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels))->values(),
            'pagination' => $pagination,
            'filters'    => $filters,
            'tally'      => collect(Alert::STATUSES)->mapWithKeys(fn ($l, $k) => [$k => (int) ($tally[$k] ?? 0)])->all() + ['all' => (int) $tally->sum()],
            'policies'   => Policy::orderBy('name')->get(['id', 'name'])->map(fn ($p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $alert = Alert::with(['folder', 'reviewer', 'policy', 'scanFile'])->findOrFail($id);
        LeakShieldBell::markAlertRead($alert, $request->user());
        $labels = Detector::labels();
        $types = array_keys((array) $alert->entity_counts);

        $findings = $alert->scan_file_id
            ? Finding::where('scan_file_id', $alert->scan_file_id)->whereIn('entity_type', $types)->orderBy('id')->limit(200)->get()
            : collect();

        return Inertia::render('leakshield/alerts/Show', [
            'alert'    => LeakShieldPresenter::alert($alert, $labels),
            'policy'   => $alert->policy ? LeakShieldPresenter::policy($alert->policy, $labels) : null,
            'file'     => $alert->scanFile ? LeakShieldPresenter::scanFile($alert->scanFile, $labels) : null,
            'findings' => $findings->map(fn (Finding $f) => [
                'id'              => $f->id,
                'entity_type'     => $f->entity_type,
                'label'           => $labels[$f->entity_type] ?? $f->entity_type,
                'masked_value'    => $f->masked_value,
                'score'           => $f->score,
                'location'        => $f->location,
                'method'          => $f->method,
                'context_boosted' => $f->context_boosted,
            ])->values(),
            'findings_shown' => $findings->count(),
            'history'  => AuditLog::where('alert_id', $alert->id)->orderBy('id')->get()->map(fn (AuditLog $l) => LeakShieldPresenter::audit($l))->values(),
            // Other alerts raised for the same file (same path)
            'related'  => Alert::where('file_path', $alert->file_path)->where('id', '!=', $alert->id)->latest('id')->limit(10)->get()
                ->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels))->values(),
            'statuses' => collect(Alert::STATUSES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
            'maxNote'  => AlertService::MAX_NOTE,
        ]);
    }

    /** Investigation: Valid / False positive (Security Analyst, DPO); Resolved (DPO) */
    public function review(Request $request, int $id, AlertService $alerts): RedirectResponse
    {
        $data = $request->validate([
            'status' => 'required|string|in:' . implode(',', array_keys(Alert::STATUSES)),
            'note'   => 'nullable|string|max:' . AlertService::MAX_NOTE,
        ], [
            'status.in' => 'Choose a valid alert status.',
            'note.max'  => 'Notes are limited to ' . AlertService::MAX_NOTE . ' characters.',
        ]);

        $alert = $alerts->review(Alert::findOrFail($id), $request->user(), $data['status'], $data['note'] ?? null);

        return back()->with('success', "Alert #{$alert->id} is now " . Alert::STATUSES[$alert->status] . '.');
    }
}
