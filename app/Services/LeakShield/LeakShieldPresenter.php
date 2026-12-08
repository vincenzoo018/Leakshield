<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AuditLog;
use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;

/** Arrays the LeakShield pages receive. Only metadata, counts and masked values. */
class LeakShieldPresenter
{
    public static function scan(Scan $scan): array
    {
        return [
            'id'             => $scan->id,
            'trigger'        => $scan->trigger,
            'trigger_label'  => Scan::TRIGGERS[$scan->trigger] ?? $scan->trigger,
            'status'         => $scan->status,
            'started_by'     => $scan->starter?->name ?? ($scan->trigger === 'scheduled' ? 'Scheduler' : '—'),
            'folders'        => (array) $scan->folders,
            'files_scanned'  => $scan->files_scanned,
            'files_flagged'  => $scan->files_flagged,
            'files_failed'   => $scan->files_failed,
            'files_skipped'  => $scan->files_skipped,
            'findings_total' => $scan->findings_total,
            'alerts_raised'  => $scan->alerts_raised,
            'error'          => $scan->error,
            'engine'         => $scan->engine,
            'started_at'     => $scan->started_at?->toIso8601String(),
            'finished_at'    => $scan->finished_at?->toIso8601String(),
            'duration'       => $scan->durationSeconds(),
        ];
    }

    public static function scanFile(ScanFile $file, array $labels = []): array
    {
        return [
            'id'             => $file->id,
            'scan_id'        => $file->scan_id,
            'folder'         => $file->folder ? ['id' => $file->folder->id, 'name' => $file->folder->name, 'kind' => $file->folder->kind] : null,
            'file_name'      => $file->file_name,
            'relative_path'  => $file->relative_path,
            'path'           => $file->path,
            'extension'      => $file->extension,
            'size_bytes'     => $file->size_bytes,
            'sha256'         => $file->sha256,
            'status'         => $file->status,
            'error'          => $file->error,
            'records'        => $file->records,
            'findings_total' => $file->findings_total,
            'entity_counts'  => self::counts((array) $file->entity_counts, $labels),
            'truncated'      => $file->truncated,
            'note'           => $file->note,
            'is_flagged'     => $file->is_flagged,
        ];
    }

    public static function alert(Alert $alert, array $labels = []): array
    {
        return [
            'id'            => $alert->id,
            'policy_id'     => $alert->policy_id,
            'policy_name'   => $alert->policy_name,
            'severity'      => $alert->severity,
            'status'        => $alert->status,
            'status_label'  => Alert::STATUSES[$alert->status] ?? $alert->status,
            'file_name'     => $alert->file_name,
            'file_path'     => $alert->file_path,
            'extension'     => $alert->extension,
            'sha256'        => $alert->sha256,
            'folder'        => $alert->folder ? ['id' => $alert->folder->id, 'name' => $alert->folder->name, 'kind' => $alert->folder->kind] : null,
            'folder_kind'   => $alert->folder_kind,
            'match_count'   => $alert->match_count,
            'entity_counts' => self::counts((array) $alert->entity_counts, $labels),
            'reason'        => $alert->reason,
            'scan_id'       => $alert->scan_id,
            'last_scan_id'  => $alert->last_scan_id,
            'scan_file_id'  => $alert->scan_file_id,
            'first_seen_at' => $alert->first_seen_at?->toIso8601String(),
            'last_seen_at'  => $alert->last_seen_at?->toIso8601String(),
            'reviewer'      => $alert->reviewer?->name,
            'reviewed_at'   => $alert->reviewed_at?->toIso8601String(),
            'review_note'   => $alert->review_note,
            'resolved_at'   => $alert->resolved_at?->toIso8601String(),
            'emailed_at'    => $alert->emailed_at?->toIso8601String(),
        ];
    }

    public static function folder(Folder $folder): array
    {
        $real = realpath($folder->path);

        return [
            'id'                 => $folder->id,
            'name'               => $folder->name,
            'path'               => $folder->path,
            'kind'               => $folder->kind,
            'allowed_extensions' => array_values((array) $folder->allowed_extensions),
            'recursive'          => $folder->recursive,
            'schedule'           => $folder->schedule,
            'is_active'          => $folder->is_active,
            'description'        => $folder->description,
            'last_scanned_at'    => $folder->last_scanned_at?->toIso8601String(),
            'next_scan_at'       => $folder->nextScanAt()?->toIso8601String(),
            'exists'             => $real !== false && is_dir($real),
            'created_by'         => $folder->creator?->name,
        ];
    }

    public static function policy(Policy $policy, array $labels = []): array
    {
        return [
            'id'              => $policy->id,
            'name'            => $policy->name,
            'description'     => $policy->description,
            'match_type'      => $policy->match_type,
            'entity_types'    => array_values((array) $policy->entity_types),
            'entity_labels'   => array_map(fn ($t) => $labels[$t] ?? $t, array_values((array) $policy->entity_types)),
            'threshold'       => $policy->threshold,
            'severity'        => $policy->severity,
            'folder_kinds'    => array_values((array) ($policy->folder_kinds ?? [])),
            'is_enabled'      => $policy->is_enabled,
            'approval_status' => $policy->approval_status,
            'approved_by'     => $policy->approver?->name ?? ($policy->approval_status === 'approved' ? 'System default' : null),
            'approved_at'     => $policy->approved_at?->toIso8601String(),
            'condition'       => $policy->conditionText(),
            'alerts_total'    => (int) ($policy->alerts_count ?? 0),
            'updated_at'      => $policy->updated_at?->toIso8601String(),
        ];
    }

    public static function detector(Detector $detector): array
    {
        return [
            'id'               => $detector->id,
            'entity_type'      => $detector->entity_type,
            'label'            => $detector->label,
            'category'         => $detector->category,
            'method'           => $detector->method,
            'description'      => $detector->description,
            'min_score'        => $detector->min_score,
            'context_words'    => array_values((array) ($detector->context_words ?? [])),
            'supports_context' => $detector->supports_context,
            'is_enabled'       => $detector->is_enabled,
            'is_custom'        => (bool) $detector->is_custom,
            'pattern'          => $detector->is_custom ? $detector->pattern : null,
            'base_score'       => $detector->base_score,
            'mask_style'       => $detector->mask_style,
            'updated_by'       => $detector->editor?->name,
            'updated_at'       => $detector->updated_at?->toIso8601String(),
        ];
    }

    public static function audit(AuditLog $log): array
    {
        return [
            'id'            => $log->id,
            'event'         => $log->event,
            'event_label'   => AuditLog::EVENTS[$log->event] ?? $log->event,
            'user_name'     => $log->user_name,
            'user_role'     => $log->user_role,
            'scan_id'       => $log->scan_id,
            'alert_id'      => $log->alert_id,
            'file_name'     => $log->file_name,
            'file_path'     => $log->file_path,
            'sha256'        => $log->sha256,
            'rule'          => $log->rule,
            'finding_count' => $log->finding_count,
            'description'   => $log->description,
            // Network addresses are for the Administrator only, as in TrackNGo's audit trail
            'ip_address'    => auth()->user()?->hasRole('Admin') ? $log->ip_address : null,
            'created_at'    => $log->created_at?->toIso8601String(),
        ];
    }

    /** @return array<int, array{type: string, label: string, count: int}> */
    public static function counts(array $counts, array $labels): array
    {
        arsort($counts);

        return array_values(array_map(
            fn ($type, $n) => ['type' => (string) $type, 'label' => $labels[$type] ?? (string) $type, 'count' => (int) $n],
            array_keys($counts),
            $counts
        ));
    }
}
