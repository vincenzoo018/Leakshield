<?php

namespace App\Services\Document;

use App\Contracts\AuditTrailServiceInterface;
use App\Contracts\SignatureServiceInterface;
use App\Models\AuditTrail;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\RoutingSlip;
use App\Models\User;
use App\Services\Email\DocumentEmailNotifier;
use App\Services\Oic\OicService;
use App\Services\Sms\DocumentSmsNotifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DocumentWorkflowService
{
    public function __construct(
        protected AuditTrailServiceInterface $auditTrailService,
        protected DocumentSmsNotifier $smsNotifier,
        protected DocumentRevisionService $revisionService,
        protected SignatureServiceInterface $signatureService,
        protected OicService $oic,
        protected MayoralActionService $mayoral,
        protected DocumentEmailNotifier $emailNotifier
    ) {}

    /**
     * Sending the document to $official: while an Officer-in-Charge acts for them (LGC Sec. 46) it goes to the OIC,
     * held for the official. Returns who actually receives it, the holder columns to save, and the note the
     * routing slip carries ("Acting Mayor: X per Designation Order No. Y").
     *
     * @return array{holder: ?User, official: ?User, columns: array<string, int|null>, note: string}
     */
    public function deliveryTo(?User $official, ?int $fallbackDepartmentId = null): array
    {
        $recipient = $this->oic->recipientFor($official);
        $holder = $recipient['holder'];
        $designation = $recipient['designation'];

        return [
            'holder'   => $holder,
            'official' => $official,
            'columns'  => [
                'current_holder_id'            => $holder?->id,
                'current_holder_department_id' => $holder?->department_id ?? $fallbackDepartmentId,
                'held_for_user_id'             => $recipient['held_for']?->id,
            ],
            'note'     => $designation
                ? " {$designation->title()}: {$holder->name} per Designation Order No. {$designation->designation_order_number} (for {$official->name})."
                : '',
        ];
    }

    /** The person whose place $actor takes on this document: the absent official when acting as OIC, else themselves */
    public function actingAs(Document $document, User $actor): User
    {
        return $this->oic->actingFor($document, $actor) ?? $actor;
    }

    /**
     * Resolve target user, department, and role name based on destination type and id.
     */
    public function resolveRecipient(string $type, string|int $id, ?Document $document = null): array
    {
        $targetUserId = null;
        $targetDeptId = null;
        $targetRole = null;
        $recipientName = 'Recipient';

        if ($type === 'user') {
            $user = User::with(['department', 'role'])->find($id);
            if ($user) {
                $targetUserId = $user->id;
                $targetDeptId = $user->department_id;
                $roleName = $user->role?->role_name;
                $recipientName = $user->name . ($roleName ? " ({$roleName})" : '');
                // For direct user dispatch, targetRole is left null so the notification is 1:1 and not broadcast to the whole role
                $targetRole = null;
            }
        } elseif ($type === 'role') {
            $role = is_numeric($id)
                ? \App\Models\Role::find($id)
                : \App\Models\Role::where('role_name', 'like', "%{$id}%")->first();

            $targetRole = $role?->role_name ?? (string) $id;
            
            // Check if document has an associated department with a user matching this role (e.g. Dept Head of specific office)
            $user = null;
            if ($document && ($document->destination_department_id || $document->department_id)) {
                $deptId = $document->destination_department_id ?? $document->department_id;
                $user = User::where('department_id', $deptId)->where('role_id', $role?->role_id)->first();
            }
            if (!$user) {
                $user = User::where('role_id', $role?->role_id)->first();
            }

            if ($user) {
                $targetUserId = $user->id;
                $targetDeptId = $user->department_id;
                $recipientName = "Role: {$targetRole} ({$user->name})";
            } else {
                $recipientName = "Role: {$targetRole}";
            }
        } elseif ($type === 'department') {
            $dept = Department::find($id);
            if ($dept) {
                $targetDeptId = $dept->department_id;
                $recipientName = $dept->department_name;
                
                $deptUser = User::where('department_id', $dept->department_id)
                    ->whereHas('role', fn($q) => $q->whereIn('role_name', ['Department Head', 'Mayor', 'Receiving Clerk', 'HR']))
                    ->first() ?? User::where('department_id', $dept->department_id)->handlesDocuments()->first();
                    
                if ($deptUser) {
                    $targetUserId = $deptUser->id;
                }
            }
        }

        return [
            'user_id'         => $targetUserId,
            'department_id'   => $targetDeptId,
            'role_name'       => $targetRole,
            'display_name'    => $recipientName,
        ];
    }

    /**
     * The person who receives documents for an office: its Department Head, or the equivalent
     * head for offices without one (HR Manager, Mayor), otherwise any active non-clerk staff.
     * The sender is skipped so a document addressed to their own office never comes back to them.
     */
    public function resolveOfficeHead(int $departmentId, ?int $excludeUserId = null): ?User
    {
        $staff = User::with('role')
            ->where('department_id', $departmentId)
            ->where('is_active', true)
            ->when($excludeUserId, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->get();

        foreach (['Department Head', 'HR', 'Mayor'] as $roleName) {
            if ($head = $staff->first(fn (User $u) => $u->role?->role_name === $roleName)) {
                return $head;
            }
        }

        return $staff->first(fn (User $u) => !in_array($u->role?->role_name, ['Receiving Clerk', 'Admin', ...User::NON_DOCUMENT_ROLES], true));
    }

    /**
     * FSM step map (current_step_index is the source of truth rendered by StepProgress):
     *  External (7):        1 Submitted (Clerk) → 2 Accepted (Dept Head) → 3 Reviewed (Dept Head) → 4 Forwarded (Dept Head → Mayor)
     *                       → 5 Accepted (Mayor) → 6 Reviewed (Mayor) → 7 Forwarded to Receiving Clerk → Released
     *  Internal Dept (6):   1 Submitted (Dept Head) → 2 Registered (automatic) → 3 Reviewed (Dept Head) → 4 Forwarded (Dept Head → Mayor)
     *                       → 5 Accepted (Mayor) → 6 Reviewed (Mayor) → Forward to Receiving Clerk → Released
     *  Internal Mayor (6):  1 Submitted (Mayor) → 2 Registered (automatic) → 3 Reviewed (Dept Head) → 4 Forwarded (Dept Head → next)
     *                       → 5 Accepted (Dept Head) → 6 Reviewed (Dept) → Forward to Receiving Clerk → Released
     */
    public function accept(Document $document, User $actor, ?string $ip = null): Document
    {
        $current = (int) $document->current_step_index;
        if ($current >= 4) {
            // Second-stage receiver (Mayor, or next Dept Head for mayor-origin) accepts the forwarded document
            $stepIndex = max($current, 5);
        } elseif ($document->is_internal) {
            // Internal docs are already at "Registered"; acceptance by the Dept Head does not skip Review
            $stepIndex = max($current, 2);
        } else {
            $stepIndex = 2;
        }

        $document->update([
            'status'                       => 'Accepted',
            'current_holder_id'            => $actor->id,
            'current_holder_department_id' => $actor->department_id ?? $document->current_holder_department_id,
            'current_step_index'           => $stepIndex,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Accepted',
            description: "Document officially received and accepted by {$actor->name}.",
            actor: $actor,
            ipAddress: $ip
        );

        if ($document->submitted_by && $document->submitted_by !== $actor->id) {
            \App\Services\NotificationService::triggerDocumentReceiptNotification(
                document: $document,
                targetUserId: $document->submitted_by,
                sender: $actor
            );
        }

        return $document;
    }

    public function review(Document $document, User $actor, ?string $ip = null): Document
    {
        $stepIndex = (int) $document->current_step_index >= 4 ? 6 : 3;

        $document->update([
            'status'             => 'Ongoing',
            'current_step_index' => $stepIndex,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Review',
            description: "Document has been reviewed and marked as ongoing by {$actor->name}.",
            actor: $actor,
            ipAddress: $ip
        );

        return $document;
    }

    public function endorse(Document $document, array $params, User $actor, ?string $ip = null): Document
    {
        $destType = $params['destination_type'] ?? 'department';
        $destinationId = $params['destination_id'];
        $remarks = $params['remarks'] ?? null;

        $recipient = $this->resolveRecipient($destType, $destinationId, $document);
        $targetUserId = $recipient['user_id'];
        $targetDeptId = $recipient['department_id'];
        $targetRole = $recipient['role_name'];
        $destName = $recipient['display_name'];
        $actingFor = $this->oic->actingFor($document, $actor);
        // The Acting Mayor / OIC receives it while the addressee is away
        $official = $targetUserId ? User::find($targetUserId) : null;
        $delivery = $this->deliveryTo($official, $targetDeptId ? (int) $targetDeptId : null);
        if ($delivery['columns']['held_for_user_id']) {
            $targetUserId = $delivery['holder']->id;
            $targetDeptId = $delivery['columns']['current_holder_department_id'];
        }

        RoutingSlip::create([
            'document_id'          => $document->document_id,
            'tracking_number'      => $document->tracking_number,
            'from_user_id'         => $actor->id,
            'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
            'to_user_id'           => $targetUserId,
            'target_department_id' => $targetDeptId,
            'sender_name'          => $actor->name,
            'action'               => 'endorse',
            'instruction'          => trim(($remarks ?? '') . $delivery['note']) ?: null,
            'status'               => 'pending',
            'date_received'        => now(),
            'acting_for_user_id'   => $actingFor?->id,
        ]);

        // Forwarding moves the doc to step 4; a later re-endorsement never rewinds the FSM
        $stepIndex = max((int) $document->current_step_index, 4);

        $document->update([
            'status'                       => 'Sent',
            'current_holder_department_id' => $targetDeptId,
            'current_holder_id'            => $targetUserId,
            'held_for_user_id'             => $delivery['columns']['held_for_user_id'],
            'current_step_index'           => $stepIndex,
        ]);
        $this->mayoral->markReceived($document, $official, $actor);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Endorse',
            description: "Document endorsed to {$destName}" . ($remarks ? ": {$remarks}" : ''),
            actor: $actor,
            ipAddress: $ip
        );

        \App\Services\NotificationService::triggerDocumentReceiptNotification(
            document: $document,
            targetUserId: ($destType === 'role' ? null : $targetUserId),
            targetDeptId: $targetDeptId,
            targetRole: $targetRole,
            sender: $actor
        );

        return $document;
    }


    public function link(Document $document, string $trackingNumber, User $actor, ?string $ip = null): Document
    {
        $linkedDoc = Document::where('tracking_number', $trackingNumber)->firstOrFail();

        $document->update([
            'linked_document_id' => $linkedDoc->document_id,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'linked',
            description: "Document linked to tracking number {$trackingNumber}",
            actor: $actor,
            ipAddress: $ip
        );

        return $document;
    }

    /**
     * Route-based documents: the holder approves (their signature is stamped beforehand when their stop signs,
     * see DocumentService) and the document goes to the next person on the route without anyone choosing.
     * After the last person it goes to the Receiving Clerk for release (external) or is completed and returned
     * to the sender (internal).
     */
    public function approveOnRoute(Document $document, User $actor, ?string $ip = null): Document
    {
        $route = app(DocumentRoute::class);
        if (strtolower((string) $document->status) === 'returned') {
            throw ValidationException::withMessages(['route' => 'This document was returned. Upload the correction (or return it further back) instead.']);
        }
        // An Officer-in-Charge approves the absent official's stop (LGC Sec. 46)
        $actingFor = $this->oic->actingFor($document, $actor);
        $actingAs = $actingFor ?? $actor;
        if (!$route->isOnRoute($document, $actingAs) && !$actor->hasRole('Admin')) {
            throw ValidationException::withMessages(['route' => 'Only the people on this document\'s route can approve it.']);
        }

        // Someone who already approved may hold it again after a correction; their stop stays approved
        $route->pendingStopFor($document, $actingAs)?->update(['approved_at' => now()]);
        $this->mayoral->recordSigned($document, $actor, $actingAs, $this->oic->designationFor($document, $actor));

        $next = $route->nextStop($document);
        if (!$next) {
            return $this->approveAndRouteToReceiving($document, $actor, $ip);
        }

        $nextUser = $next->user;
        $delivery = $this->deliveryTo($nextUser, $document->current_holder_department_id);
        $holder = $delivery['holder'];
        $nextDeptId = $delivery['columns']['current_holder_department_id'];
        // They approved it before it was returned: they check the correction
        $task = $next->isRecheck() ? 're-check' : ($next->signs ? 'signature' : 'approval');

        RoutingSlip::create([
            'document_id'          => $document->document_id,
            'tracking_number'      => $document->tracking_number ?: ('PENDING-' . $document->reference_number),
            'from_user_id'         => $actor->id,
            'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
            'to_user_id'           => $holder?->id,
            'target_department_id' => $nextDeptId,
            'sender_name'          => $actor->name,
            'action'               => 'route',
            'instruction'          => "Approved by {$actor->name}. For your {$task}." . $delivery['note'],
            'status'               => 'pending',
            'date_received'        => now(),
            'acting_for_user_id'   => $actingFor?->id,
        ]);

        $document->update(['status' => 'Sent'] + $delivery['columns']);
        $this->mayoral->markReceived($document, $nextUser, $actor);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Approve',
            description: "Approved by {$actor->name} and sent to " . ($holder?->name ?? 'the next office')
                . ($delivery['columns']['held_for_user_id'] ? " (Officer-in-Charge for {$nextUser->name})" : '')
                . " for {$task} (stop {$next->position} of the route).",
            actor: $actor,
            ipAddress: $ip
        );

        \App\Services\NotificationService::triggerDocumentReceiptNotification(
            document: $document,
            targetUserId: $holder?->id,
            targetDeptId: $nextDeptId,
            targetRole: $holder?->role?->role_name,
            sender: $actor
        );

        return $document;
    }

    public function approveAndRouteToReceiving(Document $document, User $actor, ?string $ip = null): Document
    {
        // Internal documents need no release at the counter: the final approval completes them
        if ($document->is_internal) {
            return $this->completeInternal($document, $actor, $ip);
        }

        $clerkUser = User::where('is_active', true)->whereHas('role', fn($q) => $q->where('role_name', 'Receiving Clerk'))->first();
        $destDeptId = $clerkUser?->department_id ?? 2;
        $destUserId = $clerkUser?->id ?? 5;
        $actingFor = $this->oic->actingFor($document, $actor);
        $this->mayoral->recordSigned($document, $actor, $actingFor ?? $actor, $this->oic->designationFor($document, $actor));

        RoutingSlip::create([
            'document_id'          => $document->document_id,
            'tracking_number'      => $document->tracking_number,
            'from_user_id'         => $actor->id,
            'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
            'to_user_id'           => $destUserId,
            'target_department_id' => $destDeptId,
            'sender_name'          => $actor->name,
            'action'               => 'forward',
            'instruction'          => "Approved by {$actor->name}. For final release to applicant.",
            'status'               => 'pending',
            'date_received'        => now(),
            'acting_for_user_id'   => $actingFor?->id,
        ]);

        // External: step 7 "Forwarded to Receiving Clerk", completed when the clerk releases it to the applicant
        $document->update([
            'status'                       => 'approved',
            'current_holder_department_id' => $destDeptId,
            'current_holder_id'            => $destUserId,
            'held_for_user_id'             => null,
            'current_step_index'           => 7,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Approve',
            description: 'Document approved and routed to Receiving Clerk for release.',
            actor: $actor,
            ipAddress: $ip
        );

        \App\Services\NotificationService::triggerDocumentReceiptNotification(
            document: $document,
            targetUserId: $destUserId,
            targetDeptId: $destDeptId,
            targetRole: 'Receiving Clerk',
            sender: $actor
        );

        $this->smsNotifier->readyForPickup($document);
        $this->emailNotifier->readyForPickup($document);

        return $document;
    }

    /**
     * Final approval of an internal document (the Mayor, or the last reviewing office when the Mayor filed it):
     * it is completed on the spot and the finished document — with every signature stamped — goes back to the
     * sender. The Receiving Clerk keeps the record (registration and trail) but has nothing to release.
     */
    protected function completeInternal(Document $document, User $actor, ?string $ip = null): Document
    {
        $sender = $document->submitted_by ? User::find($document->submitted_by) : null;
        $actingFor = $this->oic->actingFor($document, $actor);
        $this->mayoral->recordSigned($document, $actor, $actingFor ?? $actor, $this->oic->designationFor($document, $actor));

        RoutingSlip::create([
            'document_id'          => $document->document_id,
            'tracking_number'      => $document->tracking_number ?: ('PENDING-' . $document->reference_number),
            'from_user_id'         => $actor->id,
            'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
            'to_user_id'           => $sender?->id,
            'target_department_id' => $sender?->department_id ?? $document->department_id,
            'sender_name'          => $actor->name,
            'action'               => 'approve',
            'instruction'          => "Approved by {$actor->name}. The completed document is returned to the sender.",
            'status'               => 'completed',
            'date_received'        => now(),
            'acting_for_user_id'   => $actingFor?->id,
        ]);

        $document->update([
            'status'                       => 'completed',
            'completed_at'                 => now(),
            'current_holder_id'            => null,
            'current_holder_department_id' => null,
            'held_for_user_id'             => null,
            'current_step_index'           => $document->total_steps ?: 6,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Approve',
            description: "Final approval given by {$actor->name}.",
            actor: $actor,
            ipAddress: $ip
        );

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Completed',
            description: 'Internal document completed and returned to ' . ($sender?->name ?? 'the sender')
                . ' automatically after the final approval (no release by the Receiving Clerk needed).',
            actor: $actor,
            ipAddress: $ip
        );

        if ($sender && (int) $sender->id !== (int) $actor->id) {
            \App\Services\NotificationService::triggerDocumentReceiptNotification(
                document: $document,
                targetUserId: $sender->id,
                targetDeptId: $sender->department_id,
                sender: $actor,
                title: 'Document Approved & Completed'
            );
            $this->smsNotifier->documentCompleted($document, $sender);
            $this->emailNotifier->documentCompleted($document, $sender);
        }

        return $document;
    }

    public function releaseToApplicant(Document $document, User $actor, ?string $ip = null): Document
    {
        $stepIndex = $document->total_steps ?: ($document->is_internal ? 6 : 7);
        $document->update([
            'status'                       => 'completed',
            'completed_at'                 => now(),
            'current_holder_id'            => null,
            'current_holder_department_id' => null,
            'held_for_user_id'             => null,
            'current_step_index'           => $stepIndex,
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Release',
            description: 'Document officially released to applicant and marked as completed.',
            actor: $actor,
            ipAddress: $ip
        );

        $this->smsNotifier->documentReleased($document);
        $this->emailNotifier->documentReleased($document);

        return $document;
    }

    public function archive(Document $document, User $actor, ?string $ip = null): Document
    {
        $document->update([
            'status'       => 'archived',
            'completed_at' => $document->completed_at ?? now(),
        ]);

        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Archive',
            description: "Document moved to Central Archive Repository by {$actor->name}",
            actor: $actor,
            ipAddress: $ip
        );

        return $document;
    }

    /**
     * Slips that move a document without anyone passing it on: an OIC hand-over (and, on older documents, the
     * automatic "deemed" approval that was removed in Nov 2026)
     */
    public const SYSTEM_SLIP_ACTIONS = ['oic', 'deemed_approved'];

    /**
     * Whoever uploaded (filed) the document: a return always goes back to them, since only they may attach the
     * missing file or upload a corrected version. When that account is no longer active, someone stands in:
     * another Receiving Clerk for a document the clerk filed, otherwise the head of the uploader's office.
     */
    public function uploaderFor(Document $document): ?User
    {
        $uploader = $document->submitted_by ? User::with('role')->find($document->submitted_by) : null;
        if (!$uploader || $uploader->is_active) {
            return $uploader;
        }
        if ($uploader->hasRole('Receiving Clerk')) {
            $clerk = User::with('role')->where('is_active', true)
                ->whereHas('role', fn ($q) => $q->where('role_name', 'Receiving Clerk'))->first();
            if ($clerk) {
                return $clerk;
            }
        }

        return $uploader->department_id ? $this->resolveOfficeHead((int) $uploader->department_id) : null;
    }

    /**
     * A document is returned to its uploader from wherever it is, never one stop back: only the uploader may
     * attach the missing file or upload a corrected version. On a route, the approvals given so far are cleared
     * (kept as previously_approved_at) so everyone who approved it checks the correction again, in route order;
     * a signer signs again only if the main file changes. When the uploader holds it themselves (the Receiving
     * Clerk at release), it stays with them for correction.
     */
    public function returnDocument(Document $document, string $reason, User $actor, ?string $ip = null): Document
    {
        if (strtolower((string) $document->status) === 'returned') {
            throw ValidationException::withMessages(['reason' => 'This document is already returned for correction.']);
        }
        $uploader = $this->uploaderFor($document);
        if (!$uploader) {
            throw ValidationException::withMessages(['reason' => 'The person who uploaded this document could not be found, so it cannot be returned.']);
        }
        $actingFor = $this->oic->actingFor($document, $actor);
        $selfReturn = in_array((int) $uploader->id, [(int) $actor->id, (int) $actingFor?->id], true);
        // The returning office, captured before the holder changes
        $fromDeptId = $document->current_holder_department_id ?? $actor->department_id;
        // An uploader who is away: their Officer-in-Charge receives it
        $delivery = $selfReturn
            ? ['holder' => $actor, 'columns' => ['current_holder_id' => $actor->id, 'current_holder_department_id' => $fromDeptId, 'held_for_user_id' => $document->held_for_user_id], 'note' => '']
            : $this->deliveryTo($uploader, $uploader->department_id ?? $document->department_id);
        $targetHolder = $delivery['holder'] ?? $uploader;
        $targetDeptId = $delivery['columns']['current_holder_department_id'];

        $returnSlip = DB::transaction(function () use ($document, $reason, $actor, $ip, $uploader, $actingFor, $selfReturn, $fromDeptId, $delivery, $targetHolder, $targetDeptId) {
            $rechecks = 0;
            if ($document->route_based) {
                // SET reads the row as it was, so the earlier approval moves into previously_approved_at
                $rechecks = $document->routeStops()->whereNotNull('approved_at')->update([
                    'previously_approved_at' => DB::raw('approved_at'),
                    'approved_at'            => null,
                ]);
            }

            $document->update([
                'status'        => 'Returned',
                'return_reason' => $reason,
            ] + $delivery['columns']);

            $slip = RoutingSlip::create([
                'document_id'          => $document->document_id,
                'tracking_number'      => $document->tracking_number ?: ('RS-RET-' . $document->reference_number),
                'from_user_id'         => $actor->id,
                'from_department_id'   => $fromDeptId,
                'to_user_id'           => $targetHolder->id,
                'target_department_id' => $targetDeptId,
                'sender_name'          => $actor->name,
                'action'               => 'return',
                'instruction'          => "Returned to the uploader for correction: {$reason}" . $delivery['note'],
                'status'               => 'returned',
                'date_received'        => now(),
                'acting_for_user_id'   => $actingFor?->id,
            ]);

            $this->auditTrailService->logDocumentAction(
                document: $document,
                action: 'Return',
                description: ($selfReturn ? "Document kept for correction by {$targetHolder->name}" : "Document returned for correction to {$targetHolder->name}")
                    . ($delivery['columns']['held_for_user_id'] && (int) $targetHolder->id !== (int) $uploader->id ? " (Officer-in-Charge for {$uploader->name})" : '')
                    . ', who uploaded it.'
                    . ($rechecks ? " The {$rechecks} approval(s) given so far are checked again after the correction." : '')
                    . " Reason: {$reason}",
                actor: $actor,
                ipAddress: $ip
            );

            return $slip;
        });

        if (!$selfReturn) {
            \App\Services\NotificationService::triggerDocumentReceiptNotification(
                document: $document,
                targetUserId: $targetHolder->id,
                targetDeptId: $targetDeptId,
                targetRole: $targetHolder->role?->role_name,
                sender: $actor
            );
            $this->emailNotifier->documentReturned($document, $targetHolder, $actor, (int) $returnSlip->slip_id);
        }

        return $document;
    }

    /**
     * The uploader's own stops at the head of what is left of the route: sending the file on is their approval,
     * and their signature is stamped when their stop signs and the current version does not carry it yet.
     */
    public function approveOwnLeadingStops(Document $document, User $actingAs, User $actor, ?string $ip = null): void
    {
        $route = app(DocumentRoute::class);
        while (($stop = $route->nextStop($document)) && (int) $stop->user_id === (int) $actingAs->id) {
            if ($stop->signs) {
                $this->signatureService->stampIfDue($document, $actor, $ip);
            }
            $stop->update(['approved_at' => now()]);
        }
    }

    /**
     * The uploader corrects a returned document: supporting files kept next to the main file, or a corrected main
     * file ($mainFile) stored as a new version while the earlier versions are kept.
     *
     * Route-based documents then go through their route again from the first person still to approve: everyone
     * who approved before checks the correction (a "Re-check" step), then whoever returned it, then the rest.
     * Documents on the older fixed flow have no route to walk again, so they go straight back to whoever returned it.
     *
     * @param  \Illuminate\Http\UploadedFile[]  $files
     */
    public function resubmit(Document $document, array $files, ?string $note, User $actor, ?string $ip = null, ?UploadedFile $mainFile = null, ?string $ocrText = null): Document
    {
        if (strtolower((string) $document->status) !== 'returned') {
            throw ValidationException::withMessages(['files' => 'Only a returned document can be corrected and resubmitted.']);
        }
        if (!$mainFile && $files === []) {
            throw ValidationException::withMessages(['files' => 'Attach the corrected file or at least one supporting file.']);
        }

        $actingFor = $this->oic->actingFor($document, $actor);
        $actingAs = $actingFor ?? $actor;
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $reason = $note ?? 'Correction for: ' . ($document->return_reason ?: 'returned document');
        $version = preg_match('/^v?(\d+)\.(\d+)$/', (string) ($document->version ?: 'v1.0'), $m)
            ? 'v' . $m[1] . '.' . ((int) $m[2] + 1)
            : 'v1.1';

        // Older fixed-flow documents: back to whoever returned it (from the official's place when an OIC returned it)
        $returner = null;
        if (!$document->route_based) {
            $returnSlip = RoutingSlip::where('document_id', $document->document_id)->where('action', 'return')->orderByDesc('slip_id')->first();
            $returnerId = $returnSlip
                ? ($returnSlip->acting_for_user_id ?? $returnSlip->from_user_id)
                : AuditTrail::where('document_id', $document->document_id)->where('action', 'Return')->orderByDesc('audit_id')->value('user_id');
            $returner = $returnerId ? User::with('role')->find($returnerId) : null;
            if (!$returner) {
                throw ValidationException::withMessages(['files' => 'The office that returned this document could not be determined.']);
            }
        }

        $storedPaths = [];

        try {
            $delivery = DB::transaction(function () use ($document, $files, $note, $reason, $actor, $ip, $version, $mainFile, $ocrText, $actingFor, $actingAs, $returner, &$storedPaths) {
                $fileNames = [];
                $revision = null;
                if ($mainFile) {
                    $signedEarlierVersion = $document->signatories()->where('user_id', $actingAs->id)->whereNotNull('signed_at')->exists();
                    $revision = $this->revisionService->create($document, $mainFile, $reason, $actor, $ip, $ocrText);
                    $storedPaths[] = $revision->file_path;
                    $fileNames[] = "Version {$revision->version_number}: {$revision->file_name}";
                    $version = "v{$revision->version_number}.0";

                    // Fixed flow: sending the corrected file on is their approval of it, so they sign the new version now
                    if ($signedEarlierVersion && !$document->route_based) {
                        $this->signatureService->stampIfDue($document, $actor, $ip);
                    }
                }

                foreach ($files as $file) {
                    $path = $file->store('attachments', Document::FILE_DISK);
                    $storedPaths[] = $path;
                    $fileNames[] = $file->getClientOriginalName();

                    DocumentAttachment::create([
                        'document_id' => $document->document_id,
                        'user_id'     => $actor->id,
                        'file_name'   => $file->getClientOriginalName(),
                        'file_path'   => $path,
                        'file_size'   => $file->getSize(),
                        'file_type'   => $file->getClientMimeType(),
                        'reason'      => $reason,
                    ]);
                }

                $official = $returner;
                if ($document->route_based) {
                    // The uploader heading the route approves (and signs) their own stop as they resend it
                    $this->approveOwnLeadingStops($document, $actingAs, $actor, $ip);
                    $official = app(DocumentRoute::class)->nextStop($document)?->user;
                    if (!$official) {
                        // Nobody else left on the route: the correction finishes it
                        $document->update(['return_reason' => null, 'version' => $version]);
                        $this->logResubmitted($document, $fileNames, 'and the route is complete', $note, $actor, $ip);
                        $this->approveAndRouteToReceiving($document, $actor, $ip);

                        return null;
                    }
                }

                $delivery = $this->deliveryTo($official, $official->department_id ?? $document->department_id);
                $holder = $delivery['holder'] ?? $official;
                $recheck = $document->route_based;

                RoutingSlip::create([
                    'document_id'          => $document->document_id,
                    'tracking_number'      => $document->tracking_number ?: ('RS-RET-' . $document->reference_number),
                    'from_user_id'         => $actor->id,
                    'from_department_id'   => $actor->department_id ?? $document->current_holder_department_id,
                    'to_user_id'           => $holder->id,
                    'target_department_id' => $delivery['columns']['current_holder_department_id'],
                    'sender_name'          => $actor->name,
                    'action'               => 'resubmit',
                    'instruction'          => ($recheck ? 'Corrected and resent for re-check' : 'Corrected and resubmitted')
                        . ($revision ? " as Version {$revision->version_number}" : '') . ($note ? ": {$note}" : '.') . $delivery['note'],
                    'status'               => 'pending',
                    'date_received'        => now(),
                    'acting_for_user_id'   => $actingFor?->id,
                ]);

                $returnedAt = (int) $document->current_step_index;
                $document->update([
                    'status'        => 'Sent',
                    'return_reason' => null,
                    'version'       => $version,
                ] + $delivery['columns'] + ($recheck ? [] : [
                    // Fixed flow: back to the returner's acceptance point (Mayor stage 4 → accept 5, internal ≤2, external 1)
                    'current_step_index' => $returnedAt >= 4 ? 4 : ($document->is_internal ? min(max($returnedAt, 1), 2) : 1),
                ]));
                $this->mayoral->markReceived($document, $official, $actor);

                $this->logResubmitted($document, $fileNames, ($recheck ? 'and resent to ' : 'and sent back to ') . $holder->name . ($recheck ? ' for re-check' : ''), $note, $actor, $ip);

                return ['holder' => $holder, 'department_id' => $delivery['columns']['current_holder_department_id']];
            });
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk(Document::FILE_DISK)->delete($path);
            }
            throw $e;
        }

        if ($delivery) {
            \App\Services\NotificationService::triggerDocumentReceiptNotification(
                document: $document,
                targetUserId: $delivery['holder']->id,
                targetDeptId: $delivery['department_id'],
                targetRole: $delivery['holder']->role?->role_name,
                sender: $actor
            );
        }

        return $document;
    }

    private function logResubmitted(Document $document, array $fileNames, string $where, ?string $note, User $actor, ?string $ip): void
    {
        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Resubmitted',
            description: 'Correction submitted (' . implode(', ', $fileNames) . ") {$where}." . ($note ? " Note: {$note}" : ''),
            actor: $actor,
            ipAddress: $ip
        );
    }

    /**
     * LGC Sec. 54: the Mayor (or the Acting Mayor) vetoes an ordinance / resolution, stating the reasons. It is
     * closed as "Vetoed" and goes back to whoever filed it with the veto message.
     */
    public function veto(Document $document, string $reasons, User $actor, ?string $ip = null): Document
    {
        $document->loadMissing(['type', 'submitter']);
        $actingFor = $this->oic->actingFor($document, $actor);
        $designation = $this->oic->designationFor($document, $actor);

        if (!$document->requiresMayoralAction()) {
            throw ValidationException::withMessages(['reasons' => 'Only ordinances and resolutions can be vetoed.']);
        }
        if (!MayoralActionService::isMayor($actingFor ?? $actor)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only the City Mayor, or the Acting Mayor while one is designated, can veto an ordinance or resolution.');
        }
        if ($document->isClosed()) {
            throw ValidationException::withMessages(['reasons' => 'This document is already closed.']);
        }
        if ($this->mayoral->finalAction($document)) {
            throw ValidationException::withMessages(['reasons' => 'The Mayor has already acted on this document.']);
        }
        if (strtolower((string) $document->status) === 'returned') {
            throw ValidationException::withMessages(['reasons' => 'This document was returned for correction. Wait for it to come back before acting on it.']);
        }

        $filer = $document->submitter;

        DB::transaction(function () use ($document, $reasons, $actor, $ip, $actingFor, $designation, $filer) {
            $this->mayoral->recordVeto($document, $reasons, $actor, $designation);

            RoutingSlip::create([
                'document_id'          => $document->document_id,
                'tracking_number'      => $document->tracking_number ?: ('PENDING-' . $document->reference_number),
                'from_user_id'         => $actor->id,
                'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
                'to_user_id'           => $filer?->id,
                'target_department_id' => $filer?->department_id ?? $document->department_id,
                'sender_name'          => $actor->name,
                'action'               => 'veto',
                'instruction'          => "Vetoed by {$actor->name} (LGC Sec. 54). Reasons: {$reasons}",
                'status'               => 'vetoed',
                'date_received'        => now(),
                'acting_for_user_id'   => $actingFor?->id,
            ]);

            $document->update([
                'status'                       => Document::STATUS_VETOED,
                'completed_at'                 => now(),
                'current_holder_id'            => null,
                'current_holder_department_id' => null,
                'held_for_user_id'             => null,
            ]);

            $this->auditTrailService->logDocumentAction(
                document: $document,
                action: 'Vetoed',
                description: "Vetoed by {$actor->name} under LGC Sec. 54 and returned to " . ($filer?->name ?? 'the filer') . ". Reasons: {$reasons}",
                actor: $actor,
                ipAddress: $ip
            );
        });

        if ($filer && (int) $filer->id !== (int) $actor->id) {
            \App\Services\NotificationService::triggerDocumentReceiptNotification(
                document: $document,
                targetUserId: $filer->id,
                targetDeptId: $filer->department_id,
                sender: $actor,
                title: 'Document Vetoed by the Mayor'
            );
        }

        return $document;
    }

    public function forward(Document $document, array $params, User $actor, ?string $ip = null): Document
    {
        $destDeptId = $params['forward_to_department'];
        $destUserId = $params['forward_to_user'] ?? null;
        $instruction = $params['instruction'] ?? null;

        if (!$destUserId && $destDeptId) {
            $destUserId = $this->resolveOfficeHead((int) $destDeptId)?->id;
        }
        $actingFor = $this->oic->actingFor($document, $actor);
        $official = $destUserId ? User::find($destUserId) : null;
        $delivery = $this->deliveryTo($official, (int) $destDeptId);
        $destUserId = $delivery['holder']?->id ?? $destUserId;

        RoutingSlip::create([
            'document_id'          => $document->document_id,
            'tracking_number'      => $document->tracking_number,
            'from_user_id'         => $actor->id,
            'from_department_id'   => $document->current_holder_department_id ?? $actor->department_id,
            'to_user_id'           => $destUserId,
            'target_department_id' => $destDeptId,
            'sender_name'          => $actor->name,
            'action'               => 'forward',
            'instruction'          => trim(($instruction ?? '') . $delivery['note']) ?: null,
            'status'               => 'pending',
            'date_received'        => now(),
            'acting_for_user_id'   => $actingFor?->id,
        ]);

        $document->update([
            'current_holder_department_id' => $delivery['columns']['held_for_user_id'] ? $delivery['columns']['current_holder_department_id'] : $destDeptId,
            'current_holder_id'            => $destUserId,
            'held_for_user_id'             => $delivery['columns']['held_for_user_id'],
            'status'                       => 'Ongoing',
            'current_step_index'           => max((int) $document->current_step_index, 4),
        ]);
        $this->mayoral->markReceived($document, $official, $actor);

        $deptName = Department::find($destDeptId)?->department_name ?? 'destination';
        $this->auditTrailService->logDocumentAction(
            document: $document,
            action: 'Forward',
            description: "Document forwarded to {$deptName}" . ($instruction ? ": {$instruction}" : ''),
            actor: $actor,
            ipAddress: $ip
        );

        \App\Services\NotificationService::triggerDocumentReceiptNotification(
            document: $document,
            targetUserId: $destUserId,
            targetDeptId: $destDeptId,
            targetRole: 'Department Head',
            sender: $actor
        );

        return $document;
    }
}
