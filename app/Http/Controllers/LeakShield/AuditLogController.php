<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\AuditLog;
use App\Services\LeakShield\LeakShieldPresenter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The metadata-only audit log (Administrator; the DPO for compliance). */
class AuditLogController extends LeakShieldController
{
    public function index(Request $request): Response
    {
        $tz = config('arta.timezone', 'Asia/Manila');
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        $filters = [
            'event'  => array_key_exists((string) $request->query('event'), AuditLog::EVENTS) ? $request->query('event') : null,
            'search' => trim((string) $request->query('search', '')),
            'from'   => $date($request->query('from')),
            'to'     => $date($request->query('to')),
        ];

        [$page, $pagination] = $this->paginate(
            AuditLog::query()
                ->when($filters['event'], fn ($q, $v) => $q->where('event', $v))
                ->when($filters['from'], fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
                ->when($filters['to'], fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v, $tz)->endOfDay()->utc()))
                ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('file_name', 'like', $this->like($filters['search']))
                    ->orWhere('file_path', 'like', $this->like($filters['search']))
                    ->orWhere('rule', 'like', $this->like($filters['search']))
                    ->orWhere('user_name', 'like', $this->like($filters['search']))
                    ->orWhere('sha256', 'like', $this->like(strtolower($filters['search'])))
                    ->orWhere('description', 'like', $this->like($filters['search']))))
                ->latest('id'),
            $request,
            50
        );

        return Inertia::render('leakshield/audit/Index', [
            'logs'       => collect($page->items())->map(fn (AuditLog $l) => LeakShieldPresenter::audit($l))->values(),
            'pagination' => $pagination,
            'filters'    => $filters,
            'events'     => collect(AuditLog::EVENTS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
        ]);
    }
}
