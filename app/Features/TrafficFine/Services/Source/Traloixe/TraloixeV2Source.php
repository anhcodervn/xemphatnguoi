<?php

namespace App\Features\TrafficFine\Services\Source\Traloixe;

use App\Features\TrafficFine\DTOs\TrafficFineLookupResultDataDto;
use App\Features\TrafficFine\Enums\VehicleType;
use App\Features\TrafficFine\Exceptions\TrafficFineProviderException;
use App\Features\TrafficFine\Services\Source\TrafficFineSourceInterface;

final class TraloixeV2Source implements TrafficFineSourceInterface
{
    public function __construct(private readonly TraloixeSource $source) {}

    public function name(): string
    {
        return $this->source->name().'_v2';
    }

    public function lookup(string $normalizedPlate, VehicleType $vehicleType): TrafficFineLookupResultDataDto
    {
        try {
            return $this->source->lookupVersion($normalizedPlate, $vehicleType, true);
        } catch (TrafficFineProviderException) {
            return $this->source->lookup($normalizedPlate, $vehicleType);
        }
    }
}
