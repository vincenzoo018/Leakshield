<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class DomainServiceProvider extends ServiceProvider
{
    /**
     * All domain interface to implementation bindings.
     */
    public array $bindings = [
        // Routing Slip & Timeline
        \App\Contracts\RoutingSlipServiceInterface::class             => \App\Services\RoutingSlip\RoutingSlipService::class,
        \App\Contracts\RoutingSlipTimelineCalculatorInterface::class => \App\Services\RoutingSlip\RoutingSlipTimelineCalculator::class,

        // Centralized Audit Trail & Logging
        \App\Contracts\AuditTrailServiceInterface::class             => \App\Services\Audit\AuditTrailService::class,

        // User & Identity Management
        \App\Contracts\UserServiceInterface::class                   => \App\Services\User\UserService::class,

        // Documents & Workflow Lifecycle
        \App\Contracts\DocumentServiceInterface::class               => \App\Services\Document\DocumentService::class,

        // CART Compliance & Escalations
        \App\Contracts\EscalationServiceInterface::class             => \App\Services\Escalation\EscalationService::class,

        // Dashboard Analytics
        \App\Contracts\DashboardServiceInterface::class              => \App\Services\Dashboard\DashboardService::class,

        // Compliance Reporting
        \App\Contracts\ReportServiceInterface::class                 => \App\Services\Report\ReportService::class,

        // Digital Signatures
        \App\Contracts\SignatureServiceInterface::class              => \App\Services\Signature\SignatureService::class,

        // QR Code Traceability
        \App\Contracts\QrCodeServiceInterface::class                 => \App\Services\QrCode\QrCodeService::class,

        // LeakShield: sensitive-data detection with Microsoft Presidio (leakshield/scan.py)
        \App\Contracts\LeakShield\DetectionEngine::class             => \App\Services\LeakShield\PresidioEngine::class,
    ];

    /**
     * Register services.
     */
    public function register(): void
    {
        // Bindings are automatically registered via $bindings property

        // Per-request access cache for confidential documents
        $this->app->scoped(\App\Services\Document\DocumentConfidentiality::class);

        // Per-request holiday cache for every deadline computation
        $this->app->scoped(\App\Services\Calendar\WorkingDayCalendar::class);

        // Per-request cache of the OIC designations in effect and of the action an OIC is running
        $this->app->scoped(\App\Services\Oic\OicService::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // CART is alerted whenever a processing deadline or period is changed
        \App\Models\Document::updated(function (\App\Models\Document $document) {
            if ($document->wasChanged('arta_due_date')) {
                app(\App\Services\Cart\ArtaMonitor::class)->deadlineChanged($document);
            }
        });
        \App\Models\DocumentType::updated(function (\App\Models\DocumentType $type) {
            if ($type->wasChanged('arta_processing_days')) {
                app(\App\Services\Cart\ArtaMonitor::class)->processingPeriodChanged($type);
            }
        });
    }
}
