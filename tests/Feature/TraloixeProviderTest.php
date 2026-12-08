<?php

use App\Features\TrafficFine\Enums\VehicleType;
use App\Features\TrafficFine\Exceptions\TrafficFineConfigurationException;
use App\Features\TrafficFine\Exceptions\TrafficFineProviderException;
use App\Features\TrafficFine\Services\Source\TrafficFineSourceRegistry;
use App\Features\TrafficFine\Services\Source\Traloixe\TraloixeSource;
use App\Features\TrafficFine\Services\Source\Traloixe\TraloixeV2Source;
use App\Features\TrafficFine\Services\TrafficFineV2LookupService;
use App\Models\Setting;
use App\Models\TrafficFineProvider;
use App\Models\TrafficFineResult;
use App\Models\User;
use App\Support\SettingStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'traffic-fines.default_source' => 'traloixe',
        'traffic-fines.sources.traloixe.token' => 'traloixe-private-token',
        'traffic-fines.sources.traloixe.retry_times' => 1,
        'traffic-fines.cache.store' => 'array',
    ]);
    Http::preventStrayRequests();
});

function traloixePayload(array $overrides = []): array
{
    return array_replace([
        'status' => 'success', 'plate' => '30K12345', 'type' => 1,
        'source' => 'v1', 'data' => [], 'total' => 0,
        'timestamp' => '2026-11-28 01:08:15',
    ], $overrides);
}

it('registers Traloixe and sends bearer credentials and vehicle types', function (VehicleType $type, int $code): void {
    Http::fake(['https://traloixe.vn/api/v1/search*' => Http::response(traloixePayload())]);
    $source = app(TrafficFineSourceRegistry::class)->resolve();
    $result = $source->lookup('30K12345', $type);

    expect($source)->toBeInstanceOf(TraloixeSource::class)
        ->and($result->status)->toBe('no_violation')
        ->and($result->vehicleType)->toBe($type->value);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer traloixe-private-token')
        && $request['plate'] === '30K12345' && $request['type'] === $code);
})->with([
    [VehicleType::Car, 1], [VehicleType::Motorbike, 2], [VehicleType::ElectricMotorbike, 3],
]);

it('maps Traloixe violations to the existing result format', function (): void {
    Http::fake(['https://traloixe.vn/api/v1/search*' => Http::response(traloixePayload([
        'total' => 1,
        'data' => [[
            'bien_so' => '30K12345', 'mau_bien' => 'Trắng', 'thoi_gian' => '2026-11-28 01:08:15',
            'dia_diem' => 'Hà Nội', 'hanh_vi' => 'Vượt đèn đỏ', 'trang_thai' => 'Chưa xử lý',
            'don_vi_phat_hien' => 'CSGT', 'noi_giai_quyet' => 'Đội CSGT', 'dia_chi_giai_quyet' => 'Hà Nội',
        ]],
    ]))]);
    $result = app(TraloixeSource::class)->lookup('30K12345', VehicleType::Car);

    expect($result->status)->toBe('success')->and($result->violationCount)->toBe(1)
        ->and($result->violations[0]['behavior'])->toBe('Vượt đèn đỏ')
        ->and($result->violations[0]['resolution_agency'])->toBe('Đội CSGT');
});

it('uses Traloixe v2 through the lookup service and caches it separately', function (): void {
    Http::fake(['https://traloixe.vn/api/v2/search*' => Http::response(traloixePayload())]);
    $service = app(TrafficFineV2LookupService::class);
    $service->lookup('30K12345', 'car');
    $service->lookup('30K12345', 'car');

    Http::assertSentCount(1);
    expect(TrafficFineResult::query()->sole()->provider)->toBe('traloixe_v2');
});

it('uses Traloixe v1 when configured for v2 lookups', function (): void {
    app(SettingStore::class)->putString('traffic_fine_v2_provider_api_version', 'v1');
    Http::fake(['https://traloixe.vn/api/v1/search*' => Http::response(traloixePayload())]);
    app(TrafficFineV2LookupService::class)->lookup('30K12345', 'car');
    Http::assertSentCount(1);
});

it('falls back to Traloixe v1 on v2 failure', function (): void {
    Http::fake([
        'https://traloixe.vn/api/v2/search*' => Http::response(['status' => 'error'], 503),
        'https://traloixe.vn/api/v1/search*' => Http::response(traloixePayload()),
    ]);
    expect(app(TraloixeV2Source::class)->lookup('30K12345', VehicleType::Car)->violationCount)->toBe(0);
    Http::assertSentCount(2);
});

it('rejects provider errors and malformed responses', function (int $status, mixed $body): void {
    Http::fake(['https://traloixe.vn/api/v1/search*' => Http::response($body, $status)]);
    expect(fn () => app(TraloixeSource::class)->lookup('30K12345', VehicleType::Car))
        ->toThrow(TrafficFineProviderException::class);
})->with([
    'invalid key' => [401, ['status' => 'error']],
    'insufficient balance' => [402, ['status' => 'error']],
    'unavailable' => [503, ['status' => 'error']],
    'invalid json' => [200, 'invalid'],
    'payload error' => [200, ['status' => 'error']],
    'wrong plate' => [200, traloixePayload(['plate' => '30K99999'])],
    'invalid data' => [200, traloixePayload(['data' => null])],
]);

it('rejects unsafe URLs and missing credentials before sending requests', function (string $url, string $token): void {
    config(['traffic-fines.sources.traloixe.url' => $url, 'traffic-fines.sources.traloixe.token' => $token]);
    expect(fn () => app(TraloixeSource::class)->lookup('30K12345', VehicleType::Car))
        ->toThrow(TrafficFineConfigurationException::class);
    Http::assertNothingSent();
})->with([
    ['https://untrusted.example/api/v1/search', 'token'],
    ['http://traloixe.vn/api/v1/search', 'token'],
    ['https://traloixe.vn/api/v1/search?type=99', 'token'],
    ['https://traloixe.vn/api/v1/search', ''],
]);

it('lists Traloixe and reads its balance without exposing credentials', function (): void {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $this->getJson('/api/admin-api/traffic-fines/provider')->assertOk()
        ->assertJsonFragment(['name' => 'traloixe', 'driver' => 'traloixe', 'enabled' => true])
        ->assertDontSee('traloixe-private-token');
    Http::fake(['https://traloixe.vn/api/v1/balance' => Http::response([
        'status' => 'success', 'api_balance' => 0,
        'api_key' => 'traloixe-private-token', 'email' => 'private@example.test',
    ])]);
    $this->getJson('/api/admin-api/traffic-fines/provider/traloixe/balance?refresh=1')->assertOk()
        ->assertJsonPath('data.balance', '0')->assertJsonPath('data.currency', 'VND')
        ->assertDontSee('traloixe-private-token')->assertDontSee('private@example.test');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer traloixe-private-token'));
});

it('supports managed Traloixe providers in the v2 lookup service', function (): void {
    TrafficFineProvider::factory()->create([
        'name' => 'traloixe_backup', 'driver' => 'traloixe',
        'api_url' => 'https://traloixe.vn/api/v1/search', 'api_token' => 'managed-token',
    ]);
    config(['traffic-fines.default_source' => 'traloixe_backup']);
    Http::fake(['https://traloixe.vn/api/v2/search*' => Http::response(traloixePayload())]);
    app(TrafficFineV2LookupService::class)->lookup('30K12345', 'car');

    expect(TrafficFineResult::query()->sole()->provider)->toBe('traloixe_backup_v2');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer managed-token'));
});

it('saves Traloixe credentials encrypted and activates it from the admin API', function (): void {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $this->patchJson('/api/admin-api/traffic-fines/provider/traloixe', [
        'enabled' => true, 'url' => 'https://traloixe.vn/api/v1/search', 'token' => 'updated-secret',
        'timeout' => 10, 'connect_timeout' => 3, 'retry_times' => 1, 'retry_sleep_ms' => 200,
    ])->assertOk()->assertJsonPath('data.active_provider', 'traloixe')->assertDontSee('updated-secret');

    expect(Setting::query()->where('key', 'traffic_fine_provider_traloixe_token')->value('value'))
        ->not->toContain('updated-secret');
    Http::fake(['https://traloixe.vn/api/v1/search*' => Http::response(traloixePayload())]);
    app(TrafficFineSourceRegistry::class)->resolve()->lookup('30K12345', VehicleType::Car);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer updated-secret'));
});

it('reports connection failures and failures from both search versions', function (bool $connectionFailure): void {
    Http::fake(['https://traloixe.vn/*' => $connectionFailure
        ? Http::failedConnection()
        : Http::response(['status' => 'error'], 503)]);

    expect(fn () => app(TraloixeV2Source::class)->lookup('30K12345', VehicleType::Car))
        ->toThrow(TrafficFineProviderException::class);
    Http::assertSentCount(2);
})->with([true, false]);
