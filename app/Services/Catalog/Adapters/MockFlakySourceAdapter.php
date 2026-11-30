<?php

namespace App\Services\Catalog\Adapters;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;

class MockFlakySourceAdapter implements DiscoverySourceAdapterInterface
{
    public function __construct(
        protected int $delayMicroseconds = 450000 // 450ms
    ) {}

    public function getSourceCode(): string
    {
        return 'mock_aset';
    }

    public function getSourceName(): string
    {
        return 'Aset & Properti';
    }

    public function hasCapability(string $capability): bool
    {
        // By design, mock_aset only supports search, not discovery (to verify unsupported handling)
        return strtolower(trim($capability)) === 'search';
    }

    public function getCapabilities(): array
    {
        return ['search'];
    }

    public function search(string $query, int $limit = 20): array
    {
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }

        $normalizedQuery = strtolower(trim($query));

        // Check if query instructs simulated failure
        if (str_contains($normalizedQuery, 'error') || str_contains($normalizedQuery, 'fail') || str_contains($normalizedQuery, 'timeout')) {
            return [
                'status' => 'failed',
                'error_code' => 'SOURCE_TIMEOUT',
                'message' => 'Aplikasi sumber Aset & Properti tidak merespons dalam batas waktu.',
            ];
        }

        // Check if query instructs simulated empty result
        if (str_contains($normalizedQuery, 'kosong') || str_contains($normalizedQuery, 'empty')) {
            return [
                'status' => 'completed',
                'data' => [],
            ];
        }

        $items = [
            [
                'id' => 'ast-001',
                'code' => 'AST-001',
                'name' => 'Rumah Cantik 2 Lantai Siap Huni ('.trim($query).')',
                'category' => 'Properti',
                'summary' => 'Rumah modern minimalis strategis dekat kampus dan pusat perbelanjaan',
                'price' => [
                    'amount' => 850000000,
                    'currency' => 'IDR',
                ],
                'image' => [
                    'url' => 'https://images.unsplash.com/photo-1570129477492-45c003edd2be?w=600&auto=format&fit=crop&q=80',
                ],
                'availability' => 'available',
                'provider' => [
                    'id' => 'tenant-ast-02',
                    'code' => 'AST-PRV-01',
                    'name' => 'Griya Makmur Property',
                    'image' => null,
                    'contact' => [
                        'phone' => '+6281122334455',
                        'whatsapp' => '+6281122334455',
                    ],
                    'location' => [
                        'address' => 'Jl. Palagan Tentara Pelajar KM 8, Ngaglik',
                        'latitude' => -7.7234,
                        'longitude' => 110.3789,
                    ],
                ],
                'source' => ['code' => $this->getSourceCode()],
            ],
        ];

        return [
            'status' => 'completed',
            'data' => array_slice($items, 0, $limit),
        ];
    }

    public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array
    {
        return [
            'status' => 'failed',
            'error_code' => 'CAPABILITY_UNSUPPORTED',
            'message' => 'Sumber tidak mendukung operasi discovery.',
        ];
    }
}
