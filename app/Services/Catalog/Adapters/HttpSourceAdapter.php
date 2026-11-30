<?php

namespace App\Services\Catalog\Adapters;

use App\Contracts\Catalog\DiscoverySourceAdapterInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

class HttpSourceAdapter implements DiscoverySourceAdapterInterface
{
    public function __construct(
        protected string $sourceCode,
        protected string $sourceName,
        protected string $baseUrl,
        protected ?string $token = null,
        protected float $timeoutSeconds = 2.0,
        protected float $connectTimeoutSeconds = 1.0,
        protected string $searchPath = '/api/v1/s2s/catalog/search',
        protected ?LoggerInterface $logger = null,
        protected ?string $correlationId = null,
        protected array $capabilities = ['search'],
        protected string $discoveryPath = '/api/v1/s2s/catalog/discovery'
    ) {}

    /**
     * @return array<int, string>
     */
    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    public function hasCapability(string $capability): bool
    {
        return in_array(strtolower(trim($capability)), $this->capabilities, true);
    }

    public function getDiscoveryPath(): string
    {
        return $this->discoveryPath;
    }

    public function getSourceCode(): string
    {
        return $this->sourceCode;
    }

    public function getSourceName(): string
    {
        return $this->sourceName;
    }

    public function setCorrelationId(?string $correlationId): self
    {
        $this->correlationId = $correlationId;

        return $this;
    }

    public function withCorrelationId(?string $correlationId): self
    {
        $clone = clone $this;
        $clone->correlationId = $correlationId;

        return $clone;
    }

    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getTimeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    public function getConnectTimeoutSeconds(): float
    {
        return $this->connectTimeoutSeconds;
    }

    public function getSearchPath(): string
    {
        return $this->searchPath;
    }

    /**
     * Search the external source via HTTP S2S API.
     *
     * @return array{
     *     status: 'completed'|'failed',
     *     data?: array<int, array<string, mixed>>,
     *     error_code?: string,
     *     message?: string
     * }
     */
    public function search(string $query, int $limit = 20): array
    {
        $url = rtrim($this->baseUrl, '/').'/'.ltrim($this->searchPath, '/');
        $correlationId = $this->resolveCorrelationId();

        try {
            $client = Http::timeout($this->timeoutSeconds)
                ->connectTimeout($this->connectTimeoutSeconds)
                ->acceptJson();

            if (! empty($this->token)) {
                $client = $client->withToken($this->token);
            }

            if (! empty($correlationId)) {
                $client = $client->withHeaders([
                    'X-Correlation-ID' => $correlationId,
                ]);
            }

            $response = $client->get($url, [
                'q' => $query,
                'limit' => $limit,
            ]);

            // 1. Authentication / Authorization Failure (401 / 403)
            if ($response->status() === 401 || $response->status() === 403) {
                $this->logWarning('Source authentication or authorization failed', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_AUTH_ERROR',
                    'message' => 'Autentikasi ke aplikasi sumber gagal.',
                ];
            }

            // 2. Request validation failure at source (422)
            if ($response->status() === 422) {
                $this->logWarning('Source rejected search parameters', [
                    'source' => $this->sourceCode,
                    'status' => 422,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_INVALID_REQUEST',
                    'message' => 'Parameter pencarian ditolak oleh aplikasi sumber.',
                ];
            }

            // 3. Upstream Rate Limiting (429)
            if ($response->status() === 429) {
                $this->logWarning('Source rate limit exceeded', [
                    'source' => $this->sourceCode,
                    'status' => 429,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_UNAVAILABLE',
                    'message' => 'Aplikasi sumber membatasi kuota permintaan.',
                ];
            }

            // 4. Other Client Errors (4xx, e.g. 400 Bad Request, 404 Not Found)
            if ($response->clientError()) {
                $this->logWarning('Source rejected client request with 4xx status', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_INVALID_REQUEST',
                    'message' => 'Permintaan ke aplikasi sumber tidak valid.',
                ];
            }

            // 5. Upstream Server Error (500–599, e.g. 500, 502, 503, 504)
            if ($response->serverError()) {
                $this->logWarning('Source server returned error status', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_UNAVAILABLE',
                    'message' => 'Aplikasi sumber sedang mengalami gangguan.',
                ];
            }

            // 6. Any other non-success status code (failsafe)
            if (! $response->successful()) {
                $this->logWarning('Source returned unexpected non-success status', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_ERROR',
                    'message' => 'Aplikasi sumber mengembalikan status tidak terduga.',
                ];
            }

            // 7. Validate JSON payload
            $json = $response->json();
            if ($json === null || ! is_array($json)) {
                $this->logWarning('Source response is not valid JSON', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_MALFORMED_RESPONSE',
                    'message' => 'Format data dari aplikasi sumber tidak valid.',
                ];
            }

            // Extract data array (supports envelope `{ success: true, data: [...] }` or root list `[...]`)
            if (array_key_exists('data', $json)) {
                if (! is_array($json['data'])) {
                    $this->logWarning('Source response data property is not an array', [
                        'source' => $this->sourceCode,
                    ]);

                    return [
                        'status' => 'failed',
                        'error_code' => 'SOURCE_MALFORMED_RESPONSE',
                        'message' => 'Format data dari aplikasi sumber tidak valid.',
                    ];
                }

                $items = $json['data'];
            } elseif (array_is_list($json)) {
                $items = $json;
            } else {
                $this->logWarning('Source response lacks data array property', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_MALFORMED_RESPONSE',
                    'message' => 'Format data dari aplikasi sumber tidak valid.',
                ];
            }

            return [
                'status' => 'completed',
                'data' => $items,
            ];
        } catch (ConnectionException $e) {
            $msg = strtolower($e->getMessage());
            $isTimeout = str_contains($msg, 'timeout')
                || str_contains($msg, 'timed out')
                || str_contains($msg, 'curl error 28');

            $this->logWarning($isTimeout ? 'Source request timed out' : 'Source connection failed', [
                'source' => $this->sourceCode,
            ]);

            return [
                'status' => 'failed',
                'error_code' => $isTimeout ? 'SOURCE_TIMEOUT' : 'SOURCE_CONNECTION_ERROR',
                'message' => $isTimeout
                    ? 'Koneksi ke aplikasi sumber melebihi batas waktu.'
                    : 'Tidak dapat terhubung ke aplikasi sumber.',
            ];
        } catch (\Throwable $e) {
            $msg = strtolower($e->getMessage());
            $isTimeout = str_contains($msg, 'timeout')
                || str_contains($msg, 'timed out')
                || str_contains($msg, 'curl error 28');

            $isConnection = str_contains($msg, 'connection refused')
                || str_contains($msg, 'could not resolve host')
                || str_contains($msg, 'curl error 7')
                || str_contains($msg, 'curl error 6');

            if ($isTimeout) {
                $this->logWarning('Source request timed out', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_TIMEOUT',
                    'message' => 'Koneksi ke aplikasi sumber melebihi batas waktu.',
                ];
            }

            if ($isConnection) {
                $this->logWarning('Source connection failed', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_CONNECTION_ERROR',
                    'message' => 'Tidak dapat terhubung ke aplikasi sumber.',
                ];
            }

            $this->logWarning('Unexpected exception during source HTTP search', [
                'source' => $this->sourceCode,
                'exception' => $e::class,
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'SOURCE_ERROR',
                'message' => 'Terjadi kesalahan saat menghubungi aplikasi sumber.',
            ];
        }
    }

    /**
     * Query discovery catalog items from the external source via HTTP S2S API.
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
    public function discovery(int $featuredLimit = 10, int $latestLimit = 10): array
    {
        $url = rtrim($this->baseUrl, '/').'/'.ltrim($this->discoveryPath, '/');
        $correlationId = $this->resolveCorrelationId();

        try {
            $client = Http::timeout($this->timeoutSeconds)
                ->connectTimeout($this->connectTimeoutSeconds)
                ->acceptJson();

            if (! empty($this->token)) {
                $client = $client->withToken($this->token);
            }

            if (! empty($correlationId)) {
                $client = $client->withHeaders(['X-Correlation-ID' => $correlationId]);
            }

            $response = $client->get($url, [
                'featured_limit' => $featuredLimit,
                'latest_limit' => $latestLimit,
            ]);

            if ($response->status() === 429) {
                $this->logWarning('Source rate limit exceeded during discovery', [
                    'source' => $this->sourceCode,
                    'status' => 429,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_RATE_LIMITED',
                    'message' => 'Aplikasi sumber membatasi kuota permintaan.',
                ];
            }

            if ($response->clientError()) {
                $this->logWarning('Source rejected discovery request with 4xx status', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_INVALID_REQUEST',
                    'message' => 'Permintaan discovery ke aplikasi sumber tidak valid.',
                ];
            }

            if ($response->serverError()) {
                $this->logWarning('Source server returned error status during discovery', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_UNAVAILABLE',
                    'message' => 'Aplikasi sumber sedang mengalami gangguan.',
                ];
            }

            if (! $response->successful()) {
                $this->logWarning('Source returned unexpected non-success status during discovery', [
                    'source' => $this->sourceCode,
                    'status' => $response->status(),
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_ERROR',
                    'message' => 'Aplikasi sumber mengembalikan status tidak terduga.',
                ];
            }

            $json = $response->json();
            if ($json === null || ! is_array($json)) {
                $this->logWarning('Source discovery response is not valid JSON', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_MALFORMED_RESPONSE',
                    'message' => 'Format data dari aplikasi sumber tidak valid.',
                ];
            }

            $data = $json['data'] ?? $json;
            if (! is_array($data)) {
                $this->logWarning('Source discovery response data is not an array/object', [
                    'source' => $this->sourceCode,
                ]);

                return [
                    'status' => 'failed',
                    'error_code' => 'SOURCE_MALFORMED_RESPONSE',
                    'message' => 'Format data discovery dari aplikasi sumber tidak valid.',
                ];
            }

            $featured = isset($data['featured']) && is_array($data['featured']) ? $data['featured'] : [];
            $latest = isset($data['latest']) && is_array($data['latest']) ? $data['latest'] : [];

            return [
                'status' => 'completed',
                'data' => [
                    'featured' => $featured,
                    'latest' => $latest,
                ],
            ];
        } catch (ConnectionException $e) {
            $msg = strtolower($e->getMessage());
            $isTimeout = str_contains($msg, 'timeout')
                || str_contains($msg, 'timed out')
                || str_contains($msg, 'curl error 28');

            $this->logWarning($isTimeout ? 'Source discovery request timed out' : 'Source discovery connection failed', [
                'source' => $this->sourceCode,
                'timeout_seconds' => $this->timeoutSeconds,
                'message' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'error_code' => $isTimeout ? 'SOURCE_TIMEOUT' : 'SOURCE_CONNECTION_ERROR',
                'message' => $isTimeout
                    ? 'Koneksi ke aplikasi sumber melebihi batas waktu.'
                    : 'Tidak dapat terhubung ke aplikasi sumber.',
            ];
        } catch (\Throwable $e) {
            $this->logWarning('Unexpected exception during source HTTP discovery', [
                'source' => $this->sourceCode,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'error_code' => 'SOURCE_ERROR',
                'message' => 'Terjadi kesalahan saat menghubungi aplikasi sumber.',
            ];
        }
    }

    /**
     * Resolve correlation ID safely from explicit property, request context, or generate a shared UUID for the search session.
     */
    protected function resolveCorrelationId(): string
    {
        if (! empty($this->correlationId)) {
            return $this->correlationId;
        }

        if (class_exists(Facade::class) && Facade::getFacadeApplication() !== null) {
            try {
                $req = request();
                if ($req !== null) {
                    $header = $req->header('X-Correlation-ID');
                    if (is_string($header) && trim($header) !== '') {
                        return trim($header);
                    }

                    $attr = $req->attributes->get('correlation_id');
                    if (is_string($attr) && trim($attr) !== '') {
                        return trim($attr);
                    }

                    // Generate once for this HTTP request lifecycle and persist in request attributes
                    $generated = (string) Str::uuid();
                    $req->attributes->set('correlation_id', $generated);

                    return $generated;
                }
            } catch (\Throwable) {
                // Ignore and fallback to UUID
            }
        }

        return (string) Str::uuid();
    }

    /**
     * Safely log a warning without logging sensitive credentials or throwing when container is not booted.
     *
     * @param  array<string, mixed>  $context
     */
    protected function logWarning(string $message, array $context = []): void
    {
        // Enforce safe context: never log tokens, passwords, or auth headers
        unset($context['token'], $context['password'], $context['authorization'], $context['secret']);

        if ($this->logger !== null) {
            $this->logger->warning($message, $context);

            return;
        }

        if (class_exists(Log::class) && Facade::getFacadeApplication() !== null) {
            Log::warning($message, $context);
        }
    }
}
