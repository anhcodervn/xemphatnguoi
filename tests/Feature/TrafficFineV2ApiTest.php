<?php

use App\Features\TrafficFine\Services\ApiLookupAvailabilityService;
use App\Features\TrafficFine\Services\TrafficFineProviderSettingsService;
use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\LookupHistory;
use App\Models\TrafficFineLookupLog;
use App\Models\TrafficFineResult;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\SettingStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'traffic-fines.api_v2.url' => 'https://api.xephatnguoi.com/v2/search',
        'traffic-fines.cache.store' => 'array',
        'traffic-fines.cache.ttl' => 86400,
        'traffic-fines.cache.error_ttl' => 60,
        'traffic-fines.billing.api_v2_request_price' => 150,
        'traffic-fines.billing.api_v2_request_cost' => 90,
        'traffic-fines.sources.xephatnguoi.token' => 'v2-provider-token',
    ]);

    Cache::store('array')->flush();
    Http::preventStrayRequests();
});

it('routes v2 to provider v1 with v2 billing independently of the public v1 gateway', function (bool $v1Enabled, string $vehicleType, int $providerType): void {
    $this->freezeTime();
    config([
        'traffic-fines.sources.xephatnguoi.url' => 'https://api.xephatnguoi.com/v1/search',
        'traffic-fines.billing.api_request_cost' => 7,
    ]);
    app(ApiLookupAvailabilityService::class)->update(v1Enabled: $v1Enabled, v2Enabled: true);
    app(SettingStore::class)->putString(TrafficFineProviderSettingsService::V2_API_VERSION_KEY, 'v1');
    Http::fake(['https://api.xephatnguoi.com/v1/search*' => Http::response([
        'status' => 'success', 'plate' => '61AA16152', 'type' => $providerType, 'data' => [], 'total' => 0,
    ])]);
    $account = trafficFineV2Account();
    $this->withHeaders($account['headers'])->getJson('/api/v2/lookup?plate=61AA16152&vehicle_type='.$vehicleType)
        ->assertOk()->assertJsonPath('data.is_latest', true);

    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(350.0)
        ->and((float) ApiLog::query()->sole()->unit_price)->toBe(150.0)
        ->and((float) ApiLog::query()->sole()->provider_cost)->toBe(7.0)
        ->and(TrafficFineResult::query()->sole()->api_version)->toBe('v2')
        ->and(TrafficFineResult::query()->sole()->expires_at->timestamp - now()->timestamp)->toBe(3600);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['type'] === $providerType && $request['plate'] === '61AA16152');
})->with([true, false])->with([
    'car' => ['car', 1],
    'motorbike' => ['motorbike', 2],
    'electric motorbike' => ['electric_motorbike', 3],
]);

it('returns provider v1 results when v2 is disabled even with a cached v2 provider error', function (bool $storedSetting, string $vehicleType, int $providerType): void {
    config([
        'traffic-fines.sources.xephatnguoi.url' => 'https://api.xephatnguoi.com/v1/search',
        'traffic-fines.billing.api_request_cost' => 7,
    ]);
    if ($storedSetting) {
        app(ApiLookupAvailabilityService::class)->update(v1Enabled: true, v2Enabled: false);
    } else {
        config(['traffic-fines.public_api.v2_enabled' => false]);
    }
    Cache::store('array')->put('traffic_fine_error:v2:xephatnguoi_v2:'.$vehicleType.':61AA16152', ['status' => 'provider_error'], 60);
    Http::fake(['https://api.xephatnguoi.com/v1/search*' => Http::response([
        'status' => 'success', 'plate' => '61AA16152', 'type' => $providerType, 'data' => [], 'total' => 0,
    ])]);
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])->getJson('/api/v2/lookup?plate=61AA16152&vehicle_type='.$vehicleType)
        ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.plate', '61AA16152')
        ->assertJsonPath('data.vehicle_type', $vehicleType);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.xephatnguoi.com/v1/search')
        && $request['type'] === $providerType && $request['plate'] === '61AA16152');
    expect(TrafficFineResult::query()->sole()->provider)->toBe('xephatnguoi')
        ->and(TrafficFineLookupLog::query()->sole()->api_version)->toBe('v2')
        ->and((float) ApiLog::query()->sole()->provider_cost)->toBe(7.0)
        ->and((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(350.0);
})->with(['stored setting' => true, 'configuration default' => false])->with([
    'car' => ['car', 1],
    'motorbike' => ['motorbike', 2],
    'electric motorbike' => ['electric_motorbike', 3],
]);

it('keeps v2 api in maintenance when both versions are disabled', function (): void {
    app(ApiLookupAvailabilityService::class)->update(v1Enabled: false, v2Enabled: false);
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertServiceUnavailable()->assertJsonPath('status', 'api_maintenance');

    Http::assertNothingSent();
    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(500.0);
});

/**
 * @return array{user: User, api_key: ApiKey, headers: array{X-API-KEY: string, X-API-SECRET: string}}
 */
function trafficFineV2Account(float $balance = 500): array
{
    $user = User::factory()->create();
    $user->wallet()->update([
        'balance' => $balance,
        'total_spent' => 0,
    ]);

    $secret = 'sk_'.Str::random(40);
    $apiKey = ApiKey::query()->create([
        'user_id' => $user->id,
        'key_type' => ApiKey::TYPE_WALLET,
        'name' => 'API v2 test key',
        'api_key' => 'ak_'.Str::lower(Str::random(28)),
        'api_secret_hash' => Hash::make($secret),
        'api_secret_encrypted' => $secret,
        'permissions' => ['traffic-fines.lookup'],
        'ip_whitelist' => ['*'],
        'status' => ApiKey::STATUS_ACTIVE,
    ]);

    return [
        'user' => $user,
        'api_key' => $apiKey,
        'headers' => [
            'X-API-KEY' => $apiKey->api_key,
            'X-API-SECRET' => $secret,
        ],
    ];
}

function fakeSuccessfulTrafficFineV2Response(): void
{
    Http::fake([
        'https://api.xephatnguoi.com/v2/search*' => Http::response([
            'status' => 'success',
            'plate' => '30K12345',
            'type' => 1,
            'data' => [],
            'total' => 0,
            'timestamp' => '2026-09-05 17:26:21',
        ]),
    ]);
}

it('keeps the public price and records upstream v2 cost for independently routed APIs', function (string $version, int $price): void {
    config(['traffic-fines.sources.traloixe.token' => 'routed-token', 'traffic-fines.billing.api_request_price' => 20]);
    app(TrafficFineProviderSettingsService::class)->updateRouting([
        'v1' => ['provider' => 'traloixe', 'api_version' => 'v2'],
        'v2' => ['provider' => 'traloixe', 'api_version' => 'v2'],
    ]);
    Http::fake(['https://traloixe.vn/api/v2/search*' => Http::response([
        'status' => 'success', 'plate' => '30K12345', 'total' => 0, 'data' => [],
    ])]);
    $account = trafficFineV2Account();
    $this->getJson("/api/{$version}/lookup?plate=30K12345&vehicle_type=car", $account['headers'])->assertOk();
    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe((float) (500 - $price))
        ->and((float) ApiLog::query()->sole()->unit_price)->toBe((float) $price)
        ->and((float) ApiLog::query()->sole()->provider_cost)->toBe(90.0);
    Http::assertSentCount(1);
})->with([['v1', 20], ['v2', 150]]);

it('does not charge when an API has no assigned provider', function (string $version): void {
    app(TrafficFineProviderSettingsService::class)->updateRouting([
        'v1' => ['provider' => null, 'api_version' => 'v1'],
        'v2' => ['provider' => null, 'api_version' => 'v2'],
    ]);
    $account = trafficFineV2Account();
    $this->getJson("/api/{$version}/lookup?plate=30K12345&vehicle_type=car", $account['headers'])
        ->assertServiceUnavailable()->assertJsonPath('status', 'provider_error');
    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(500.0);
    Http::assertNothingSent();
})->with(['v1', 'v2']);

it('uses the independently assigned xephatnguoi v2 and charges 150 dong for each successful request', function (): void {
    app(SettingStore::class)->putString(TrafficFineProviderSettingsService::ACTIVE_PROVIDER_KEY, 'another_provider');
    app(SettingStore::class)->putString('traffic_fine_route_v2_provider', 'xephatnguoi');
    fakeSuccessfulTrafficFineV2Response();
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertOk()
        ->assertJsonMissingPath('cached')
        ->assertJsonMissingPath('data.created_cache')
        ->assertJsonPath('data.plate', '30K12345')
        ->assertJsonPath('data.vehicle_type', 'car');

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertOk()
        ->assertJsonMissingPath('cached')
        ->assertJsonMissingPath('data.created_cache');

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return parse_url($request->url(), PHP_URL_PATH) === '/v2/search'
            && $query === ['plate' => '30K12345', 'type' => '1']
            && $request->hasHeader('Authorization', 'Bearer v2-provider-token');
    });

    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(200.0)
        ->and(WalletTransaction::query()->where('reference_type', 'traffic_fine_api_v2_request')->count())->toBe(2)
        ->and(ApiLog::query()->where('endpoint', 'api/v2/lookup')->where('unit_price', 150)->count())->toBe(2)
        ->and(ApiLog::query()->where('endpoint', 'api/v2/lookup')->where('provider_cost', 90)->count())->toBe(2)
        ->and(TrafficFineResult::query()->where('provider', 'xephatnguoi_v2')->where('api_version', 'v2')->count())->toBe(1)
        ->and(TrafficFineLookupLog::query()->where('provider', 'xephatnguoi_v2')->where('api_version', 'v2')->count())->toBe(2)
        ->and(LookupHistory::query()->whereBelongsTo($account['user'])->where('api_version', 'v2')->count())->toBe(2)
        ->and(Cache::store('array')->has('traffic_fine:v2:xephatnguoi_v2:car:30K12345'))->toBeTrue();

    Sanctum::actingAs($account['user']);
    $this->getJson('/api/client/traffic-fines/api-usage')
        ->assertOk()
        ->assertJsonPath('data.logs.data.0.api_version', 'v2')
        ->assertJsonPath('data.logs.data.1.api_version', 'v2');

    $this->getJson('/api/client/traffic-fines/histories')
        ->assertOk()
        ->assertJsonPath('data.data.0.api_version', 'v2')
        ->assertJsonPath('data.data.1.api_version', 'v2');
});

it('fetches and caches v2 even when the same plate already has a fresh v1 result', function (): void {
    $v1CheckedAt = now()->subMinute();
    $v1Result = TrafficFineResult::factory()->create([
        'plate' => '30K12345',
        'vehicle_type' => 'car',
        'provider' => 'xephatnguoi_v2',
        'api_version' => 'v1',
        'violation_count' => 3,
        'checked_at' => $v1CheckedAt,
        'expires_at' => $v1CheckedAt->copy()->addDay(),
    ]);
    Cache::store('array')->put('traffic_fine:v1:xephatnguoi_v2:car:30K12345', [
        'api_version' => 'v1',
        'data' => [
            'plate' => '30K12345',
            'display_plate' => '30K-123.45',
            'vehicle_type' => 'car',
            'status' => 'success',
            'violation_count' => 3,
            'violations' => [],
            'checked_at' => $v1CheckedAt->toISOString(),
        ],
        'result_id' => $v1Result->id,
    ], 86400);
    fakeSuccessfulTrafficFineV2Response();
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertOk()
        ->assertJsonMissingPath('cached')
        ->assertJsonPath('data.violation_count', 0);

    Http::assertSentCount(1);
    expect(TrafficFineResult::query()->where('plate', '30K12345')->count())->toBe(2)
        ->and(Cache::store('array')->has('traffic_fine:v1:xephatnguoi_v2:car:30K12345'))->toBeTrue()
        ->and(Cache::store('array')->has('traffic_fine:v2:xephatnguoi_v2:car:30K12345'))->toBeTrue();
});

it('rejects insufficient v2 balance before calling or charging the provider', function (): void {
    fakeSuccessfulTrafficFineV2Response();
    $account = trafficFineV2Account(balance: 149);

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertStatus(402)
        ->assertJsonPath('code', 'insufficient_balance')
        ->assertJsonPath('required_amount', 150);

    Http::assertNothingSent();
    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(149.0)
        ->and(WalletTransaction::query()->where('reference_type', 'traffic_fine_api_v2_request')->exists())->toBeFalse();
});

it('requires the same public query parameters as api v1', function (): void {
    fakeSuccessfulTrafficFineV2Response();
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&type=1')
        ->assertUnprocessable();

    Http::assertNothingSent();
    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(500.0)
        ->and(WalletTransaction::query()->where('reference_type', 'traffic_fine_api_v2_request')->exists())->toBeFalse();
});

it('does not charge when xephatnguoi v2 fails', function (): void {
    Http::fake([
        'https://api.xephatnguoi.com/v2/search*' => Http::response(['status' => 'error'], 503),
    ]);
    $account = trafficFineV2Account();

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertServiceUnavailable()
        ->assertJsonPath('status', 'provider_error');

    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(500.0)
        ->and(WalletTransaction::query()->where('reference_type', 'traffic_fine_api_v2_request')->exists())->toBeFalse()
        ->and(ApiLog::query()->where('billing_status', 'charged')->exists())->toBeFalse();
});

it('lets admin configure the v2 price used by subsequent requests', function (): void {
    fakeSuccessfulTrafficFineV2Response();
    $account = trafficFineV2Account();
    $admin = User::factory()->create(['role' => 'admin']);

    Sanctum::actingAs($admin);
    $this->getJson('/api/admin-api/traffic-fines/billing')
        ->assertOk()
        ->assertJsonPath('data.api_v2_request_price', 150)
        ->assertJsonPath('data.api_v2_request_cost', 90);

    $this->putJson('/api/admin-api/traffic-fines/billing', [
        'api_request_price' => 20,
        'api_v2_request_price' => 175,
        'api_request_cost' => 7,
        'api_v2_request_cost' => 100,
        'api_v1_description' => 'API tiêu chuẩn cho hệ thống hiện tại.',
        'api_v2_description' => 'API nâng cao dành cho kết nối mới.',
    ])
        ->assertOk()
        ->assertJsonPath('data.api_request_price', 20)
        ->assertJsonPath('data.api_v2_request_price', 175)
        ->assertJsonPath('data.api_request_cost', 7)
        ->assertJsonPath('data.api_v2_request_cost', 100)
        ->assertJsonPath('data.api_v1_description', 'API tiêu chuẩn cho hệ thống hiện tại.')
        ->assertJsonPath('data.api_v2_description', 'API nâng cao dành cho kết nối mới.');

    Sanctum::actingAs($account['user']);
    $dashboard = $this->getJson('/api/client/traffic-fines/dashboard')
        ->assertOk()
        ->assertJsonPath('data.api_v1_description', 'API tiêu chuẩn cho hệ thống hiện tại.')
        ->assertJsonPath('data.api_v2_description', 'API nâng cao dành cho kết nối mới.');

    expect(mb_strtolower(json_encode($dashboard->json(), JSON_THROW_ON_ERROR)))
        ->not->toContain('xephatnguoi')
        ->not->toContain('api.xephatnguoi.com')
        ->not->toContain('v2-provider-token');

    $this->withHeaders($account['headers'])
        ->getJson('/api/v2/lookup?plate=30K12345&vehicle_type=car')
        ->assertOk();

    expect((float) $account['user']->wallet()->firstOrFail()->balance)->toBe(325.0)
        ->and((float) ApiLog::query()->where('endpoint', 'api/v2/lookup')->sole()->unit_price)->toBe(175.0)
        ->and((float) ApiLog::query()->where('endpoint', 'api/v2/lookup')->sole()->provider_cost)->toBe(100.0)
        ->and((float) WalletTransaction::query()->where('reference_type', 'traffic_fine_api_v2_request')->sole()->amount)->toBe(175.0);
});
