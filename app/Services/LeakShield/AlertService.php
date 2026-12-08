<?php

namespace App\Services\LeakShield;

use App\Models\EmailNotification;
use App\Models\LeakShield\Alert;
use App\Models\LeakShield\AlertRecipient;
use App\Models\LeakShield\Folder;
use App\Models\LeakShield\Policy;
use App\Models\LeakShield\Scan;
use App\Models\LeakShield\ScanFile;
use App\Models\LeakShield\Setting;
use App\Models\User;
use App\Services\Email\EmailService;
use App\Support\TrackingLink;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Policy-match alerts (System Flow step 6): raising them once per policy / file / content, the review workflow
 * (Open -> Valid / False positive -> Resolved) and notification on the dashboard bell and by email.
 */
class AlertService
{
    public const MAX_NOTE = 500;

    public function __construct(protected AuditLogger $audit, protected EmailService $email) {}

    /**
     * Records a policy match. An alert already Open, Valid or marked False positive for the same policy, path and
     * content is only brought up to date; a new alert is raised the first time, after the file changed, or when a
     * Resolved exposure is found again.
     *
     * @param  array{policy: Policy, count: int, entity_counts: array<string, int>, reason: string}  $match
     * @return array{0: Alert, 1: bool} [alert, newly raised]
     */
    public function raise(array $match, ScanFile $file, ?Folder $folder, Scan $scan): array
    {
        /** @var Policy $policy */
        $policy = $match['policy'];
        $key = Alert::dedupeKey($policy->id, $file->path, $file->sha256);
        $existing = Alert::where('dedupe_key', $key)->latest('id')->first();
        $now = now();

        if ($existing && in_array($existing->status, Alert::SUPPRESSING, true)) {
            $existing->update([
                'last_seen_at'  => $now,
                'last_scan_id'  => $scan->id,
                'scan_file_id'  => $file->id,
                'match_count'   => $match['count'],
                'entity_counts' => $match['entity_counts'],
            ]);

            return [$existing, false];
        }

        $alert = Alert::create([
            'dedupe_key'    => $key,
            'policy_id'     => $policy->id,
            'policy_name'   => $policy->name,
            'scan_id'       => $scan->id,
            'scan_file_id'  => $file->id,
            'last_scan_id'  => $scan->id,
            'folder_id'     => $folder?->id,
            'folder_kind'   => $folder?->kind,
            'severity'      => $policy->severity,
            'status'        => 'open',
            'file_name'     => $file->file_name,
            'file_path'     => $file->path,
            'extension'     => $file->extension,
            'sha256'        => $file->sha256,
            'match_count'   => $match['count'],
            'entity_counts' => $match['entity_counts'],
            'reason'        => mb_substr(($existing ? 'Found again after it was resolved. ' : '') . $match['reason'], 0, 255),
            'first_seen_at' => $now,
            'last_seen_at'  => $now,
        ]);

        $this->audit->log('alert_raised', ucfirst($policy->severity) . " alert: {$match['reason']}", [
            'scan_id'       => $scan->id,
            'alert_id'      => $alert->id,
            'file_name'     => $file->file_name,
            'file_path'     => $file->path,
            'sha256'        => $file->sha256,
            'rule'          => $policy->name,
            'finding_count' => $match['count'],
        ], $scan->starter);

        return [$alert, true];
    }

    /**
     * The analyst's / DPO's review. Invalid statuses are rejected, notes are limited to 500 characters, the reviewer
     * is recorded and the change is written to the audit log. Only the DPO may resolve (or reopen a resolved alert).
     */
    public function review(Alert $alert, User $reviewer, string $status, ?string $note): Alert
    {
        if (!array_key_exists($status, Alert::STATUSES)) {
            throw ValidationException::withMessages(['status' => 'Choose a valid alert status.']);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > self::MAX_NOTE) {
            throw ValidationException::withMessages(['note' => 'Notes are limited to ' . self::MAX_NOTE . ' characters.']);
        }
        if (($status === 'resolved' || $alert->status === 'resolved') && !LeakShieldAccess::can($reviewer, 'alerts.resolve')) {
            throw ValidationException::withMessages(['status' => 'Only the Data Protection Officer can resolve an alert or reopen a resolved one.']);
        }
        if ($status === 'false_positive' && $note === '') {
            throw ValidationException::withMessages(['note' => 'Say why this is a false positive, so the DPO can tune the rules.']);
        }

        $from = $alert->status;
        $alert->update([
            'status'      => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => $note !== '' ? $note : $alert->review_note,
            'resolved_at' => $status === 'resolved' ? now() : null,
        ]);

        $this->audit->log(
            'alert_reviewed',
            'Alert #' . $alert->id . ': ' . Alert::STATUSES[$from] . ' → ' . Alert::STATUSES[$status] . ($note !== '' ? ' (note added)' : ''),
            [
                'alert_id'      => $alert->id,
                'file_name'     => $alert->file_name,
                'file_path'     => $alert->file_path,
                'sha256'        => $alert->sha256,
                'rule'          => $alert->policy_name,
                'finding_count' => $alert->match_count,
            ],
            $reviewer
        );

        return $alert->refresh();
    }

    /**
     * Notifies the new alerts of one scan: the bell for the DPO / analysts, and one email per recipient listing the
     * alerts at or above that recipient's minimum severity. Emails carry counts and file metadata only.
     *
     * @param  Collection<int, Alert>  $alerts
     */
    public function notify(Scan $scan, Collection $alerts): void
    {
        if ($alerts->isEmpty()) {
            return;
        }

        foreach ($alerts as $alert) {
            LeakShieldBell::notify($alert);
        }

        if (!Setting::flag('email_alerts_enabled')) {
            return;
        }

        $base = TrackingLink::messageBaseUrl();
        foreach (AlertRecipient::where('is_active', true)->get() as $recipient) {
            $wanted = $alerts->filter(fn (Alert $a) => $recipient->wants($a->severity))
                ->sortByDesc(fn (Alert $a) => Policy::SEVERITY_RANK[$a->severity] ?? 0)
                ->values();
            if ($wanted->isEmpty()) {
                continue;
            }

            $high = $wanted->where('severity', 'high')->count();
            $count = $wanted->count();
            $subject = "LeakShield: {$count} new alert" . ($count === 1 ? '' : 's') . ($high ? " ({$high} High)" : '') . " from scan #{$scan->id}";

            $lines = ["A LeakShield scan found files that match data protection policies:"];
            foreach ($wanted->take(20) as $a) {
                $lines[] = strtoupper($a->severity) . " · {$a->policy_name} · {$a->file_name}" . ($a->folder?->name ? " ({$a->folder->name})" : '') . " · {$a->match_count} matches";
            }
            if ($count > 20) {
                $lines[] = '… and ' . ($count - 20) . ' more in LeakShield.';
            }
            $lines[] = 'Sensitive values are masked in LeakShield and are never included in email.';
            $lines[] = 'Scan time: ' . $scan->started_at->setTimezone(config('arta.timezone', 'Asia/Manila'))->format('F j, Y, g:i A');

            $email = $this->email->notify(
                type: 'leakshield_alert',
                eventKey: "leakshield-scan-{$scan->id}-recipient-{$recipient->id}",
                address: $recipient->email,
                recipientName: $recipient->name,
                recipientType: 'dlp',
                subject: $subject,
                content: [
                    'lines'       => $lines,
                    'action_url'  => $count === 1 ? "{$base}/leakshield/alerts/{$wanted->first()->id}" : "{$base}/leakshield/alerts",
                    'action_text' => $count === 1 ? 'Open the alert' : 'Open LeakShield alerts',
                ],
            );

            if ($email && !in_array($email->status, [EmailNotification::DISABLED, EmailNotification::SKIPPED, EmailNotification::INVALID_EMAIL], true)) {
                Alert::whereIn('id', $wanted->pluck('id'))->whereNull('emailed_at')->update(['emailed_at' => now()]);
            }
            $this->audit->log(
                'alert_emailed',
                "Alert email for scan #{$scan->id} to {$recipient->name}: {$count} alert" . ($count === 1 ? '' : 's') . ' (' . ($email?->status ?? 'not recorded') . ')',
                ['scan_id' => $scan->id, 'finding_count' => $count],
                $scan->starter
            );
        }
    }
}
