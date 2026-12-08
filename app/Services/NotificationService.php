<?php

namespace App\Services;

use App\Models\AuditTrail;
use App\Models\Document;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Cart\CartAlerts;
use App\Services\Notification\NotificationStrategyFactory;
use Carbon\Carbon;

class NotificationService
{
    /**
     * Trigger a document receipt notification immediately for receiver, role, or department.
     */
    public static function triggerDocumentReceiptNotification(
        Document $document, 
        ?User $receiver = null, 
        ?int $targetUserId = null, 
        ?int $targetDeptId = null, 
        ?string $targetRole = null,
        ?User $sender = null,
        // e.g. "Document Approved & Completed" when a finished document comes back to its sender
        ?string $title = null
    ): SystemNotification {
        $doc = $document->loadMissing(['type', 'department', 'submitter', 'currentHolderDepartment', 'currentHolder']);

        $refNo = $doc->reference_number ?: ('TNG-' . date('Y') . '-' . str_pad($doc->document_id, 4, '0', STR_PAD_LEFT));
        $docType = $doc->type->type_name ?? 'General Document';
        $originatingDept = $sender?->department?->department_name 
            ?? $doc->department?->department_name 
            ?? 'LGU Mati';
        $actionUrl = "/documents/{$doc->document_id}";

        if ($targetUserId !== null || $receiver !== null) {
            $userId = $targetUserId ?? $receiver?->id;
            $role = null; // Targeted specifically to this user
        } elseif (!empty($targetRole)) {
            $userId = null; // Broadcast to all users in this role
            $role = $targetRole;
        } else {
            $userId = $doc->current_holder_id;
            $role = null;
        }
        $deptId = $targetDeptId ?? $receiver?->department_id ?? $doc->current_holder_department_id;

        $senderName = $sender?->name ?? 'System';

        return SystemNotification::create([
            'document_id'            => $doc->document_id,
            'user_id'                => $userId,
            'target_role'            => $role,
            'target_department_id'   => $deptId,
            'type'                   => 'receipt',
            'severity'               => 'normal',
            'title'                  => $title ?? "New Document Received from {$senderName}",
            'reference_number'       => $refNo,
            'document_type'          => $docType,
            'originating_department' => $originatingDept,
            'action_url'             => $actionUrl,
            'is_read'                => false,
        ]);
    }

    /**
     * Evaluate and retrieve role-scoped notifications (receipts + SLA deadlines) using polymorphic strategies.
     */
    public static function getNotificationsForUser(User $user): array
    {
        $userRole = strtolower($user->role->role_name ?? 'receiving');
        $now = Carbon::now();

        // CART monitors: its bell carries CART alerts (deadline, escalation, inactivity), not every receipt
        if ($userRole === 'cart') {
            return CartAlerts::bellPayload();
        }

        // LeakShield's Data Protection Officer and Security Analyst handle no documents: their bell carries DLP alerts
        if (\App\Services\LeakShield\LeakShieldAccess::isLeakShieldRole($user)) {
            return \App\Services\LeakShield\LeakShieldBell::payload($user);
        }

        // 1. Fetch active documents using polymorphic strategy
        $strategy = NotificationStrategyFactory::make($user);
        $activeDocs = $strategy->getActiveDocuments($user);

        // 2. Compute Deadline Notifications & Record Audit Trail on state change
        $deadlineItems = [];
        $warningCount = 0;
        $overdueCount = 0;
        $escalatedCount = 0;

        foreach ($activeDocs as $doc) {
            $threshold = $doc->type->arta_processing_days ?? 3;
            $startDate = $doc->date_filed ?? $doc->created_at;
            $startCarbon = $startDate ? Carbon::parse($startDate) : $now;

            // Holiday-aware deadline; overdue only after the due day has ended (office time)
            $dueDateCarbon = app(\App\Services\Calendar\WorkingDayCalendar::class)->deadlineEndsAt($doc);

            $diffHours = $now->diffInHours($dueDateCarbon, false);
            $diffDays = (int) round($now->diffInDays($dueDateCarbon, false));

            $severity = null;
            $title = null;
            $toastMessage = null;
            $icon = null;

            if ($doc->is_escalated) {
                $severity = 'escalated';
                $icon = '⚡';
                $title = "Overdue notice: {$doc->reference_number}";
                $toastMessage = "Document {$doc->reference_number} is overdue. Please act on it.";
                $escalatedCount++;
            } elseif ($now->gt($dueDateCarbon)) {
                $severity = 'overdue';
                $icon = '❗';
                $title = "Overdue: {$doc->reference_number}";
                $toastMessage = "Document {$doc->reference_number} is past its deadline.";
                $overdueCount++;
            } elseif ($diffDays <= 2 || $diffHours <= 48) {
                $severity = 'warning';
                $icon = '⚠';
                $timeLeft = $diffDays > 0 ? "{$diffDays} day" . ($diffDays > 1 ? 's' : '') : max(1, (int) round($diffHours)) . "h";
                $title = "Approaching Deadline ({$timeLeft} left): {$doc->reference_number}";
                $toastMessage = "Document {$doc->reference_number} is near its deadline ({$timeLeft} left).";
                $warningCount++;
            }

            if ($severity) {
                self::logDeadlineStatusChangeIfNeeded($doc, $severity, $dueDateCarbon);

                $deadlineItems[] = [
                    'id'                     => 'deadline-' . $doc->document_id . '-' . $severity,
                    'document_id'            => $doc->document_id,
                    'type'                   => 'deadline_' . $severity,
                    'severity'               => $severity,
                    'icon'                   => $icon,
                    'title'                  => $title,
                    'toast_message'          => $toastMessage,
                    'reference_number'       => $doc->reference_number,
                    'document_type'          => $doc->type->type_name ?? 'Document',
                    'originating_department' => $doc->department->department_name ?? 'LGU Mati',
                    'action_url'             => "/documents/{$doc->document_id}",
                    'created_at'             => $doc->created_at ? $doc->created_at->toISOString() : now()->toISOString(),
                    'is_read'                => false,
                ];
            }
        }

        // 3. Fetch persisted Receipt Notifications (and follow-ups CART sent to this handler)
        $receiptQuery = SystemNotification::whereIn('type', ['receipt', CartAlerts::FOLLOW_UP])
            ->orderBy('created_at', 'desc')
            ->limit(25);

        if (!in_array($userRole, ['admin', 'cart'])) {
            $receiptQuery->where(function ($q) use ($user, $userRole) {
                $q->where('user_id', $user->id)
                  ->orWhere(function ($sub) use ($user) {
                      $sub->whereNull('user_id');
                      if ($user->department_id) {
                          $sub->where('target_department_id', $user->department_id);
                      }
                  })
                  ->orWhere(function ($sub) use ($user) {
                      $sub->whereNull('user_id');
                      if ($user->role?->role_name) {
                          $sub->whereRaw('LOWER(target_role) = ?', [strtolower($user->role->role_name)]);
                      }
                  });
            });
        }

        $receiptNotifications = $receiptQuery->get();
        $unreadNotices = $receiptNotifications->where('is_read', false);
        $receivedCount = $unreadNotices->where('type', 'receipt')->count();
        // An unread CART follow-up counts as a warning (it is listed under the Warning tab)
        $warningCount += $unreadNotices->where('type', CartAlerts::FOLLOW_UP)->count();

        $receiptItems = $receiptNotifications->map(function ($rn) {
            $dateStr = $rn->created_at ? Carbon::parse($rn->created_at)->format('M d, Y') : Carbon::now()->format('M d, Y');
            $ref = $rn->reference_number ?: ('RS-' . str_pad($rn->id, 4, '0', STR_PAD_LEFT));
            $dept = $rn->originating_department ?: 'LGU Mati';
            // Receipts read "New Document Received"; other notices (e.g. a completed document) use their own title
            $headline = $rn->title && !str_starts_with($rn->title, 'New Document Received') ? $rn->title : 'New Document Received';
            $isFollowUp = $rn->type === CartAlerts::FOLLOW_UP;
            $toastMessage = $isFollowUp ? $headline : "{$headline}: {$ref}, {$dept}, {$dateStr}.";

            return [
                'id'                     => 'receipt-' . $rn->id,
                'db_id'                  => $rn->id,
                'document_id'            => $rn->document_id,
                'type'                   => $isFollowUp ? CartAlerts::FOLLOW_UP : 'receipt',
                'severity'               => $isFollowUp ? 'warning' : 'normal',
                'icon'                   => $isFollowUp ? '⏰' : '📄',
                'title'                  => $rn->title ?: 'New Document Received',
                'toast_message'          => $toastMessage,
                'reference_number'       => $ref,
                'document_type'          => $rn->document_type ?? 'General Document',
                'originating_department' => $dept,
                'action_url'             => $rn->action_url ?: "/documents/{$rn->document_id}",
                'created_at'             => $rn->created_at ? $rn->created_at->toISOString() : now()->toISOString(),
                'is_read'                => (bool) $rn->is_read,
            ];
        })->toArray();

        // 4. Combine all items: Unread receipts are top priority so receiver instantly sees incoming documents!
        $allItems = array_merge($receiptItems, $deadlineItems);
        usort($allItems, function ($a, $b) {
            $aIsUnreadReceipt = ($a['type'] === 'receipt' && empty($a['is_read']));
            $bIsUnreadReceipt = ($b['type'] === 'receipt' && empty($b['is_read']));
            if ($aIsUnreadReceipt !== $bIsUnreadReceipt) {
                return $aIsUnreadReceipt ? -1 : 1;
            }

            $severityOrder = ['escalated' => 1, 'overdue' => 2, 'warning' => 3, 'normal' => 4];
            $orderA = $severityOrder[$a['severity']] ?? 5;
            $orderB = $severityOrder[$b['severity']] ?? 5;
            if ($orderA === $orderB) {
                return strcmp($b['created_at'], $a['created_at']);
            }
            return $orderA - $orderB;
        });

        $totalAlerts = $receivedCount + $warningCount + $overdueCount + $escalatedCount;

        return [
            'counts' => [
                'total'     => $totalAlerts,
                'received'  => $receivedCount,
                'warning'   => $warningCount,
                'overdue'   => $overdueCount,
                'escalated' => $escalatedCount,
            ],
            'items'  => array_slice($allItems, 0, 30),
        ];
    }

    /**
     * Automatically log "Deadline Status Change" event in Audit Trail if not already logged today.
     */
    private static function logDeadlineStatusChangeIfNeeded(Document $doc, string $severity, Carbon $dueDate): void
    {
        $today = Carbon::today();
        // Plain words (and distinct, so today's entry for the same status is found again)
        $severityLabel = match ($severity) {
            'warning'   => 'Near deadline',
            'overdue'   => 'Past deadline',
            'escalated' => 'Overdue notice sent',
            default     => ucfirst($severity),
        };
        $existingLog = AuditTrail::where('document_id', $doc->document_id)
            ->where('action', 'Deadline Status Change')
            ->where('description', 'like', "%{$severityLabel}%")
            ->whereDate('timestamp', $today)
            ->exists();

        if (!$existingLog) {
            AuditTrail::create([
                'category'     => 'action',
                'document_id'  => $doc->document_id,
                'document_ref' => $doc->reference_number,
                'user_id'      => auth()->id() ?: $doc->submitted_by,
                'user_role'    => 'System / ARTA Monitor',
                'department'   => $doc->department->department_name ?? 'City Government of Mati',
                'action'       => 'Deadline Status Change',
                'description'  => "Deadline status of {$doc->reference_number}: {$severityLabel} (due {$dueDate->format('M d, Y')}).",
                'ip_address'   => request()->ip() ?? '127.0.0.1',
                'timestamp'    => now(),
            ]);
        }
    }
}
