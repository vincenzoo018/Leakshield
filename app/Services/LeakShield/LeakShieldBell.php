<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Alert;
use App\Models\LeakShield\Policy;
use App\Models\SystemNotification;
use App\Models\User;
use Carbon\Carbon;

/**
 * Dashboard alerts in the TrackNGo bell for the Data Protection Officer and the Security Analyst (stored in
 * system_notifications, addressed to the role). Each role is notified from its minimum severity up
 * (config leakshield.bell). Low, Medium and High appear under the bell's Low / Medium / High tabs.
 */
class LeakShieldBell
{
    public const TYPE = 'leakshield_alert';

    /** LeakShield severity => the bell's severity buckets */
    private const BUCKET = ['low' => 'normal', 'medium' => 'warning', 'high' => 'overdue'];

    public static function notify(Alert $alert): void
    {
        foreach ((array) config('leakshield.bell', []) as $role => $minimum) {
            if ((Policy::SEVERITY_RANK[$alert->severity] ?? 0) < (Policy::SEVERITY_RANK[$minimum] ?? 1)) {
                continue;
            }
            SystemNotification::create([
                'document_id'            => null,
                'user_id'                => null,
                'target_role'            => $role,
                'type'                   => self::TYPE,
                'severity'               => self::BUCKET[$alert->severity] ?? 'normal',
                'title'                  => mb_substr(ucfirst($alert->severity) . ': ' . $alert->policy_name . ' in ' . $alert->file_name, 0, 150),
                'reference_number'       => 'ALERT-' . str_pad((string) $alert->id, 5, '0', STR_PAD_LEFT),
                'document_type'          => mb_substr($alert->policy_name, 0, 100),
                'originating_department' => mb_substr($alert->folder?->name ?? 'LeakShield', 0, 150),
                'action_url'             => "/leakshield/alerts/{$alert->id}",
                'is_read'                => false,
            ]);
        }
    }

    /** The bell's payload for a DPO / Security Analyst (same shape as NotificationService) */
    public static function payload(User $user): array
    {
        $role = (string) $user->role?->role_name;
        $query = fn () => SystemNotification::where('type', self::TYPE)->where('target_role', $role);

        $items = $query()->orderBy('is_read')->orderByDesc('created_at')->limit(30)->get()->map(fn (SystemNotification $n) => [
            'id'                     => 'receipt-' . $n->id,
            'db_id'                  => $n->id,
            'document_id'            => null,
            'type'                   => self::TYPE,
            'severity'               => $n->severity,
            'icon'                   => '🛡',
            'title'                  => $n->title,
            'toast_message'          => $n->title,
            'reference_number'       => $n->reference_number,
            'document_type'          => $n->document_type,
            'originating_department' => $n->originating_department,
            'action_url'             => $n->action_url ?: '/leakshield/alerts',
            'created_at'             => Carbon::parse($n->created_at)->toISOString(),
            'is_read'                => (bool) $n->is_read,
        ])->values()->all();

        $unread = $query()->where('is_read', false)->selectRaw('severity, COUNT(*) as total')->groupBy('severity')->pluck('total', 'severity');

        return [
            'counts' => [
                'total'     => (int) $unread->sum(),
                'received'  => (int) ($unread['normal'] ?? 0),
                'warning'   => (int) ($unread['warning'] ?? 0),
                'overdue'   => (int) ($unread['overdue'] ?? 0),
                'escalated' => 0,
            ],
            'items'  => $items,
            'banner' => null,
            // The bell shows these instead of TrackNGo's document labels
            'labels' => ['received' => 'Low', 'warning' => 'Medium', 'overdue' => 'High', 'action' => 'Open alert'],
        ];
    }

    public static function markAllRead(User $user): void
    {
        SystemNotification::where('type', self::TYPE)
            ->where('target_role', (string) $user->role?->role_name)
            ->where('is_read', false)
            ->update(['is_read' => true]);
    }

    /** Opening an alert clears its bell entries for that role */
    public static function markAlertRead(Alert $alert, User $user): void
    {
        SystemNotification::where('type', self::TYPE)
            ->where('target_role', (string) $user->role?->role_name)
            ->where('action_url', "/leakshield/alerts/{$alert->id}")
            ->where('is_read', false)
            ->update(['is_read' => true]);
    }
}
