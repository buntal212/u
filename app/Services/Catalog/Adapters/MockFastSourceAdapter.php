<?php

namespace App\Services\Catalog\Adapters;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;

class MockFastSourceAdapter implements DiscoverySourceAdapterInterface
{
    public function __construct(
        protected int $delayMicroseconds = 50000 // 50ms
    ) {}

    public function getSourceCode(): string
    {
        return 'mock_larissama';
    }

    public function getSourceName(): string
    {
        return 'Larissama F&B';
    }

    public function hasCapability(string $capability): bool
    {
        return in_array(strtolower(trim($capability)), ['search', 'discovery'], true);
    }

    public function getCapabilities(): array
    {
        return ['search', 'discovery'];
    }

    public function search(string $query, int $limit = 20): array
    {
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }

        $items = $this->getMockItems($query);

        return [
            'status' => 'completed',
            'data' => array_slice($items, 0, $limit),
        ];
    }

    public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array
    {
        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }

        $items = $this->getMockItems();

        return [
            'status' => 'completed',
            'data' => [
                'featured' => array_slice($items, 0, $featuredLimit),
                'latest' => array_slice($items, 0, $latestLimit),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function getMockItems(string $querySuffix = ''): array
    {
        $suffix = $querySuffix !== '' ? ' '.trim($querySuffix) : '';

        return [
            [
                'id' => 'lrs-001',
                'code' => 'MNU-001',
                'name' => 'Nasi Goreng Spesial'.$suffix,
                'category' => 'Makanan Utama',
                'summary' => 'Nasi goreng lezat dengan bumbu racikan khas dan telur mata sapi',
                'price' => [
                    'amount' => 25000,
                    'currency' => 'IDR',
                ],
                'image' => [
                    'url' => 'https://images.unsplash.com/photo-1512058564366-18510be2db19?w=600&auto=format&fit=crop&q=80',
                ],
                'availability' => 'available',
                'provider' => [
                    'id' => 'tenant-lrs-10',
                    'code' => 'WRG-001',
                    'name' => 'Warung Makan Bu Rina',
                    'image' => null,
                    'contact' => [
                        'phone' => '+6281234567890',
                        'whatsapp' => '+6281234567890',
                    ],
                    'location' => [
                        'address' => 'Jl. Kaliurang KM 5 No. 12, Sleman',
                        'latitude' => -7.7654,
                        'longitude' => 110.3812,
                    ],
                ],
                'source' => ['code' => $this->getSourceCode()],
                'published_at' => '2026-11-20T10:00:00Z',
                'updated_at' => '2026-11-25T12:00:00Z',
            ],
            [
                'id' => 'lrs-002',
                'code' => 'MNU-002',
                'name' => 'Es Teh Manis Segar'.$suffix,
                'category' => 'Minuman',
                'summary' => 'Es teh manis segar pelepas dahaga',
                'price' => [
                    'amount' => 5000,
                    'currency' => 'IDR',
                ],
                'image' => [
                    'url' => 'https://images.unsplash.com/photo-1556679343-c7306c1976bc?w=600&auto=format&fit=crop&q=80',
                ],
                'availability' => 'available',
                'provider' => [
                    'id' => 'tenant-lrs-10',
                    'code' => 'WRG-001',
                    'name' => 'Warung Makan Bu Rina',
                    'image' => null,
                    'contact' => [
                        'phone' => '+6281234567890',
                        'whatsapp' => '+6281234567890',
                    ],
                    'location' => [
                        'address' => 'Jl. Kaliurang KM 5 No. 12, Sleman',
                        'latitude' => -7.7654,
                        'longitude' => 110.3812,
                    ],
                ],
                'source' => ['code' => $this->getSourceCode()],
                'published_at' => '2026-11-22T08:00:00Z',
                'updated_at' => '2026-11-26T09:00:00Z',
            ],
        ];
    }
}
