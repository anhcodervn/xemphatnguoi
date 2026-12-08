<?php

namespace App\Features\TrafficFine\Services\Source;

use App\Features\TrafficFine\Exceptions\TrafficFineConfigurationException;
use App\Features\TrafficFine\Services\Source\Xephatnguoi\XephatnguoiV2Source;
use App\Features\TrafficFine\Services\TrafficFineProviderSettingsService;
use Illuminate\Contracts\Container\Container;

final class TrafficFineSourceRegistry
{
    public function __construct(
        private readonly Container $container,
        private readonly TrafficFineProviderSettingsService $providerSettings,
    ) {}

    public function activeName(): string
    {
        return $this->providerSettings->routing()['v1']['provider'];
    }

    /** @return array<string, mixed> */
    public function activeConfig(): array
    {
        return $this->providerSettings->configuration($this->activeName());
    }

    public function resolve(): TrafficFineSourceInterface
    {
        return $this->resolveForVersion('v1');
    }

    public function resolveForVersion(string $version): TrafficFineSourceInterface
    {
        $route = $this->providerSettings->routing()[$version];
        if ($version === 'v2' && $this->providerSettings->effectiveV2ApiVersion() === 'v1') {
            $route['api_version'] = 'v1';
        }
        $activeName = $route['provider'];

        if ($activeName === '') {
            throw new TrafficFineConfigurationException('Chưa bật nguồn tra cứu nào.');
        }

        $configuration = $this->providerSettings->configuration($activeName);
        $driver = $configuration['driver'] ?? null;

        if (! is_string($driver) || ! is_a($driver, TrafficFineSourceInterface::class, true)) {
            throw new TrafficFineConfigurationException('Nguồn tra cứu không được hỗ trợ.');
        }

        $settings = $this->providerSettings->forProvider($activeName);
        $source = $this->container->makeWith($driver, ['providerSettings' => $settings]);

        if ($route['api_version'] === 'v2') {
            $v2Driver = $configuration['v2_driver'] ?? XephatnguoiV2Source::class;
            $source = $this->container->makeWith($v2Driver, [
                'providerSettings' => $settings,
                'source' => $source,
                'fallbackSource' => $source,
            ]);
        }

        if (! $source instanceof TrafficFineSourceInterface) {
            throw new TrafficFineConfigurationException('Nguồn tra cứu không được hỗ trợ.');
        }

        return $source;
    }
}
