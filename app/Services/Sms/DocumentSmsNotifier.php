<?php

namespace App\Services\Sms;

use App\Concerns\NotifiesDocumentEvents;
use App\Models\ArtaEscalation;
use App\Models\Document;
use App\Models\DocumentExtension;
use App\Models\SmsNotification;
use App\Models\User;
use App\Services\SmsService;

/**
 * The only events that send an SMS, who receives it and what it says (every SMS template lives here).
 * Everything else stays in the in-app notifications. Messages carry the reference / tracking number
 * only, never titles or contents (confidential documents), and stay within one 160-character SMS.
 *
 * Each event has a fixed event key, so repeating an action, a page refresh or another scheduler run can
 * never text the same person twice. SMS is evaluated after the database transaction commits and never
 * throws, so the workflow and its in-app notification succeed even when SMS fails.
 */
class DocumentSmsNotifier
{
    use NotifiesDocumentEvents;

    public const COMPLETED = 'document_completed';
    public const READY_FOR_PICKUP = 'ready_for_pickup';
    public const RELEASED = 'document_released';
    public const ESCALATED = 'arta_escalation';
    public const EXTENDED = 'processing_extended';
    public const TEST = 'test';

    /** Automatic notice levels; a handler's own "Report to CART" (Manual) is not texted back to them */
    private const SMS_LEVELS = [ArtaEscalation::LEVEL_WARNING, ArtaEscalation::LEVEL_CRITICAL, ArtaEscalation::LEVEL_OVERDUE];

    public function __construct(
        protected SmsService $sms
    ) {}

    /** Internal document approved and completed: the staff member who sent it. */
    public function documentCompleted(Document $document, ?User $sender): void
    {
        $this->afterCommit(function () use ($document, $sender) {
            if (!$sender) {
                return;
            }
            $this->sms->notify(
                self::COMPLETED,
                "document:{$document->document_id}:completed:user:{$sender->id}",
                $sender->mobile_number,
                $sender->name,
                "TrackNGo: Document {$this->staffRef($document)} has been approved and completed. Please check TrackNGo for details.",
                $document,
                $sender->id,
            );
        });
    }

    /** External document approved by the Mayor and waiting at Receiving: the applicant. */
    public function readyForPickup(Document $document): void
    {
        $this->afterCommit(function () use ($document) {
            $this->notifyApplicant($document, self::READY_FOR_PICKUP, 'ready-for-pickup',
                "TrackNGo: Your document {$this->applicantRef($document)} has been approved and is ready for release at the Receiving Section, City Hall of Mati.");
        });
    }

    /** External document released at the counter: the applicant. */
    public function documentReleased(Document $document): void
    {
        $this->afterCommit(function () use ($document) {
            $this->notifyApplicant($document, self::RELEASED, 'released',
                "TrackNGo: Your document {$this->applicantRef($document)} has been released. Thank you for transacting with the City Government of Mati.");
        });
    }

    /**
     * The processing period was extended once (RA 11032 Sec. 9(b)): the applicant, with the new release date.
     * The extension is marked "client notified" once the SMS is sent (or simulated).
     */
    public function extensionGranted(Document $document, DocumentExtension $extension): void
    {
        $this->afterCommit(function () use ($document, $extension) {
            $sms = $this->notifyApplicant($document, self::EXTENDED, 'extended',
                "TrackNGo: Processing of your document {$this->applicantRef($document)} was extended to "
                . $extension->new_due_date->format('M j, Y') . ' (RA 11032). Get the written notice at the Receiving Section.');
            if ($sms && in_array($sms->status, SmsNotification::COUNTED_STATUSES, true)) {
                $extension->forceFill(['notified_client' => true])->save();
            }
        });
    }


    /** Overdue notice (1st, 2nd, Final): the person holding the document (or the office head when an office holds it). */
    public function escalated(Document $document, ArtaEscalation $escalation): void
    {
        $this->afterCommit(function () use ($document, $escalation) {
            if (!in_array($escalation->escalation_level, self::SMS_LEVELS, true)) {
                return;
            }
            $handler = $this->currentHandler($document);
            if (!$handler) {
                return;
            }
            $this->sms->notify(
                self::ESCALATED,
                "escalation:{$escalation->escalation_id}:user:{$handler->id}",
                $handler->mobile_number,
                $handler->name,
                "TrackNGo: Document {$this->staffRef($document)} is {$escalation->overdue_days} day(s) overdue ("
                    . strtolower(ArtaEscalation::label($escalation->escalation_level)) . '). Please act on it in TrackNGo.',
                $document,
                $handler->id,
            );
        });
    }

    private function notifyApplicant(Document $document, string $type, string $event, string $message): ?SmsNotification
    {
        // Only external documents have an applicant (the client the Receiving Clerk registered)
        $client = $document->client()->first();
        if (!$client) {
            return null;
        }

        return $this->sms->notify(
            $type,
            "document:{$document->document_id}:{$event}:client",
            $client->contact_number ?: $document->contact_number,
            $client->full_name,
            $message,
            $document,
        );
    }
}
