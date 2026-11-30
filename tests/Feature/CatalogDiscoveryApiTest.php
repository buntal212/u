<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogDiscoveryApiTest extends TestCase
{
    public function test_rejects_unauthenticated_request(): void
    {
        $response = $this->getJson('/api/v1/catalog/discovery');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Unauthenticated server-to-server request.',
            ]);
    }

    public function test_validates_limit_boundaries(): void
    {
        $token = config('services.uih.server_token');

        // featured_limit > 20 rejected
        $responseOver = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/catalog/discovery?featured_limit=21');

        $responseOver->assertStatus(422)
            ->assertJsonValidationErrors(['featured_limit']);

        // featured_limit < 1 rejected
        $responseUnder = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/catalog/discovery?featured_limit=0');

        $responseUnder->assertStatus(422)
            ->assertJsonValidationErrors(['featured_limit']);

        // latest_limit > 20 rejected
        $responseLatestOver = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/catalog/discovery?latest_limit=21');

        $responseLatestOver->assertStatus(422)
            ->assertJsonValidationErrors(['latest_limit']);

        // latest_limit < 1 rejected
        $responseLatestUnder = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/catalog/discovery?latest_limit=0');

        $responseLatestUnder->assertStatus(422)
            ->assertJsonValidationErrors(['latest_limit']);
    }

    public function test_executes_catalog_discovery_successfully_with_canonical_contract(): void
    {
        $token = config('services.uih.server_token');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/catalog/discovery?featured_limit=5&latest_limit=5');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    'featured',
                    'latest',
                ],
                'meta' => [
                    'sources' => [
                        'successful',
                        'failed',
                        'unsupported',
                    ],
                    'partial',
                    'generated_at',
                    'featured_count',
                    'latest_count',
                ],
            ]);

        $json = $response->json();
        $this->assertSame('completed', $json['status']);
        $this->assertFalse($json['meta']['partial']);
        $this->assertContains('mock_larissama', $json['meta']['sources']['successful']);
        $this->assertContains('mock_laundry', $json['meta']['sources']['successful']);
        $this->assertContains('mock_aset', $json['meta']['sources']['unsupported']);
        $this->assertEmpty($json['meta']['sources']['failed']);

        // Assert discovery metadata fields exist on normalized items
        if (! empty($json['data']['featured'])) {
            $first = $json['data']['featured'][0];
            $this->assertArrayHasKey('published_at', $first);
            $this->assertArrayHasKey('updated_at', $first);
            $this->assertArrayHasKey('provider', $first);
            $this->assertArrayHasKey('price', $first);
        }
    }

    public function test_preserves_valid_incoming_correlation_id_in_response_header(): void
    {
        $token = config('services.uih.server_token');
        $uuid = (string) Str::uuid();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Correlation-ID', $uuid)
            ->getJson('/api/v1/catalog/discovery');

        $response->assertStatus(200);
        $this->assertSame($uuid, $response->headers->get('X-Correlation-ID'));
    }

    public function test_replaces_invalid_correlation_id_with_new_uuid_in_response_header(): void
    {
        $token = config('services.uih.server_token');
        $invalidId = 'not-a-valid-uuid-1234';

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('X-Correlation-ID', $invalidId)
            ->getJson('/api/v1/catalog/discovery');

        $response->assertStatus(200);
        $header = $response->headers->get('X-Correlation-ID');
        $this->assertNotSame($invalidId, $header);
        $this->assertTrue(Str::isUuid((string) $header));
    }
}
