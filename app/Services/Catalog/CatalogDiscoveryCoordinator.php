<?php

namespace App\Services\Catalog;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;
use App\Contracts\Catalog\SourceAdapterInterface;
use App\Services\Catalog\Adapters\MockFastSourceAdapter;
use App\Services\Catalog\Adapters\MockFlakySourceAdapter;
use App\Services\Catalog\Adapters\MockSlowSourceAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

class CatalogDiscoveryCoordinator
{
    /**
     * @var array<string, SourceAdapterInterface>
     */
    protected array $adapters = [];

    /**
     * @param  array<string, SourceAdapterInterface>|null  $adapters
     */
    public function __construct(
        ?array $adapters = null,
        protected float $perSourceTimeoutSeconds = 2.0,
        protected float $globalTimeoutSeconds = 5.0,
        protected ?LoggerInterface $logger = null
    ) {
        if ($adapters === null) {
            $this->registerAdapter(new MockFastSourceAdapter);
            $this->registerAdapter(new MockSlowSourceAdapter);
            $this->registerAdapter(new MockFlakySourceAdapter);
        } else {
            foreach ($adapters as $adapter) {
                $this->registerAdapter($adapter);
            }
        }
    }

    public function registerAdapter(SourceAdapterInterface $adapter): self
    {
        $this->adapters[$adapter->getSourceCode()] = $adapter;

        return $this;
    }

    /**
     * @return array<string, SourceAdapterInterface>
     */
    public function getAdapters(): array
    {
        return $this->adapters;
    }

    /**
     * Execute discovery across registered adapters.
     *
     * @return array{
     *     status: 'completed'|'failed',
     *     data: array{
     *         featured: array<int, array<string, mixed>>,
     *         latest: array<int, array<string, mixed>>
     *     },
     *     meta: array{
     *         sources: array{
     *             successful: array<int, string>,
     *             failed: array<int, array{source: string, error_code: string, message: string}>,
     *             unsupported: array<int, string>
     *         },
     *         partial: bool,
     *         generated_at: string,
     *         featured_count: int,
     *         latest_count: int
     *     }
     * }
     */
    public function execute(int $featuredLimit = 10, int $latestLimit = 10, ?string $correlationId = null): array
    {
        $startTime = microtime(true);
        $resolvedCorrelationId = $this->resolveCorrelationId($correlationId);

        $successful = [];
        $failed = [];
        $unsupported = [];

        $featuredItems = [];
        $latestItems = [];

        foreach ($this->adapters as $code => $adapter) {
            if (method_exists($adapter, 'setCorrelationId')) {
                $adapter->setCorrelationId($resolvedCorrelationId);
            }

            // Check if adapter supports discovery
            $isDiscoveryCapable = ($adapter instanceof DiscoverySourceAdapterInterface) && $adapter->hasCapability('discovery');
            if (! $isDiscoveryCapable) {
                $unsupported[] = $code;

                continue;
            }

            // Check global timeout
            $elapsed = microtime(true) - $startTime;
            if ($elapsed >= $this->globalTimeoutSeconds) {
                $failed[] = [
                    'source' => $code,
                    'error_code' => 'GLOBAL_TIMEOUT',
                    'message' => 'Permintaan discovery dihentikan karena batas waktu global tercapai.',
                ];

                continue;
            }

            try {
                $sourceStartTime = microtime(true);
                $result = $adapter->discovery($featuredLimit, $latestLimit);
                $sourceDuration = microtime(true) - $sourceStartTime;

                $adapterTimeout = method_exists($adapter, 'getTimeoutSeconds')
                    ? (float) $adapter->getTimeoutSeconds()
                    : $this->perSourceTimeoutSeconds;

                if ($sourceDuration > $adapterTimeout) {
                    $failed[] = [
                        'source' => $code,
                        'error_code' => 'SOURCE_TIMEOUT',
                        'message' => 'Aplikasi sumber melebihi batas waktu respon.',
                    ];

                    continue;
                }

                if (($result['status'] ?? 'failed') === 'completed') {
                    $rawFeatured = $result['data']['featured'] ?? [];
                    $rawLatest = $result['data']['latest'] ?? [];

                    $normalizedFeatured = [];
                    foreach ($rawFeatured as $raw) {
                        if (is_array($raw) && ($item = $this->normalizeItem($raw, $code)) !== null) {
                            $normalizedFeatured[] = $item;
                        }
                    }

                    $normalizedLatest = [];
                    foreach ($rawLatest as $raw) {
                        if (is_array($raw) && ($item = $this->normalizeItem($raw, $code)) !== null) {
                            $normalizedLatest[] = $item;
                        }
                    }

                    $successful[] = $code;
                    foreach ($normalizedFeatured as $item) {
                        $featuredItems[] = $item;
                    }
                    foreach ($normalizedLatest as $item) {
                        $latestItems[] = $item;
                    }
                } else {
                    $failed[] = [
                        'source' => $code,
                        'error_code' => (string) ($result['error_code'] ?? 'SOURCE_ERROR'),
                        'message' => (string) ($result['message'] ?? 'Aplikasi sumber mengembalikan status gagal.'),
                    ];
                }
            } catch (Throwable $e) {
                $this->logWarning('Unhandled exception when querying adapter for discovery', [
                    'source' => $code,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                $failed[] = [
                    'source' => $code,
                    'error_code' => 'SOURCE_EXCEPTION',
                    'message' => 'Terjadi kesalahan internal saat menghubungi aplikasi sumber.',
                ];
            }
        }

        $isPartial = count($failed) > 0 && count($successful) > 0;

        return [
            'status' => 'completed',
            'data' => [
                'featured' => $featuredItems,
                'latest' => $latestItems,
            ],
            'meta' => [
                'sources' => [
                    'successful' => array_values(array_unique($successful)),
                    'failed' => $failed,
                    'unsupported' => array_values(array_unique($unsupported)),
                ],
                'partial' => $isPartial,
                'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                'featured_count' => count($featuredItems),
                'latest_count' => count($latestItems),
            ],
        ];
    }

    /**
     * Normalize an item into the UIH Canonical Catalog Model v1 with discovery metadata.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    public function normalizeItem(array $item, string $fallbackSourceCode): ?array
    {
        $id = trim((string) ($item['id'] ?? $item['offer']['id'] ?? ''));
        if ($id === '') {
            $this->logWarning('Catalog discovery item rejected: missing id', [
                'source' => $fallbackSourceCode,
            ]);

            return null;
        }

        $name = trim((string) ($item['name'] ?? $item['offer']['name'] ?? ''));
        if ($name === '') {
            $this->logWarning('Catalog discovery item rejected: missing name', [
                'source' => $fallbackSourceCode,
                'item_id' => $id,
            ]);

            return null;
        }

        $rawPrice = $item['price'] ?? null;
        $rawAmount = null;
        $currency = 'IDR';

        if (is_array($rawPrice)) {
            if (array_key_exists('amount', $rawPrice) && is_numeric($rawPrice['amount'])) {
                $rawAmount = $rawPrice['amount'];
            }
            if (isset($rawPrice['currency']) && is_string($rawPrice['currency']) && trim($rawPrice['currency']) !== '') {
                $currency = strtoupper(trim($rawPrice['currency']));
            }
        } elseif (is_numeric($rawPrice)) {
            $rawAmount = $rawPrice;
        }

        if ($rawAmount === null || ! is_numeric($rawAmount) || (float) $rawAmount < 0) {
            $this->logWarning('Catalog discovery item rejected: invalid or missing price', [
                'source' => $fallbackSourceCode,
                'item_id' => $id,
            ]);

            return null;
        }

        $priceAmount = (int) round((float) $rawAmount);

        $rawProvider = is_array($item['provider'] ?? null) ? $item['provider'] : [];
        $providerId = (string) ($rawProvider['id'] ?? '');
        $providerCode = isset($rawProvider['code']) && is_string($rawProvider['code']) ? $rawProvider['code'] : null;
        $providerName = (string) ($rawProvider['name'] ?? 'Tanpa Penyedia');
        $providerImage = $this->normalizeImage($rawProvider['image'] ?? null);

        $rawContact = is_array($rawProvider['contact'] ?? null)
            ? $rawProvider['contact']
            : (is_array($item['contact'] ?? null) ? $item['contact'] : []);

        $phone = isset($rawContact['phone']) && is_string($rawContact['phone']) ? $rawContact['phone'] : null;
        $whatsapp = isset($rawContact['whatsapp']) && is_string($rawContact['whatsapp']) ? $rawContact['whatsapp'] : null;

        $rawLocation = is_array($rawProvider['location'] ?? null)
            ? $rawProvider['location']
            : (is_array($item['location'] ?? null) ? $item['location'] : []);

        $address = isset($rawLocation['address']) && is_string($rawLocation['address']) ? $rawLocation['address'] : null;
        $latitude = isset($rawLocation['latitude']) && is_numeric($rawLocation['latitude']) ? (float) $rawLocation['latitude'] : null;
        $longitude = isset($rawLocation['longitude']) && is_numeric($rawLocation['longitude']) ? (float) $rawLocation['longitude'] : null;

        $rawAvailability = $item['availability'] ?? null;
        $availability = match (true) {
            $rawAvailability === 'available',
            $rawAvailability === true => 'available',

            $rawAvailability === 'unavailable',
            $rawAvailability === false => 'unavailable',

            ($item['operational_status'] ?? null) === 'open' => 'available',
            ($item['operational_status'] ?? null) === 'closed' => 'unavailable',

            default => null,
        };

        $rawAttributes = $item['attributes'] ?? null;
        $attributes = is_array($rawAttributes) ? $rawAttributes : null;

        return [
            'id' => $id,
            'code' => isset($item['code']) && is_string($item['code']) ? $item['code'] : (isset($item['offer']['code']) && is_string($item['offer']['code']) ? $item['offer']['code'] : null),
            'name' => $name,
            'category' => isset($item['category']) && is_string($item['category']) ? $item['category'] : null,
            'summary' => isset($item['summary']) && is_string($item['summary']) ? $item['summary'] : (isset($item['offer']['summary']) && is_string($item['offer']['summary']) ? $item['offer']['summary'] : null),
            'price' => [
                'amount' => $priceAmount,
                'currency' => $currency,
            ],
            'image' => $this->normalizeImage($item['image'] ?? null),
            'availability' => $availability,
            'provider' => [
                'id' => $providerId,
                'code' => $providerCode,
                'name' => $providerName,
                'image' => $providerImage,
                'contact' => [
                    'phone' => $phone,
                    'whatsapp' => $whatsapp,
                ],
                'location' => [
                    'address' => $address,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
            ],
            'source' => [
                'code' => (string) ($item['source']['code'] ?? $fallbackSourceCode),
            ],
            'attributes' => $attributes,
            'published_at' => isset($item['published_at']) && is_string($item['published_at']) && trim($item['published_at']) !== '' ? trim($item['published_at']) : null,
            'updated_at' => isset($item['updated_at']) && is_string($item['updated_at']) && trim($item['updated_at']) !== '' ? trim($item['updated_at']) : null,
        ];
    }

    private function normalizeImage(mixed $image): ?array
    {
        if (is_string($image) && trim($image) !== '') {
            return ['url' => trim($image)];
        }

        if (is_array($image) && isset($image['url']) && is_string($image['url']) && trim($image['url']) !== '') {
            return ['url' => trim($image['url'])];
        }

        return null;
    }

    protected function resolveCorrelationId(?string $incoming): string
    {
        if (is_string($incoming) && Str::isUuid(trim($incoming))) {
            return trim($incoming);
        }

        return (string) Str::uuid();
    }

    protected function logWarning(string $message, array $context = []): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message, $context);

            return;
        }

        if (class_exists(Log::class) && Facade::getFacadeApplication() !== null) {
            Log::warning($message, $context);
        }
    }
}
