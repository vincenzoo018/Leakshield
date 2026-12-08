<?php

namespace Tests\Feature;

use App\Services\LeakShield\PresidioEngine;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The real engine (leakshield/scan.py: Presidio + spaCy) through the PHP bridge. Skipped where the Python engine is
 * not installed (e.g. CI); run `php artisan leakshield:health` to check an installation.
 */
class LeakShieldPresidioEngineTest extends TestCase
{
    private static ?array $health = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$health ??= (new PresidioEngine)->health();
        if (!(self::$health['ok'] ?? false)) {
            $this->markTestSkipped('LeakShield engine not installed: ' . (self::$health['error'] ?? 'unknown'));
        }
    }

    public function test_presidio_detects_masks_and_counts_without_returning_raw_values(): void
    {
        $dir = storage_path('framework/testing/presidio-' . uniqid());
        File::ensureDirectoryExists($dir);
        $path = $dir . DIRECTORY_SEPARATOR . 'masterlist.csv';
        File::put($path, "Full Name,TIN,Mobile Number,Email\nJuan Dela Cruz,123-456-789,0917-123-4521,juan.cruz@example.com\nMaria Santos,987-654-321,0918-765-4321,maria.santos@example.org\n");

        try {
            $result = (new PresidioEngine)->scan(
                [['key' => '0', 'path' => $path, 'ext' => 'csv']],
                ['PERSON' => 0.6, 'PH_TIN' => 0.5, 'PH_MOBILE' => 0.5, 'EMAIL_ADDRESS' => 0.5],
                ['PH_TIN' => ['tin', 'tax']]
            );
        } finally {
            File::deleteDirectory($dir);
        }

        $file = $result['files'][0];
        $this->assertTrue($file['ok']);
        $this->assertSame('Microsoft Presidio', $result['engine']['name']);
        $this->assertSame(2, $file['entity_counts']['PH_TIN']);
        $this->assertSame(2, $file['entity_counts']['PH_MOBILE']);
        $this->assertSame(2, $file['entity_counts']['EMAIL_ADDRESS']);
        $this->assertCount(2, $file['entity_records']['PH_MOBILE']);
        $this->assertSame(64, strlen($file['sha256']));

        $masked = array_column($file['findings'], 'masked');
        $this->assertContains('09XX-XXX-4521', $masked);
        $json = json_encode($result);
        foreach (['123-456-789', '0917-123-4521', 'juan.cruz@example.com', 'Juan Dela Cruz'] as $raw) {
            $this->assertStringNotContainsString($raw, $json);
        }
    }
}
