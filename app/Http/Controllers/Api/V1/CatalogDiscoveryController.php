<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CatalogDiscoveryRequest;
use App\Services\Catalog\CatalogDiscoveryCoordinator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class CatalogDiscoveryController extends Controller
{
    public function __construct(
        protected CatalogDiscoveryCoordinator $discoveryCoordinator
    ) {}

    public function __invoke(CatalogDiscoveryRequest $request): JsonResponse
    {
        $featuredLimit = (int) $request->validated('featured_limit', 10);
        $latestLimit = (int) $request->validated('latest_limit', 10);

        $correlationId = $request->header('X-Correlation-ID');
        if (! is_string($correlationId) || ! Str::isUuid(trim($correlationId))) {
            $correlationId = (string) Str::uuid();
        } else {
            $correlationId = trim($correlationId);
        }

        $result = $this->discoveryCoordinator->execute(
            featuredLimit: $featuredLimit,
            latestLimit: $latestLimit,
            correlationId: $correlationId
        );

        return response()->json($result, 200, [
            'X-Correlation-ID' => $correlationId,
        ]);
    }
}
