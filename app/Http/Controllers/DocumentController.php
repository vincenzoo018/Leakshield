<?php

namespace App\Http\Controllers;

use App\Contracts\DocumentServiceInterface;
use App\Http\Requests\StoreDocumentRequest;
use App\Http\Requests\StoreDocumentRevisionRequest;
use App\Models\Document;
use App\Models\DocumentRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use App\Contracts\AuditTrailServiceInterface;
use App\Services\User\DocumentPinService;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function __construct(
        protected DocumentServiceInterface $documentService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $documents = $this->documentService->getDocumentsForUser($request->user() ?: auth()->user());
        return response()->json($documents);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $document = $this->documentService->getDocumentWithConfidentialityGuard((int) $id, $request->user() ?: auth()->user());
        return response()->json($document);
    }

    public function ocrWorkspace($id)
    {
        return Inertia::render('receiving/documents/OcrWorkspace', [
            'dbDocument' => Document::find($id),
            'documentId' => $id,
        ]);
    }

    /**
     * Role document page ($view comes from the route defaults). Confidential contents — file, text,
     * comments, attachments, signature images — only reach the sender, the people on its route and its
     * signatories. On an internal document the Receiving Clerk gets the record and the progress bar only.
     */
    public function page(Request $request, $id, string $view)
    {
        $user = $request->user() ?: auth()->user();
        $document = Document::with([
            'submitter', 'department', 'type', 'currentHolderDepartment', 'currentHolder', 'client', 'linkedDocument',
            'destinationDepartment', 'destinationUser',
            'routingSlips.fromUser', 'routingSlips.toUser', 'routingSlips.fromDepartment', 'routingSlips.targetDepartment',
            'signatories.user.role', 'signatories.user.department', 'signatories.signature.signer',
        ])->findOrFail($id);
        $canView = $document->contentsVisibleTo($user);
        if ($document->route_based) {
            // Steps for the progress bar and where approving sends it next
            $document->setAttribute('route_info', app(\App\Services\Document\DocumentRoute::class)->present($document));
        }
        // Every return goes back to the uploader; the Return dialog names them
        $uploader = app(\App\Services\Document\DocumentWorkflowService::class)->uploaderFor($document);
        $document->setAttribute('return_to', $uploader ? ['name' => $uploader->name, 'is_you' => (int) $uploader->id === (int) $user->id] : null);
        // Deadline, extension, the Mayor's 10 days and the Officer-in-Charge (and what this viewer may do)
        $document->setAttribute('compliance', app(\App\Services\Document\DocumentCompliancePresenter::class)->present($document, $user));
        // Versions of the main file (for those who may open it) and whether this viewer may edit the details or
        // upload a new version; the server checks again on every request
        $revisions = app(\App\Services\Document\DocumentRevisionService::class);
        $document->setAttribute('revision_info', $canView ? $revisions->present($document) : null);
        $document->setAttribute('abilities', $revisions->abilities($document, $user));
        // Internal documents never pass through the clerk: the page shows where the paper original is kept, and
        // whoever has the document records it there
        $paper = $document->is_internal ? $document->physicalLocations()->with(['department', 'recorder'])->first() : null;
        $document->setAttribute('paper_location', [
            'current'    => $paper ? [
                'office'      => $paper->department?->department_name,
                'cabinet'     => $paper->cabinet,
                'box'         => $paper->box,
                'remarks'     => $paper->remarks,
                'recorded_by' => $paper->recorder?->name,
                'recorded_at' => $paper->created_at?->toIso8601String(),
            ] : null,
            'can_record' => (bool) $document->is_internal && $document->paperLocationRecordableBy($user),
        ]);

        // Internal document opened by the Receiving Clerk: record and progress bar only
        $recordOnly = $document->isRecordOnlyFor($user);
        $document->setAttribute('record_only', $recordOnly);
        if ($recordOnly) {
            $document->setRelation('routingSlips', collect());
            $document->setRelation('signatories', collect());
            $document->setAttribute('compliance', null);
            $document->setAttribute('paper_location', null);
            // No deadline either: due dates and the overdue flag stay with the offices handling it
            $document->setAttribute('arta_due_date', null);
            $document->setAttribute('mayor_action_due_date', null);
            $document->setAttribute('is_escalated', false);
        }

        return Inertia::render($view, [
            'dbDocument'    => $document,
            'dbAuditTrail'  => $recordOnly ? [] : \App\Models\AuditTrail::with(['user.role', 'user.department'])->where('document_id', $id)->orderBy('timestamp', 'asc')->get(),
            'dbDepartments' => \App\Models\Department::all(),
            // Edit Metadata: the document type list
            'dbDocumentTypes' => \App\Models\DocumentType::orderBy('type_name')->get(['type_id', 'type_name']),
            'dbUsers'       => \App\Models\User::leftJoin('roles', 'users.role_id', '=', 'roles.role_id')
                ->leftJoin('departments', 'users.department_id', '=', 'departments.department_id')
                ->select('users.*', 'roles.role_name', 'departments.department_name')
                // LeakShield roles are never offered as document recipients
                ->where(fn ($q) => $q->whereNull('roles.role_name')->orWhereNotIn('roles.role_name', \App\Models\User::NON_DOCUMENT_ROLES))
                ->get(),
            'dbComments'    => $canView ? $this->commentsQuery($id)->get() : [],
            'dbAttachments' => $canView
                ? \App\Models\DocumentAttachment::with(['user.role'])->where('document_id', $id)->orderBy('created_at', 'asc')->get()
                : [],
        ]);
    }

    /**
     * Save text read from the main document file by OCR in the browser (e.g. "Scan Text" on a document whose
     * text could not be read at upload). Only people who can open the document may set it.
     */
    public function saveOcrText(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'ocr_text' => 'required|string|max:4000000',
        ]);

        $actor = $request->user() ?: auth()->user();
        $document = Document::findOrFail($id);
        if (!$document->contentsVisibleTo($actor)) {
            return response()->json(['message' => 'This document is confidential. Only its sender and recipients can open it.'], 403);
        }

        $text = trim($validated['ocr_text']);
        if ($text !== trim((string) $document->ocr_text)) {
            $document->update(['ocr_text' => $text]);

            app(AuditTrailServiceInterface::class)->logDocumentAction(
                document: $document,
                action: 'OCR Text Updated',
                description: 'Text read from the document file by OCR (' . number_format(mb_strlen($text)) . ' characters).',
                actor: $actor,
                ipAddress: $request->ip()
            );
        }

        return response()->json(['message' => 'OCR text saved.']);
    }

    private function commentsQuery($documentId)
    {
        return DB::table('document_comments')
            ->where('document_id', $documentId)
            ->join('users', 'document_comments.user_id', '=', 'users.id')
            ->leftJoin('roles', 'users.role_id', '=', 'roles.role_id')
            ->select(
                'document_comments.*',
                DB::raw("TRIM(CONCAT_WS(' ', users.first_name, users.middle_name, users.last_name)) as user_name"),
                'roles.role_name as user_role'
            )
            ->orderBy('created_at', 'desc');
    }

    public function store(StoreDocumentRequest $request)
    {
        $actor = $request->user() ?: auth()->user();
        $file = $request->file('file');

        $document = $this->documentService->createDocument($request->validated(), $file, $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json([
                'message'  => 'Document submitted successfully.',
                'document' => $document,
            ], 201);
        }

        $document->loadMissing(['currentHolder', 'currentHolderDepartment']);

        return redirect()->back()
            ->with('success', 'Document submitted successfully. Tracking: ' . $document->tracking_number)
            ->with('created_document', [
                'document_id'      => $document->document_id,
                'reference_number' => $document->reference_number,
                'tracking_number'  => $document->tracking_number,
                // Its first recipient (internal documents are registered automatically and go straight to them)
                'recipient_name'   => $document->currentHolder?->name,
                'recipient_office' => $document->currentHolderDepartment?->department_name,
            ]);
    }

    public function receive(Request $request, $id)
    {
        return $this->accept($request, $id);
    }

    public function accept(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'accept', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document accepted successfully.', 'document' => $document]);
        }

        return redirect()->back()->with('success', 'Document accepted successfully');
    }

    /** Route-based documents: approve (and sign, when this stop signs) and send it to the next person on the route. */
    public function approveOnRoute(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'approveRoute', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document approved.', 'document' => $document]);
        }

        return redirect()->back()->with('success', 'Document approved and sent on its route.');
    }

    public function review(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'review', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document reviewed successfully.', 'document' => $document]);
        }

        return redirect()->back()->with('success', 'Document reviewed successfully');
    }

    public function endorse(Request $request, $id)
    {
        $request->validate([
            'destination_type' => 'required|in:department,user,role',
            'destination_id'   => 'required',
            'remarks'          => 'nullable|string',
        ]);

        // LeakShield's DPO and Security Analyst accounts never receive documents
        $leakShieldTarget = match ($request->input('destination_type')) {
            'user'  => \App\Models\User::whereKey($request->input('destination_id'))
                ->whereHas('role', fn ($q) => $q->whereIn('role_name', \App\Models\User::NON_DOCUMENT_ROLES))->exists(),
            'role'  => \App\Models\Role::whereKey($request->input('destination_id'))->whereIn('role_name', \App\Models\User::NON_DOCUMENT_ROLES)->exists(),
            default => false,
        };
        if ($leakShieldTarget) {
            throw \Illuminate\Validation\ValidationException::withMessages(['destination_id' => 'LeakShield accounts (Data Protection Officer, Security Analyst) do not receive documents.']);
        }

        $actor = $request->user() ?: auth()->user();
        $stamps = $this->signatureDue((int) $id, $actor);
        $document = $this->documentService->executeWorkflowAction((int) $id, 'endorse', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document endorsed successfully.', 'document' => $document, 'signature_stamped' => $stamps]);
        }

        return redirect()->back()->with('success', 'Document endorsed successfully')->with('signature_stamped', $stamps);
    }

    /** Whether the actor's registered signature will be stamped by this approval (shown back to them). */
    private function signatureDue(int $documentId, $actor): bool
    {
        return \App\Models\DocumentSignatory::where('document_id', $documentId)
            ->where('user_id', $actor->id)
            ->whereNull('signed_at')
            ->exists();
    }


    public function link(Request $request, $id)
    {
        $request->validate([
            'tracking_number' => 'required|string|exists:documents,tracking_number',
        ]);

        $actor = $request->user() ?: auth()->user();
        $this->documentService->executeWorkflowAction((int) $id, 'link', $request->all(), $actor, $request->ip());

        return redirect()->back()->with('success', 'Document linked successfully');
    }

    public function approveAndRouteToReceiving(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $stamps = $this->signatureDue((int) $id, $actor);
        $document = $this->documentService->executeWorkflowAction((int) $id, 'approveAndRouteToReceiving', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document approved successfully.', 'document' => $document, 'signature_stamped' => $stamps]);
        }

        // Internal documents are completed by the final approval; external ones go to the clerk for release
        $message = $document->is_internal
            ? 'Document approved and completed. It has been returned to the sender.'
            : 'Document approved and routed to Receiving Clerk.';

        return redirect()->back()->with('success', $message)->with('signature_stamped', $stamps);
    }

    public function releaseToApplicant(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'releaseToApplicant', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document released successfully.', 'document' => $document]);
        }

        return redirect()->back()->with('success', 'Document successfully released to the applicant.');
    }

    public function archiveDocument(Request $request, $id)
    {
        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'archive', $request->all(), $actor, $request->ip());

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Document archived successfully.', 'document' => $document]);
        }

        return redirect()->back()->with('success', 'Document moved to Archived module.');
    }

    public function returnDocument(Request $request, $id)
    {
        $request->validate([
            'reason' => 'required|string',
        ]);

        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'return', $request->all(), $actor, $request->ip());
        $document->loadMissing('currentHolder');
        $holder = $document->currentHolder;

        return redirect()->back()->with('success', $holder && (int) $holder->id === (int) $actor->id
            ? 'Document kept with you for correction.'
            : 'Document returned to ' . ($holder?->name ?? 'the uploader') . ' for correction.');
    }

    public function forward(Request $request, $id)
    {
        $request->validate([
            'forward_to_department' => 'required|exists:departments,department_id',
            'forward_to_user'       => 'nullable|exists:users,id',
            'instruction'           => 'nullable|string',
        ]);

        $actor = $request->user() ?: auth()->user();
        $stamps = $this->signatureDue((int) $id, $actor);
        $this->documentService->executeWorkflowAction((int) $id, 'forward', $request->all(), $actor, $request->ip());

        return redirect()->back()->with('success', 'Document forwarded successfully')->with('signature_stamped', $stamps);
    }

    public function addComment(Request $request, $id)
    {
        $request->validate([
            'comment'     => 'required|string|max:2000',
            'quoted_text' => 'nullable|string|max:2000',
        ]);

        $actor = $request->user() ?: auth()->user();
        $this->documentService->addComment((int) $id, $request->comment, $actor, $request->ip(), $request->input('quoted_text'));

        return redirect()->back()->with('success', 'Note added successfully');
    }

    public function resubmit(Request $request, $id)
    {
        // mode=version: the corrected main file becomes a new version (earlier versions are kept), with a reason
        if ($request->input('mode') === 'version') {
            Gate::authorize('createRevision', Document::findOrFail($id));
            $request->validate(StoreDocumentRevisionRequest::fileRules('main_file') + [
                'note'     => 'required|string|min:5|max:500',
                'ocr_text' => 'nullable|string',
            ], StoreDocumentRevisionRequest::fileMessages('main_file') + [
                'note.required' => 'Give the reason for the corrected version.',
                'note.min'      => 'Describe the correction in a few words.',
            ]);
        } else {
            $request->validate([
                'files'   => 'required|array|min:1|max:' . StoreDocumentRequest::MAX_FILES,
                'files.*' => 'file|mimes:' . implode(',', StoreDocumentRequest::VIEWABLE_TYPES) . '|max:' . StoreDocumentRequest::APP_MAX_UPLOAD_KB,
                'note'    => 'nullable|string|max:500',
            ], [
                'files.required'   => 'Attach at least one corrected or missing file.',
                'files.max'        => 'Attach up to ' . StoreDocumentRequest::MAX_FILES . ' files at a time.',
                'files.*.mimes'    => 'Files must be PDF, Word (.docx) or images (PNG/JPG).',
                'files.*.max'      => 'Each file must not be larger than ' . (StoreDocumentRequest::APP_MAX_UPLOAD_KB / 1024) . ' MB.',
                'files.*.uploaded' => 'A file could not be uploaded. The server accepts files up to ' . StoreDocumentRequest::maxUploadLabel() . '.',
            ]);
        }

        $actor = $request->user() ?: auth()->user();
        $document = $this->documentService->executeWorkflowAction((int) $id, 'resubmit', [
            'files'     => $request->input('mode') === 'version' ? [] : $request->file('files', []),
            'note'      => $request->input('note'),
            'main_file' => $request->input('mode') === 'version' ? $request->file('main_file') : null,
            'ocr_text'  => $request->input('ocr_text'),
        ], $actor, $request->ip());

        $document->load('currentHolder');
        $to = $document->currentHolder?->name ?? 'the reviewer';

        return redirect()->back()->with('success', $document->route_based
            ? "Correction resent to {$to} for re-check."
            : "Correction submitted and sent back to {$to}.");
    }

    public function addAttachment(Request $request, $id)
    {
        $request->validate([
            'file'        => 'required|file|mimes:' . implode(',', StoreDocumentRequest::VIEWABLE_TYPES) . '|max:' . StoreDocumentRequest::APP_MAX_UPLOAD_KB,
            'description' => 'required|string',
        ], [
            'file.uploaded' => 'The file could not be uploaded. The server accepts files up to ' . StoreDocumentRequest::maxUploadLabel() . '.',
        ]);

        $actor = $request->user() ?: auth()->user();
        $this->documentService->addAttachment((int) $id, $request->file('file'), $request->description, $actor, $request->ip());

        return redirect()->back()->with('success', 'Attachment added successfully');
    }

    public function export($id, Request $request)
    {
        // Every download / export asks for the account's document PIN (not the login password)
        $request->validate([
            'pin' => 'required|string|max:12',
        ], [
            'pin.required' => 'Enter your 6-digit document PIN.',
        ]);

        $user = $request->user() ?: auth()->user();
        $check = app(DocumentPinService::class)->check($user, $request->input('pin'));
        if ($check['code'] !== DocumentPinService::OK) {
            return response()->json(['message' => $check['message'], 'code' => $check['code']], $check['code'] === DocumentPinService::LOCKED ? 429 : 403);
        }

        // List exports (id 0) only need the PIN check; the CSV itself is built in the browser
        if ((int) $id === 0) {
            return response()->json(['verified' => true]);
        }

        $document = Document::findOrFail($id);
        if (!$document->contentsVisibleTo($user)) {
            return response()->json(['message' => 'This document is confidential. Only its sender and recipients can download it.'], 403);
        }

        // An earlier version of the main file (revision_id; with variant=signed, the copy signed on that version),
        // the signed copy, a correction / supporting file attached to the document, or the main document file
        $signedCopy = $request->input('variant') === 'signed';
        $revision = $request->filled('revision_id')
            ? DocumentRevision::where('document_id', $document->document_id)->findOrFail($request->input('revision_id'))
            : null;
        $attachment = !$signedCopy && !$revision && $request->filled('attachment_id')
            ? \App\Models\DocumentAttachment::where('document_id', $document->document_id)->findOrFail($request->input('attachment_id'))
            : null;
        $storedPath = match (true) {
            $revision !== null => $signedCopy ? $revision->signed_file_path : $revision->file_path,
            $signedCopy        => $document->signed_file_path,
            default            => $attachment?->file_path ?? $document->attachment_path,
        };

        if (!$storedPath || !Storage::disk(Document::FILE_DISK)->exists($storedPath)) {
            return response()->json(['message' => 'Original document file is not found on disk.'], 404);
        }

        $currentVersion = $document->currentVersionNumber();
        // A paper copy from the Archived page: the browser lays the file out (PDF, image or Word) and prints it
        $printing = $request->input('purpose') === 'print';
        $what = match (true) {
            $revision !== null   => $signedCopy ? "Signed copy of Version {$revision->version_number}" : "Version {$revision->version_number} ({$revision->file_name})",
            $signedCopy          => 'Final signed copy',
            $attachment !== null => "Attached file {$attachment->file_name}",
            $currentVersion > 1  => "Document (Version {$currentVersion})",
            default              => 'Original document',
        };
        app(AuditTrailServiceInterface::class)->logDocumentAction(
            document: $document,
            action: $printing ? 'Printed' : 'Exported',
            description: $what . ($printing ? ' printed after PIN verification' : ' downloaded after PIN verification'),
            actor: $user,
            ipAddress: $request->ip()
        );

        $reference = $document->reference_number;
        // Signed copies of Word files stay Word files
        $extension = pathinfo($storedPath, PATHINFO_EXTENSION) ?: 'pdf';
        $downloadName = match (true) {
            $revision !== null   => ($signedCopy ? 'Signed_' : 'Document_') . "{$reference}_v{$revision->version_number}.{$extension}",
            $signedCopy          => "Signed_{$reference}.{$extension}",
            $attachment !== null => $attachment->file_name,
            default              => "Document_{$reference}.{$extension}",
        };

        return response()->download(Storage::disk(Document::FILE_DISK)->path($storedPath), $downloadName);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        $request->validate([
            'title'          => 'sometimes|required|string',
            'classification' => 'sometimes|required|string',
        ]);

        $actor = $request->user() ?: auth()->user();
        $this->documentService->updateDocument((int) $id, $request->only(['title', 'classification']), $actor, $request->ip());

        return redirect()->back()->with('success', 'Document updated successfully.');
    }

    public function destroy(Request $request, $id): RedirectResponse
    {
        $actor = $request->user() ?: auth()->user();
        $this->documentService->deleteDocument((int) $id, $actor, $request->ip());

        return redirect()->back()->with('success', 'Document deleted successfully.');
    }

    public function getComments(Request $request, $id): JsonResponse
    {
        $document = Document::findOrFail($id);
        if (!$document->contentsVisibleTo($request->user())) {
            return response()->json([]);
        }

        return response()->json($this->commentsQuery($id)->get());
    }

    /**
     * Things done in the browser that the trail records (exporting the OCR text). Only these fixed entries can be
     * written, worded by the server, so nobody can forge workflow history (e.g. a fake "Approve") from the browser.
     */
    private const BROWSER_LOGGED_ACTIONS = [
        'ocr_txt'  => ['Exported', 'OCR text exported as a .txt file.'],
        'ocr_json' => ['Exported', 'OCR text exported as a .json file.'],
    ];

    public function logAction(Request $request, $id): JsonResponse
    {
        $request->validate([
            'event' => 'required|string|in:' . implode(',', array_keys(self::BROWSER_LOGGED_ACTIONS)),
        ]);

        $actor = $request->user() ?: auth()->user();
        $document = Document::findOrFail($id);
        if (!$document->contentsVisibleTo($actor)) {
            return response()->json(['message' => 'Only the people handling this document can export its text.'], 403);
        }
        [$action, $description] = self::BROWSER_LOGGED_ACTIONS[$request->input('event')];

        app(AuditTrailServiceInterface::class)->logDocumentAction(
            document: $document,
            action: $action,
            description: $description,
            actor: $actor,
            ipAddress: $request->ip()
        );

        return response()->json(['message' => 'Action logged successfully.']);
    }

    public function getTimelineSync(Request $request, $id): JsonResponse
    {
        $document = Document::with([
            'submitter.role',
            'department',
            'currentHolder.role',
            'currentHolderDepartment',
            'destinationDepartment'
        ])->findOrFail($id);

        $auditTrail = \App\Models\AuditTrail::with(['user.role'])
            ->where('document_id', $id)
            ->orderBy('timestamp', 'desc')
            ->get();

        $canView = $document->contentsVisibleTo($request->user());
        $comments = $canView ? $this->commentsQuery($id)->get() : [];
        $attachments = $canView
            ? \App\Models\DocumentAttachment::with(['user.role'])->where('document_id', $id)->orderBy('created_at', 'asc')->get()
            : [];

        return response()->json([
            'document' => [
                'document_id'                  => $document->document_id,
                'reference_number'             => $document->reference_number,
                'tracking_number'              => $document->tracking_number,
                'title'                        => $document->visibleTitle(),
                'status'                       => $document->status,
                'current_step_index'           => $document->current_step_index,
                'total_steps'                  => $document->total_steps,
                'route_based'                  => (bool) $document->route_based,
                'route_info'                   => $document->route_based ? app(\App\Services\Document\DocumentRoute::class)->present($document) : null,
                'is_internal'                  => (bool) $document->is_internal,
                'is_escalated'                 => (bool) $document->is_escalated,
                'return_reason'                => $canView ? $document->return_reason : null,
                'submitted_by'                 => $document->submitted_by,
                'submitted_by_name'            => $document->submitter?->name,
                'department_id'                => $document->department_id,
                'department_name'              => $document->department?->department_name,
                'current_holder_id'            => $document->current_holder_id,
                'current_holder_name'          => $document->currentHolder?->name,
                'current_holder_role'          => $document->currentHolder?->role?->role_name,
                'current_holder_department_id' => $document->current_holder_department_id,
                'current_holder_department_name' => $document->currentHolderDepartment?->department_name,
                'destination_department_id'    => $document->destination_department_id,
                'destination_department_name'  => $document->destinationDepartment?->department_name,
                'date_filed'                   => $document->date_filed?->toISOString(),
                'created_at'                   => $document->created_at?->toISOString(),
                'updated_at'                   => $document->updated_at?->toISOString(),
                'completed_at'                 => $document->completed_at?->toISOString(),
            ],
            'status'             => $document->status,
            'return_reason'      => $canView ? $document->return_reason : null,
            'current_step_index' => $document->current_step_index,
            'auditTrail'         => $auditTrail,
            'comments'           => $comments,
            'attachments'        => $attachments,
        ]);
    }

    /** Workflow steps shown on the public tracking page, worded for the public (internal remarks never leave the system) */
    private const PUBLIC_TIMELINE = [
        'submit'                    => 'Submitted',
        'register'                  => 'Registered by the Receiving Office',
        'accepted'                  => 'Received and accepted',
        'review'                    => 'Under review',
        'endorse'                   => 'Forwarded to the next office',
        'forward'                   => 'Forwarded to the next office',
        'approve'                   => 'Approved',
        'return'                    => 'Returned for corrections',
        'resubmitted'               => 'Corrections submitted',
        'digital signature stamped' => 'Signed by an authorized official',
        'all signatures complete'   => 'All required signatures complete',
        'release'                   => 'Released to the applicant',
        'completed'                 => 'Completed',
        'processing period extended' => 'Processing period extended once (written notice issued)',
        'mayoral period started'    => 'Received by the Office of the Mayor',
        'vetoed'                    => 'Vetoed by the City Mayor',
    ];

    /**
     * Public tracking (QR code / tracking number, no login). The progress bar is exactly the one inside TrackNGo
     * (same steps, office and person, same live status); the applicant appears by initials only, and no e-mails,
     * phone numbers, IP addresses or remarks are exposed.
     *
     * Only external documents are public. Internal documents are confidential to the offices: the portal answers
     * exactly as for a number that does not exist, except to signed-in staff who may open the document in TrackNGo.
     */
    public function trackPublicDocument(Request $request, $trackingNumber): JsonResponse
    {
        $trackingNumber = strtoupper(trim($trackingNumber));
        // Routing slips printed before registration carry "PENDING-<reference number>"
        $reference = preg_replace('/^PENDING-/', '', $trackingNumber);
        $document = Document::with(['department', 'currentHolderDepartment', 'submitter.role', 'type', 'extension'])
            ->where('tracking_number', $trackingNumber)
            ->orWhere('reference_number', $reference)
            ->first();

        if (!$document || ($document->is_internal && !$this->staffMayTrack($document, $request->user()))) {
            return response()->json(['message' => 'Document not found'], 404);
        }

        $timeline = \App\Models\AuditTrail::with('user')->where('document_id', $document->document_id)
            ->orderBy('timestamp', 'desc')
            // Several steps can happen within the same second
            ->orderBy('audit_id', 'desc')
            ->get()
            ->filter(fn ($entry) => isset(self::PUBLIC_TIMELINE[strtolower((string) $entry->action)]))
            ->map(fn ($entry) => [
                'action'      => $entry->action,
                'description' => self::PUBLIC_TIMELINE[strtolower((string) $entry->action)],
                // The official who acted and their office, as on the progress bar
                'user_name'   => $entry->user?->name ?? ($entry->department ?: 'LGU Office'),
                'user_role'   => $entry->user_role,
                'department'  => $entry->department,
                'timestamp'   => $entry->timestamp?->toIso8601String(),
            ])
            ->values();

        $status = strtolower((string) $document->status);
        $closed = $document->isClosed();
        $calendar = app(\App\Services\Calendar\WorkingDayCalendar::class);

        return response()->json([
            'document' => [
                'reference_number'          => $document->reference_number,
                'tracking_number'           => $document->tracking_number,
                // The applicant follows their own document: its title shows unless it is confidential
                'title'                     => \App\Services\Document\DocumentConfidentiality::isConfidential($document)
                    ? \App\Services\Document\DocumentConfidentiality::HIDDEN_TITLE
                    : $document->title,
                'status'                    => $document->status,
                'status_label'              => match (true) {
                    in_array($status, ['completed', 'released'], true) => 'Completed',
                    $status === 'approved'  => 'Approved — for release',
                    $status === 'returned'  => 'Returned for corrections',
                    $status === 'archived'  => 'Archived',
                    $status === Document::STATUS_VETOED => 'Vetoed',
                    default                 => 'In process',
                },
                'current_step_index'        => $document->current_step_index,
                'total_steps'               => $document->total_steps,
                'is_internal'               => (bool) $document->is_internal,
                'route_based'               => (bool) $document->route_based,
                // The same steps the progress bar shows inside TrackNGo (route-based documents)
                'route_info'                => $document->route_based
                    ? ['steps' => app(\App\Services\Document\DocumentRoute::class)->steps($document)]
                    : null,
                // Documents still on the earlier fixed flow: the same flow the app picks for them
                'process_type'              => $this->legacyProcessType($document),
                // ISO timestamps: the page shows them in the viewer's own time zone
                'date_filed'                => $document->date_filed?->toIso8601String(),
                'created_at'                => $document->created_at?->toIso8601String(),
                'completed_at'              => $document->completed_at?->toIso8601String(),
                'due_date'                  => $closed ? null : $calendar->deadlineFor($document)->toDateString(),
                'extended'                  => $document->extension !== null,
                // External documents are filed for a client (initials only); internal ones are shown by office
                'submitter_name'            => $document->is_internal ? $document->department?->department_name : self::initials($document->sender),
                'department_name'           => $document->department?->department_name,
                'current_holder_department' => $closed
                    ? null
                    : ($document->currentHolderDepartment?->department_name ?? 'Receiving Office'),
            ],
            'auditTrail' => $timeline,
        ]);
    }

    /** Internal documents on the tracking page: signed-in, active staff who may open the document inside TrackNGo */
    private function staffMayTrack(Document $document, ?\App\Models\User $user): bool
    {
        return $user !== null && $user->is_active && $user->role_id && $document->contentsVisibleTo($user);
    }

    /** "Ana M. Reyes" → "A. M. R." (the applicant is never named on the public page) */
    public static function initials(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = array_map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)) . '.', $parts);

        return $letters ? implode(' ', $letters) : 'Applicant';
    }

    /** The fixed flow StepProgress uses for a document filed before routes existed (mirrors its own rule) */
    private function legacyProcessType(Document $document): string
    {
        if (!$document->is_internal) {
            return 'external';
        }
        $fromMayor = str_contains(strtolower((string) $document->submitter?->role?->role_name), 'mayor')
            || str_contains(strtolower((string) $document->department?->department_name), 'mayor')
            || strtolower((string) $document->department?->code) === 'myr'
            || str_contains(strtolower((string) $document->sender), 'mayor');

        return $fromMayor ? 'internal_mayor' : 'internal_dept';
    }
}
