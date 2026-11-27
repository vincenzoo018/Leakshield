<?php

namespace App\Http\Controllers\Receiving;

use App\Contracts\AuditTrailServiceInterface;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentPhysicalLocation;
use App\Services\Calendar\WorkingDayCalendar;
use App\Services\Cart\ArtaClock;
use App\Services\Cart\CartMonitoringService;
use App\Services\Document\DocumentRoute;
use App\Services\Document\MayoralActionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Receiving → ARTA Timeline and Location Map, opened from a document's page or found by tracking / reference number.
 * Both show record data only (never the file). Internal documents are left out: their deadline and paper location
 * belong to the offices handling them (Document::isRecordOnlyFor).
 */
class DocumentLookupController extends Controller
{
    public function __construct(
        protected WorkingDayCalendar $calendar,
        protected ArtaClock $clock,
        protected CartMonitoringService $monitoring,
        protected MayoralActionService $mayoral
    ) {}

    /** ?q=<tracking or reference number> opens that document's page of the lookup; without q, the search page */
    public function search(Request $request, string $page): Response|RedirectResponse
    {
        $q = strtoupper(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $document = Document::where('tracking_number', $q)->orWhere('reference_number', preg_replace('/^PENDING-/', '', $q))->first();
            if ($document && !$document->isRecordOnlyFor($request->user())) {
                return redirect("/receiving/documents/{$document->document_id}/{$page}");
            }
        }

        return $this->searchPage($page, $q, $q !== '', isset($document) && $document !== null);
    }

    /** The search page; $internal when the number belongs to an internal document the clerk may not look into */
    private function searchPage(string $page, string $q, bool $notFound, bool $internal = false): Response
    {
        $timeline = $page === 'arta-timeline';

        return Inertia::render($timeline ? 'receiving/documents/ArtaTimeline' : 'receiving/documents/LocationMap', [
            'document' => null,
            'query'    => $q,
            'notFound' => $notFound,
            'internal' => $internal,
            'recent'   => $timeline ? [] : $this->recent(),
            // ARTA Timeline: the documents to follow up (approaching the deadline, due today or overdue)
            'followUp' => $timeline ? $this->followUp() : [],
        ]);
    }

    public function artaTimeline(Request $request, int $id): Response
    {
        $document = Document::with(['type', 'extension.extender', 'department', 'currentHolder', 'currentHolderDepartment'])->findOrFail($id);
        if ($document->isRecordOnlyFor($request->user())) {
            return $this->searchPage('arta-timeline', (string) ($document->tracking_number ?: $document->reference_number), true, true);
        }
        $timing = $this->clock->evaluate($document);
        $assigned = $this->calendar->day($timing['assigned_at']);
        $due = $this->calendar->deadlineFor($document);
        $originalDue = $document->extension ? $this->calendar->day($document->extension->previous_due_date) : $due;
        $closed = ArtaClock::isClosed($document);
        $end = $closed
            ? $this->calendar->day($document->completed_at ?? $document->updated_at)
            : $this->calendar->day(now());
        $last = $end->greaterThan($due) ? $end : $due;
        $working = $timing['working_days'];

        // Every day from filing to the later of the deadline and today (or the day it closed)
        $days = [];
        $count = 0;
        for ($day = $assigned->copy(); $day->lte($last); $day->addDay()) {
            $isStart = $day->isSameDay($assigned);
            $holiday = $this->calendar->holidayName($day);
            $counts = !$isStart && (!$working || $this->calendar->isWorkingDay($day));
            $count += $counts ? 1 : 0;
            $days[] = [
                'date'      => $day->toDateString(),
                'kind'      => $isStart ? 'filed' : ($counts ? 'counted' : ($holiday ? 'holiday' : 'weekend')),
                'label'     => $holiday ?? ($day->isWeekend() && $working ? ($day->isSaturday() ? 'Saturday' : 'Sunday') : null),
                'number'    => $counts ? $count : null,
                'overdue'   => $counts && $count > $timing['allowed_days'],
                'extension' => $counts && $document->extension && $day->greaterThan($originalDue) && $day->lte($due),
                'is_due'    => $day->isSameDay($due),
                'is_today'  => $day->isSameDay($this->calendar->day(now())),
            ];
        }

        return Inertia::render('receiving/documents/ArtaTimeline', [
            'document' => $this->summary($document) + [
                'category'       => $document->type?->service_category,
                'period_days'    => $this->calendar->processingDays($document->type),
                'working_days'   => $working,
                'filed_at'       => ($document->date_filed ?? $document->created_at)?->toIso8601String(),
                'original_due'   => $originalDue->toDateString(),
                'due_date'       => $due->toDateString(),
                'timing'         => collect($timing)->only(['allowed_days', 'elapsed_days', 'remaining_days', 'overdue_days', 'status', 'completed_late'])->all(),
                'extension'      => $document->extension ? [
                    'reason'      => $document->contentsVisibleTo() ? $document->extension->reason : null,
                    'by'          => $document->extension->extender?->name,
                    'at'          => $document->extension->extended_at->toIso8601String(),
                    'days'        => $document->extension->extended_days,
                    'notified'    => $document->extension->notified_client,
                ] : null,

                'mayoral'        => $this->mayoral->present($document),
            ],
            'days'     => $days,
            'offices'  => $this->monitoring->hops(collect([$document]))->get($document->document_id, collect())->values(),
            'query'    => '',
            'notFound' => false,
            'recent'   => [],
        ]);
    }

    public function locationMap(Request $request, int $id): Response
    {
        $document = Document::with(['currentHolder.role', 'currentHolderDepartment', 'heldFor', 'department', 'type', 'physicalLocations.department', 'physicalLocations.recorder'])->findOrFail($id);
        if ($document->isRecordOnlyFor($request->user())) {
            return $this->searchPage('location-map', (string) ($document->tracking_number ?: $document->reference_number), true, true);
        }
        $hops = $this->monitoring->hops(collect([$document]))->get($document->document_id, collect())->values();
        $current = null;
        if ($document->route_based && !$document->isClosed()) {
            $current = collect(app(DocumentRoute::class)->steps($document))->firstWhere('status', DocumentRoute::CURRENT);
        }

        return Inertia::render('receiving/documents/LocationMap', [
            'document'    => $this->summary($document) + [
                'holder'          => $document->currentHolder?->name,
                'holder_role'     => $document->currentHolder?->role?->role_name,
                'holder_office'   => $document->currentHolderDepartment?->department_name,
                'held_for'        => $document->heldFor?->name,
                'since'           => $hops->last()['arrived_at'] ?? ($document->date_filed ?? $document->created_at)?->toIso8601String(),
                'live_status'     => $current['detail'] ?? null,
                'closed'          => $document->isClosed(),
                'completed_at'    => $document->completed_at?->toIso8601String(),
            ],
            'path'        => $hops,
            'physical'    => $document->physicalLocations->map(fn (DocumentPhysicalLocation $l) => [
                'id'          => $l->id,
                'office'      => $l->department?->department_name,
                'cabinet'     => $l->cabinet,
                'box'         => $l->box,
                'remarks'     => $l->remarks,
                'recorded_by' => $l->recorder?->name,
                'recorded_at' => $l->created_at?->toIso8601String(),
            ])->values(),
            'departments' => Department::where('is_active', true)->orderBy('department_name')->get(['department_id', 'department_name']),
            'query'       => '',
            'notFound'    => false,
            'recent'      => [],
        ]);
    }

    /**
     * Record where the paper original is kept now (each change is kept as history). Also posted from the document
     * page by the holder of an internal document (see Document::paperLocationRecordableBy).
     */
    public function storePhysicalLocation(Request $request, int $id, AuditTrailServiceInterface $auditTrail): RedirectResponse
    {
        $document = Document::findOrFail($id);
        abort_unless($document->paperLocationRecordableBy($request->user()), 403, 'Only the Receiving Clerk (external documents) or the person who has this document can record where its paper original is kept.');
        $data = $request->validate([
            'department_id' => 'required|integer|exists:departments,department_id',
            'cabinet'       => 'required|string|max:100',
            'box'           => 'nullable|string|max:100',
            'remarks'       => 'nullable|string|max:255',
        ], [
            'cabinet.required' => 'Enter the cabinet / shelf where the original is kept.',
        ]);

        $location = DocumentPhysicalLocation::create($data + ['document_id' => $document->document_id, 'recorded_by' => $request->user()->id]);
        $office = Department::find($data['department_id'])?->department_name;
        $auditTrail->logDocumentAction(
            document: $document,
            action: 'Physical Location Updated',
            description: "Paper original kept at {$office}, {$location->cabinet}" . ($location->box ? ", {$location->box}" : '') . ($location->remarks ? " ({$location->remarks})" : '') . '.',
            actor: $request->user(),
            ipAddress: $request->ip()
        );

        return redirect()->back()->with('success', 'Location of the paper original saved.');
    }

    private function summary(Document $document): array
    {
        return [
            'document_id'      => $document->document_id,
            'reference_number' => $document->reference_number,
            'tracking_number'  => $document->tracking_number,
            'title'            => $document->visibleTitle(),
            'type'             => $document->type?->type_name,
            'status'           => $document->status,
            'office'           => $document->department?->department_name,
            'is_internal'      => (bool) $document->is_internal,
        ];
    }

    /**
     * External documents in process that need a follow-up, every one of them: overdue first (most days late first),
     * then due today, then approaching the deadline (fewest days left first). Documents still well within their
     * period are left out.
     */
    private function followUp(): array
    {
        $rank = [ArtaClock::OVERDUE => 0, ArtaClock::DUE => 1, ArtaClock::APPROACHING => 2];

        return Document::with(['type', 'currentHolder', 'currentHolderDepartment'])
            ->where('is_internal', false)
            ->whereRaw('LOWER(status) NOT IN (' . ArtaClock::placeholders() . ')', ArtaClock::CLOSED_STATUSES)
            ->get()
            ->map(fn (Document $document) => ['document' => $document, 'timing' => $this->clock->evaluate($document)])
            ->filter(fn (array $row) => isset($rank[$row['timing']['status']]))
            ->sort(fn (array $a, array $b) => [$rank[$a['timing']['status']], -$a['timing']['overdue_days'], $a['timing']['remaining_days']]
                <=> [$rank[$b['timing']['status']], -$b['timing']['overdue_days'], $b['timing']['remaining_days']])
            ->map(fn (array $row) => [
                'document_id'      => $row['document']->document_id,
                'reference_number' => $row['document']->reference_number,
                'tracking_number'  => $row['document']->tracking_number,
                'title'            => $row['document']->visibleTitle(),
                'type'             => $row['document']->type?->type_name,
                'due_date'         => $row['timing']['deadline']->toDateString(),
                'status'           => $row['timing']['status'],
                'remaining_days'   => $row['timing']['remaining_days'],
                'overdue_days'     => $row['timing']['overdue_days'],
                // Who to follow up with
                'holder'           => $row['document']->currentHolder?->name ?? $row['document']->currentHolderDepartment?->department_name,
            ])
            ->values()
            ->all();
    }

    /** External documents still in process, nearest deadline first (shown on the Location Map search page) */
    private function recent(): array
    {
        return Document::with('type')
            ->where('is_internal', false)
            ->whereRaw('LOWER(status) NOT IN (' . ArtaClock::placeholders() . ')', ArtaClock::CLOSED_STATUSES)
            ->orderBy('arta_due_date')
            ->limit(8)
            ->get()
            ->map(fn (Document $d) => [
                'document_id'      => $d->document_id,
                'reference_number' => $d->reference_number,
                'tracking_number'  => $d->tracking_number,
                'title'            => $d->visibleTitle(),
                'type'             => $d->type?->type_name,
                'due_date'         => $d->arta_due_date?->toDateString(),
            ])
            ->all();
    }
}
