<?php

namespace App\Features\TrafficFine\Controllers;

use App\Features\TrafficFine\Requests\AdminCachedPlateIndexRequest;
use App\Features\TrafficFine\Requests\AdminTrafficFineLookupLogRequest;
use App\Features\TrafficFine\Requests\AdminTrafficFineReportRequest;
use App\Features\TrafficFine\Requests\StoreTrafficFineProviderRequest;
use App\Features\TrafficFine\Requests\UpdateApiBillingSettingRequest;
use App\Features\TrafficFine\Requests\UpdateTrafficFineProviderRequest;
use App\Features\TrafficFine\Requests\UpdateTrafficFineRoutingRequest;
use App\Features\TrafficFine\Services\ApiDocumentationSettingsService;
use App\Features\TrafficFine\Services\ApiLookupAvailabilityService;
use App\Features\TrafficFine\Services\ApiLookupBillingService;
use App\Features\TrafficFine\Services\ApiUsageStatisticsService;
use App\Features\TrafficFine\Services\CachedPlateService;
use App\Features\TrafficFine\Services\TrafficFineProviderBalanceService;
use App\Features\TrafficFine\Services\TrafficFineProviderOverviewService;
use App\Features\TrafficFine\Services\TrafficFineProviderSettingsService;
use App\Features\TrafficFine\Services\TrafficFineStatisticsService;
use App\Http\Controllers\Controller;
use App\Models\TrafficFineLookupLog;
use App\Support\SettingStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class TrafficFineAdminController extends Controller
{
    public function overview(TrafficFineStatisticsService $statistics): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => [
                'metrics' => $statistics->overview(),
            ],
        ]);
    }

    public function report(
        AdminTrafficFineReportRequest $request,
        TrafficFineStatisticsService $statistics,
    ): JsonResponse {
        return response()->json([
            'status' => true,
            'data' => $statistics->detailedReport($request->integer('days', 30)),
        ]);
    }

    public function results(
        AdminCachedPlateIndexRequest $request,
        CachedPlateService $cachedPlates,
    ): JsonResponse {
        return response()->json([
            'status' => true,
            'data' => $cachedPlates->paginate($request->validated()),
        ]);
    }

    public function logs(AdminTrafficFineLookupLogRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $search = trim($request->string('search')->toString());

        $query = TrafficFineLookupLog::query()
            ->with('user:id,username,email')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('plate', 'like', "%{$search}%")
                        ->orWhere('ip', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($userQuery) => $userQuery
                            ->where('username', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->when(
                $request->filled('api_version'),
                fn ($query) => $query->where('api_version', $request->string('api_version')->toString()),
            )
            ->when(
                $request->filled('status'),
                fn ($query) => $query->where('status', $request->string('status')->toString()),
            )
            ->when($request->filled('from'), fn ($query) => $query->whereDate('created_at', '>=', $validated['from']))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('created_at', '<=', $validated['to']));

        $logs = (clone $query)
            ->latest('created_at')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        $summaryQuery = clone $query;
        $failureQuery = (clone $query)->where('status', 'provider_error');

        return response()->json([
            'status' => true,
            'data' => [
                'logs' => $logs,
                'summary' => [
                    'total' => (clone $summaryQuery)->count(),
                    'completed' => (clone $summaryQuery)->whereIn('status', ['success', 'no_violation'])->count(),
                    'provider_errors' => (clone $failureQuery)->count(),
                    'affected_users' => (clone $failureQuery)->whereNotNull('user_id')->distinct()->count('user_id'),
                    'anonymous_requests' => (clone $failureQuery)->whereNull('user_id')->count(),
                    'affected_anonymous_ips' => (clone $failureQuery)->whereNull('user_id')->whereNotNull('ip')->distinct()->count('ip'),
                    'first_failure_at' => (clone $failureQuery)->oldest('created_at')->value('created_at'),
                    'last_failure_at' => (clone $failureQuery)->latest('created_at')->value('created_at'),
                ],
            ],
        ]);
    }

    public function provider(TrafficFineProviderSettingsService $providerSettings, TrafficFineProviderOverviewService $overview): JsonResponse
    {
        $routing = $providerSettings->routing();
        $lastErrors = TrafficFineLookupLog::query()
            ->where('status', 'provider_error')
            ->whereNotNull('provider')
            ->selectRaw('provider, MAX(created_at) as last_error_at')
            ->groupBy('provider')
            ->pluck('last_error_at', 'provider');

        $providers = collect($providerSettings->providerNames())
            ->map(function (string $provider) use ($providerSettings, $lastErrors, $routing): array {
                $assigned = array_keys(array_filter($routing, fn (array $route): bool => $route['provider'] === $provider));
                $configuration = $providerSettings->adminConfiguration($provider, $assigned);
                $lastError = collect([$lastErrors->get($provider), $lastErrors->get($provider.'_v2')])->filter()->sortDesc()->first();
                $configuration['last_error'] = filled($lastError)
                    ? Carbon::parse((string) $lastError)->toISOString()
                    : null;

                return $configuration;
            })
            ->values();

        $activeProvider = $providerSettings->activeName();
        $activeConfiguration = $providers->firstWhere('name', $activeProvider);
        $operations = $overview->today($providerSettings->providerNames());

        return response()->json([
            'status' => true,
            'data' => [
                'active_provider' => $activeProvider !== '' ? $activeProvider : null,
                'drivers' => $providerSettings->driverNames(),
                'providers' => $providers->all(),
                'routing' => $routing,
                'driver_options' => collect($providerSettings->driverNames())->map(fn (string $driver): array => [
                    'name' => $driver,
                    'label' => config("traffic-fines.sources.{$driver}.label", $driver),
                    'url' => config("traffic-fines.sources.{$driver}.allowed_urls.0", ''),
                ])->all(),
                'operations' => $operations,
                ...($activeConfiguration ?? [
                    'name' => '',
                    'enabled' => false,
                    'status' => 'disabled',
                ]),
            ],
        ]);
    }

    public function updateProviderRouting(
        UpdateTrafficFineRoutingRequest $request,
        TrafficFineProviderSettingsService $providerSettings,
    ): JsonResponse {
        $providerSettings->updateRouting($request->validated());

        return response()->json(['status' => true, 'message' => 'Đã lưu phân luồng API.', 'data' => [
            'routing' => $providerSettings->routing(),
        ]]);
    }

    public function storeProvider(
        StoreTrafficFineProviderRequest $request,
        TrafficFineProviderSettingsService $providerSettings,
    ): JsonResponse {
        $provider = $providerSettings->create($request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Đã thêm nguồn dữ liệu.',
            'data' => $providerSettings->adminConfiguration($provider->name),
        ], 201);
    }

    public function updateProvider(
        UpdateTrafficFineProviderRequest $request,
        string $provider,
        TrafficFineProviderSettingsService $providerSettings,
    ): JsonResponse {
        abort_unless(in_array($provider, $providerSettings->providerNames(), true), 404);

        $providerSettings->update($provider, $request->validated());

        return response()->json([
            'status' => true,
            'message' => 'Đã cập nhật cấu hình nguồn dữ liệu.',
            'data' => [
                'active_provider' => $providerSettings->activeName() ?: null,
                'provider' => $providerSettings->adminConfiguration($provider),
            ],
        ]);
    }

    public function destroyProvider(
        string $provider,
        TrafficFineProviderSettingsService $providerSettings,
    ): JsonResponse {
        abort_unless($providerSettings->exists($provider), 404);

        if (! $providerSettings->delete($provider)) {
            return response()->json([
                'status' => false,
                'message' => 'Nguồn hệ thống không thể xoá, bạn có thể tắt nguồn này.',
            ], 422);
        }

        return response()->json([
            'status' => true,
            'message' => 'Đã xoá nguồn dữ liệu.',
        ]);
    }

    public function providerBalance(
        string $provider,
        TrafficFineProviderSettingsService $providerSettings,
        TrafficFineProviderBalanceService $balanceService,
    ): JsonResponse {
        abort_unless($providerSettings->exists($provider), 404);

        return response()->json([
            'status' => true,
            'data' => $balanceService->get($provider, request()->boolean('refresh')),
        ]);
    }

    public function billing(
        ApiLookupBillingService $billingService,
        ApiLookupAvailabilityService $availabilityService,
        TrafficFineProviderSettingsService $providerSettings,
        ApiDocumentationSettingsService $documentationSettings,
        ApiUsageStatisticsService $statistics,
    ): JsonResponse {
        return response()->json([
            'status' => true,
            'data' => [
                'api_request_price' => $billingService->pricePerRequest(),
                'api_v2_request_price' => $billingService->v2PricePerRequest(),
                'api_request_cost' => $billingService->costPerRequest(),
                'api_v2_request_cost' => $billingService->v2CostPerRequest(),
                'api_v1_enabled' => $availabilityService->isEnabled('v1'),
                'api_v2_enabled' => $availabilityService->isEnabled('v2'),
                'api_v2_provider_version' => $providerSettings->v2ApiVersion(),
                'api_v1_description' => $documentationSettings->v1Description(),
                'api_v2_description' => $documentationSettings->v2Description(),
                'summary' => $statistics->summary(),
                'chart' => $statistics->daily(days: 30),
            ],
        ]);
    }

    public function updateBilling(
        UpdateApiBillingSettingRequest $request,
        SettingStore $settingStore,
        ApiLookupBillingService $billingService,
        ApiLookupAvailabilityService $availabilityService,
        TrafficFineProviderSettingsService $providerSettings,
        ApiDocumentationSettingsService $documentationSettings,
        ApiUsageStatisticsService $statistics,
    ): JsonResponse {
        $validated = $request->validated();

        $settingStore->putString(
            ApiLookupBillingService::PRICE_SETTING_KEY,
            (string) $request->integer('api_request_price'),
        );
        $settingStore->putString(
            ApiLookupBillingService::V2_PRICE_SETTING_KEY,
            (string) $request->integer('api_v2_request_price'),
        );
        $settingStore->putString(
            ApiLookupBillingService::COST_SETTING_KEY,
            (string) $request->integer('api_request_cost'),
        );
        $settingStore->putString(
            ApiLookupBillingService::V2_COST_SETTING_KEY,
            (string) $request->integer('api_v2_request_cost'),
        );

        if ($request->hasAny(['api_v1_enabled', 'api_v2_enabled'])) {
            $availabilityService->update(
                $request->has('api_v1_enabled')
                    ? $request->boolean('api_v1_enabled')
                    : $availabilityService->isEnabled('v1'),
                $request->has('api_v2_enabled')
                    ? $request->boolean('api_v2_enabled')
                    : $availabilityService->isEnabled('v2'),
            );
        }

        $documentationSettings->update($validated);

        if (isset($validated['api_v2_provider_version'])) {
            $settingStore->putString(TrafficFineProviderSettingsService::V2_API_VERSION_KEY, $validated['api_v2_provider_version']);
        }

        return response()->json([
            'status' => true,
            'message' => 'Đã cập nhật giá bán, giá cost và mô tả API.',
            'data' => [
                'api_request_price' => $billingService->pricePerRequest(),
                'api_v2_request_price' => $billingService->v2PricePerRequest(),
                'api_request_cost' => $billingService->costPerRequest(),
                'api_v2_request_cost' => $billingService->v2CostPerRequest(),
                'api_v1_enabled' => $availabilityService->isEnabled('v1'),
                'api_v2_enabled' => $availabilityService->isEnabled('v2'),
                'api_v2_provider_version' => $providerSettings->v2ApiVersion(),
                'api_v1_description' => $documentationSettings->v1Description(),
                'api_v2_description' => $documentationSettings->v2Description(),
                'summary' => $statistics->summary(),
                'chart' => $statistics->daily(days: 30),
            ],
        ]);
    }
}
