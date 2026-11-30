<?php

namespace App\Contracts\Catalog;

interface DiscoverySourceAdapterInterface extends SourceAdapterInterface
{
    /**
     * Check whether this adapter supports the given capability.
     */
    public function hasCapability(string $capability): bool;

    /**
     * Get the list of capabilities supported by this adapter.
     *
     * @return array<int, string>
     */
    public function getCapabilities(): array;

    /**
     * Fetch discovery catalog items adhering to UIH Canonical Catalog Contract.
     *
     * @return array{
     *     status: 'completed'|'failed',
     *     data?: array{
     *         featured: array<int, array<string, mixed>>,
     *         latest: array<int, array<string, mixed>>
     *     },
     *     error_code?: string,
     *     message?: string
     * }
     */
    public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array;
}
