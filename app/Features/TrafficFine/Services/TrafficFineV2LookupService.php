<?php

namespace App\Features\TrafficFine\Services;

use App\Features\TrafficFine\DTOs\TrafficFineLookupResponseDto;
use App\Features\TrafficFine\Services\Source\TrafficFineSourceRegistry;
use App\Models\User;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

class TrafficFineV2LookupService
{
    private readonly TrafficFineLookupService $lookupService;

    public function __construct(
        LicensePlateNormalizer $normalizer,
        TrafficFineSourceRegistry $sources,
        CacheFactory $cache,
    ) {
        $this->lookupService = new TrafficFineLookupService(
            $normalizer,
            $sources->resolveForVersion('v2'),
            $cache,
            'v2',
            true,
        );
    }

    public function lookup(
        string $plate,
        string $vehicleType,
        ?User $user = null,
        ?string $ip = null,
        bool $forceRefresh = false,
    ): TrafficFineLookupResponseDto {
        return $this->lookupService->lookup(
            plate: $plate,
            vehicleType: $vehicleType,
            user: $user,
            ip: $ip,
            forceRefresh: $forceRefresh,
        );
    }

    public function findCachedResult(string $plate, string $vehicleType): ?TrafficFineLookupResponseDto
    {
        return $this->lookupService->findCachedResult($plate, $vehicleType);
    }
}
