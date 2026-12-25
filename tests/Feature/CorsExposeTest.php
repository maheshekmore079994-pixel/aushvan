<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Android app fetches exports from another origin (https://localhost → the live server). A cross-origin
 * fetch may read only the response headers CORS exposes; without Content-Disposition every file shared from
 * the phone was called "export.pdf" (found on the owner's phone, 2026-12-25).
 */
class CorsExposeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_file_name_header_is_readable_from_the_app_origin(): void
    {
        $response = $this->withHeaders(['Origin' => 'https://localhost'])->getJson('/api/v1/app/status');

        $response->assertOk();
        $this->assertNotNull($response->headers->get('Access-Control-Allow-Origin'), 'the app origin is allowed');
        $this->assertStringContainsStringIgnoringCase('Content-Disposition', (string) $response->headers->get('Access-Control-Expose-Headers'));
    }

    public function test_a_report_export_carries_a_descriptive_file_name(): void
    {
        $user = $this->userWithRole(RoleName::Owner);

        $response = $this->actingAs($user)
            ->withHeaders(['Origin' => 'https://localhost'])
            ->get('/api/v1/reports/sales_by_day/export?format=csv&lang=en&from=2026-12-01&to=2026-12-25');

        $response->assertOk();
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('sales-by-day-2026-12-01_2026-12-25.csv', $disposition);
        $this->assertStringContainsStringIgnoringCase('Content-Disposition', (string) $response->headers->get('Access-Control-Expose-Headers'));
    }
}
