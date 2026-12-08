<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;
use Carbon\CarbonPeriod;

/** Dashboard analytics (counts only; no value is ever shown). */
class LeakShieldStats
{
    public function dashboard(): array
    {
        $labels = Detector::labels();
        $tz = config('arta.timezone', 'Asia/Manila');

        $severity = Alert::selectRaw('severity, COUNT(*) as total')->groupBy('severity')->pluck('total', 'severity');
        $openSeverity = Alert::where('status', 'open')->selectRaw('severity, COUNT(*) as total')->groupBy('severity')->pluck('total', 'severity');
        $status = Alert::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        // Alerts raised per day over the last 14 days, by severity
        $since = now($tz)->startOfDay()->subDays(13);
        $daily = [];
        foreach (CarbonPeriod::create($since, now($tz)->startOfDay()) as $day) {
            $daily[$day->format('Y-m-d')] = ['date' => $day->format('Y-m-d'), 'low' => 0, 'medium' => 0, 'high' => 0];
        }
        Alert::where('first_seen_at', '>=', $since->copy()->utc())->get(['first_seen_at', 'severity'])
            ->each(function (Alert $a) use (&$daily, $tz) {
                $key = $a->first_seen_at->setTimezone($tz)->format('Y-m-d');
                if (isset($daily[$key][$a->severity])) {
                    $daily[$key][$a->severity]++;
                }
            });

        return [
            'totals' => [
                'scans'          => Scan::where('status', 'completed')->count(),
                'files_scanned'  => (int) Scan::where('status', 'completed')->sum('files_scanned'),
                'files_flagged'  => (int) Scan::where('status', 'completed')->sum('files_flagged'),
                'findings'       => (int) Scan::where('status', 'completed')->sum('findings_total'),
                'alerts'         => (int) $severity->sum(),
                'open_alerts'    => (int) ($status['open'] ?? 0),
                'open_high'      => (int) ($openSeverity['high'] ?? 0),
                'folders'        => Folder::where('is_active', true)->count(),
                'policies'       => Policy::enforced()->count(),
                // Files whose latest scan matched a policy (current exposure, re-scans not double counted)
                'files_at_risk'  => ScanFile::whereIn('id', $this->latestScanFileIds())->where('is_flagged', true)->count(),
            ],
            'by_severity' => collect(Policy::SEVERITIES)->map(fn ($label, $key) => [
                'key' => $key, 'label' => $label, 'total' => (int) ($severity[$key] ?? 0), 'open' => (int) ($openSeverity[$key] ?? 0),
            ])->values(),
            'by_status' => collect(Alert::STATUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'total' => (int) ($status[$key] ?? 0)])->values(),
            'top_policies' => Alert::selectRaw('policy_name, severity, COUNT(*) as total')
                ->groupBy('policy_name', 'severity')->orderByDesc('total')->limit(8)->get()
                ->map(fn ($r) => ['policy' => $r->policy_name, 'severity' => $r->severity, 'total' => (int) $r->total])->values(),
            'detected_types' => collect($this->currentEntityCounts())
                ->map(fn ($total, $type) => ['type' => $type, 'label' => $labels[$type] ?? $type, 'total' => $total])
                ->sortByDesc('total')->values(),
            'daily' => array_values($daily),
            'recent_scans' => Scan::with('starter')->latest('id')->limit(5)->get()->map(fn (Scan $s) => LeakShieldPresenter::scan($s))->values(),
            'recent_alerts' => Alert::with('folder')->whereIn('status', ['open', 'valid'])
                ->orderByRaw("CASE severity WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")
                ->latest('id')->limit(6)->get()->map(fn (Alert $a) => LeakShieldPresenter::alert($a, $labels))->values(),
        ];
    }

    /** The latest scanned record of every path */
    public function latestScanFileIds()
    {
        return ScanFile::selectRaw('MAX(id)')->where('status', 'scanned')->groupBy('path');
    }

    /** @return array<string, int> entity type => findings in the current version of every scanned file */
    public function currentEntityCounts(): array
    {
        $totals = [];
        ScanFile::whereIn('id', $this->latestScanFileIds())->get(['entity_counts'])->each(function (ScanFile $f) use (&$totals) {
            foreach ((array) $f->entity_counts as $type => $n) {
                $totals[$type] = ($totals[$type] ?? 0) + (int) $n;
            }
        });

        return $totals;
    }
}
