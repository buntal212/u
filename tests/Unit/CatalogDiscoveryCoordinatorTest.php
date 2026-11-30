<?php

namespace Tests\Unit;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;
use App\Contracts\Catalog\SourceAdapterInterface;
use App\Services\Catalog\CatalogDiscoveryCoordinator;
use PHPUnit\Framework\TestCase;

class CatalogDiscoveryCoordinatorTest extends TestCase
{
    public function test_handles_partial_failure_correctly(): void
    {
        $successfulAdapter = new class implements DiscoverySourceAdapterInterface
        {
            public function getSourceCode(): string
            {
                return 'src_success';
            }

            public function getSourceName(): string
            {
                return 'Success Source';
            }

            public function hasCapability(string $capability): bool
            {
                return true;
            }

            public function getCapabilities(): array
            {
                return ['search', 'discovery'];
            }

            public function search(string $query, int $limit = 20): array
            {
                return ['status' => 'completed', 'data' => []];
            }

            public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array
            {
                return [
                    'status' => 'completed',
                    'data' => [
                        'featured' => [
                            [
                                'id' => 'item-1',
                                'name' => 'Produk Sukses',
                                'price' => ['amount' => 10000, 'currency' => 'IDR'],
                                'published_at' => '2026-11-20T10:00:00Z',
                            ],
                        ],
                        'latest' => [],
                    ],
                ];
            }
        };

        $failingAdapter = new class implements DiscoverySourceAdapterInterface
        {
            public function getSourceCode(): string
            {
                return 'src_fail';
            }

            public function getSourceName(): string
            {
                return 'Failing Source';
            }

            public function hasCapability(string $capability): bool
            {
                return true;
            }

            public function getCapabilities(): array
            {
                return ['search', 'discovery'];
            }

            public function search(string $query, int $limit = 20): array
            {
                return ['status' => 'failed'];
            }

            public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array
            {
                return [
                    'status' => 'failed',
                    'error_code' => 'UPSTREAM_500',
                    'message' => 'Layanan upstream error',
                ];
            }
        };

        $coordinator = new CatalogDiscoveryCoordinator([$successfulAdapter, $failingAdapter]);
        $result = $coordinator->execute();

        $this->assertTrue($result['meta']['partial']);
        $this->assertContains('src_success', $result['meta']['sources']['successful']);
        $this->assertCount(1, $result['meta']['sources']['failed']);
        $this->assertSame('src_fail', $result['meta']['sources']['failed'][0]['source']);
        $this->assertCount(1, $result['data']['featured']);
        $this->assertSame('Produk Sukses', $result['data']['featured'][0]['name']);
    }

    public function test_marks_adapter_without_discovery_capability_as_unsupported(): void
    {
        $searchOnlyAdapter = new class implements SourceAdapterInterface
        {
            public function getSourceCode(): string
            {
                return 'src_search_only';
            }

            public function getSourceName(): string
            {
                return 'Search Only Source';
            }

            public function search(string $query, int $limit = 20): array
            {
                return ['status' => 'completed', 'data' => []];
            }
        };

        $coordinator = new CatalogDiscoveryCoordinator([$searchOnlyAdapter]);
        $result = $coordinator->execute();

        $this->assertFalse($result['meta']['partial']);
        $this->assertContains('src_search_only', $result['meta']['sources']['unsupported']);
        $this->assertEmpty($result['meta']['sources']['successful']);
        $this->assertEmpty($result['meta']['sources']['failed']);
        $this->assertEmpty($result['data']['featured']);
        $this->assertEmpty($result['data']['latest']);
    }
}
