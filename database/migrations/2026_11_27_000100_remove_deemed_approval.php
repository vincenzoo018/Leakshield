<?php

use App\Models\Document;
use App\Services\Document\DocumentRoute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TrackNGo no longer approves documents on its own when a deadline passes ("deemed approved"): an approval nobody
 * gave looks like a tampered process. The person holding a late document gets overdue notices instead.
 *
 * Documents still waiting at the Receiving Clerk because of an automatic approval go back to whoever held them when
 * it happened, with the status they had, and their overdue notices are reopened. Documents already released keep
 * their history. The audit trail keeps the old entries and records the withdrawal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('documents', 'deemed_approved_at')) {
            return;
        }

        $sentBack = $this->sendBackWaitingDocuments();

        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['deemed_approved_at', 'deemed_approval_basis']);
        });

        // Route-based documents: recompute the current step now that the route is open again
        foreach (Document::whereIn('document_id', $sentBack)->where('route_based', true)->get() as $document) {
            app(DocumentRoute::class)->sync($document);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('documents', 'deemed_approved_at')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            $table->dateTime('deemed_approved_at')->nullable();
            $table->string('deemed_approval_basis', 40)->nullable();
        });
    }

    /** @return int[] ids of the documents sent back */
    private function sendBackWaitingDocuments(): array
    {
        $now = now();
        $ids = [];

        $documents = DB::table('documents')->whereRaw('LOWER(status) = ?', ['deemed_approved'])->get();

        foreach ($documents as $document) {
            DB::transaction(function () use ($document, $now, &$ids) {
                $slip = DB::table('routing_slips')
                    ->where('document_id', $document->document_id)
                    ->where('action', 'deemed_approved')
                    ->orderByDesc('slip_id')
                    ->first();

                $holderId = $slip?->from_user_id;
                $departmentId = $slip?->from_department_id ?? $document->current_holder_department_id;
                $holderName = ($holderId ? DB::table('users')->where('id', $holderId)->value('name') : null)
                    ?? DB::table('departments')->where('department_id', $departmentId)->value('department_name')
                    ?? 'the processing office';

                // The automatic approval did not move the step, so the fixed-flow status follows from it
                $status = $document->route_based ? 'in_review' : match ((int) $document->current_step_index) {
                    0, 1    => 'submitted',
                    3       => 'endorsed',
                    default => 'in_review',
                };

                DB::table('documents')->where('document_id', $document->document_id)->update([
                    'status'                       => $status,
                    'current_holder_id'            => $holderId,
                    'current_holder_department_id' => $departmentId,
                    'updated_at'                   => $now,
                ]);

                if ($slip) {
                    DB::table('routing_slips')->where('slip_id', $slip->slip_id)->delete();
                }
                DB::table('mayoral_action')->where('document_id', $document->document_id)->where('action', 'deemed_approved')->delete();

                // Notices closed only because of the automatic approval are open again
                $reopened = DB::table('arta_escalations')
                    ->where('document_id', $document->document_id)
                    ->where('resolved', true)
                    ->where('resolution_notes', 'like', '%deemed approved%')
                    ->update(['resolved' => false, 'resolved_at' => null, 'resolved_by' => null, 'resolution_notes' => null, 'updated_at' => $now]);
                if ($reopened) {
                    DB::table('documents')->where('document_id', $document->document_id)->update(['is_escalated' => true]);
                }

                DB::table('system_notifications')->where('document_id', $document->document_id)
                    ->where(fn ($q) => $q->where('type', 'arta_deemed_approved')->orWhere('title', 'like', 'Document Deemed Approved%'))
                    ->delete();

                DB::table('audit_trail')->insert([
                    'category'     => 'action',
                    'document_id'  => $document->document_id,
                    'document_ref' => $document->reference_number,
                    'user_id'      => null,
                    'user_role'    => 'System',
                    'department'   => DB::table('departments')->where('department_id', $departmentId)->value('department_name'),
                    'action'       => 'Automatic Approval Withdrawn',
                    'description'  => "TrackNGo no longer approves documents automatically when a deadline passes. Sent back to {$holderName} to be processed; overdue notices continue until it is acted on.",
                    'ip_address'   => null,
                    'timestamp'    => $now,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);

                $ids[] = (int) $document->document_id;
            });
        }

        return $ids;
    }
};
