<?php

namespace App\Services\Catalog\Adapters;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;

class MockSlowSourceAdapter implements DiscoverySourceAdapterInterface
{
    public function __construct(
        protected int $delayMicroseconds = 250000 // 250ms
    ) {}

    public function getSourceCode(): string
    {
        return 'mock_laundry';
    }

    public function getSourceName(): string
    {
        return 'Laundry Kilat';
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
        $suffix = $querySuffix !== '' ? ' ('.trim($querySuffix).')' : '';

        return [
            [
                'id' => 'lnd-001',
                'code' => 'LND-001',
                'name' => 'Paket Cuci Setrika Kiloan'.$suffix,
                'category' => 'Jasa Laundry',
                'summary' => 'Cuci bersih, wangi, rapi, selesai dalam 24 jam',
                'price' => [
                    'amount' => 15000,
                    'currency' => 'IDR',
                ],
                'image' => [
                    'url' => 'https://images.unsplash.com/photo-1545173168-9f1947eebb7f?w=600&auto=format&fit=crop&q=80',
                ],
                'availability' => 'available',
                'provider' => [
                    'id' => 'tenant-lnd-05',
                    'code' => 'LND-PRV-01',
                    'name' => 'Laundry Bersih Berkah',
                    'image' => null,
                    'contact' => [
                        'phone' => '+6289876543210',
                        'whatsapp' => '+6289876543210',
                    ],
                    'location' => [
                        'address' => 'Jl. Gejayan No. 45, Sleman',
                        'latitude' => -7.7712,
                        'longitude' => 110.3890,
                    ],
                ],
                'source' => ['code' => $this->getSourceCode()],
                'published_at' => '2026-11-21T09:00:00Z',
                'updated_at' => '2026-11-24T14:30:00Z',
            ],
        ];
    }
}
