<?php

use App\Features\TrafficFine\Enums\VehicleType;
use App\Features\TrafficFine\Exceptions\TrafficFineConfigurationException;
use App\Features\TrafficFine\Services\Source\TrafficFineSourceRegistry;
use App\Features\TrafficFine\Services\TrafficFineLookupService;
use App\Features\TrafficFine\Services\TrafficFineProviderSettingsService;
use App\Features\TrafficFine\Services\TrafficFineV2LookupService;
use App\Models\TrafficFineLookupLog;
use App\Models\TrafficFineProvider;
use App\Models\TrafficFineResult;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'traffic-fines.default_source' => 'xephatnguoi',
        'traffic-fines.sources.xephatnguoi.url' => 'https://api.xephatnguoi.com/v1/search',
        'traffic-fines.sources.xephatnguoi.token' => 'xp-private-token',
        'traffic-fines.sources.traloixe.token' => 'tl-private-token',
        'traffic-fines.cache.store' => 'array',
    ]);
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    Http::preventStrayRequests();
});

function independentRoutingPayload(): array
{
    return ['v1' => ['provider' => 'xephatnguoi', 'api_version' => 'v1'], 'v2' => ['provider' => 'traloixe', 'api_version' => 'v2']];
}

it('saves separate routing and actually calls each provider with its own credentials', function (): void {
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', independentRoutingPayload())
        ->assertOk()->assertJsonPath('data.routing.v2.provider', 'traloixe');
    Http::fake(['*' => Http::response(['status' => 'success', 'plate' => '30K12345', 'total' => 0, 'data' => []])]);

    app(TrafficFineLookupService::class)->lookup('30K12345', 'car');
    app(TrafficFineV2LookupService::class)->lookup('30K12345', 'car');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.xephatnguoi.com/v1/search') && $request->hasHeader('Authorization', 'Bearer xp-private-token'));
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://traloixe.vn/api/v2/search') && $request->hasHeader('Authorization', 'Bearer tl-private-token'));
    expect(TrafficFineResult::query()->pluck('provider')->all())->toBe(['xephatnguoi', 'traloixe_v2']);
});

it('can assign Search v2 to system v1 and Search v1 to system v2', function (): void {
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', [
        'v1' => ['provider' => 'traloixe', 'api_version' => 'v2'],
        'v2' => ['provider' => 'xephatnguoi', 'api_version' => 'v1'],
    ])->assertOk();
    Http::fake(['*' => Http::response(['status' => 'success', 'plate' => '30K12345', 'total' => 0, 'data' => []])]);
    $registry = app(TrafficFineSourceRegistry::class);
    expect($registry->resolve()->name())->toBe('traloixe_v2')
        ->and($registry->resolveForVersion('v2')->name())->toBe('xephatnguoi');
    $registry->resolve()->lookup('30K12345', VehicleType::Car);
    $registry->resolveForVersion('v2')->lookup('30K12345', VehicleType::Car);
    Http::assertSentCount(2);
});

it('returns capability metadata and assignment badges without credentials', function (): void {
    app(TrafficFineProviderSettingsService::class)->updateRouting(independentRoutingPayload());
    $this->getJson('/api/admin-api/traffic-fines/provider')->assertOk()
        ->assertJsonPath('data.routing.v1.provider', 'xephatnguoi')
        ->assertJsonPath('data.routing.v2.provider', 'traloixe')
        ->assertJsonPath('data.providers.0.assigned_versions', ['v1'])
        ->assertJsonPath('data.providers.1.assigned_versions', ['v2'])
        ->assertJsonPath('data.driver_options.1.url', 'https://traloixe.vn/api/v1/search')
        ->assertDontSee('xp-private-token')->assertDontSee('tl-private-token');
});

it('rejects missing and unconfigured providers without partially saving routes', function (string $provider): void {
    config(['traffic-fines.sources.traloixe.token' => '']);
    $payload = independentRoutingPayload();
    $payload['v2']['provider'] = $provider;
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', $payload)->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['v2.provider']]);
    expect(app(TrafficFineProviderSettingsService::class)->routing()['v2']['provider'])->toBe('xephatnguoi');
})->with(['missing', 'traloixe']);

it('rejects unsupported endpoint versions and invalid routing structure', function (): void {
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', [
        'v1' => ['provider' => 'traloixe', 'api_version' => 'v3'],
    ])->assertUnprocessable()->assertJsonStructure(['errors' => ['v1.api_version', 'v2']]);
});

it('allows explicitly unassigning one API without affecting the other', function (): void {
    $payload = independentRoutingPayload();
    $payload['v1']['provider'] = null;
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', $payload)->assertOk();
    $registry = app(TrafficFineSourceRegistry::class);
    expect(fn () => $registry->resolve())->toThrow(TrafficFineConfigurationException::class)
        ->and($registry->resolveForVersion('v2')->name())->toBe('traloixe_v2');

    $this->postJson('/api/lookup', ['plate' => '30K12345', 'vehicle_type' => 'car'])
        ->assertServiceUnavailable()->assertJsonPath('status', 'provider_error');
    Http::assertNothingSent();
});

it('uses managed XePhatNguoi credentials for v2 and its v1 fallback', function (): void {
    TrafficFineProvider::factory()->create(['name' => 'xp_backup', 'driver' => 'xephatnguoi', 'api_token' => 'managed-xp-token']);
    $payload = independentRoutingPayload();
    $payload['v2']['provider'] = 'xp_backup';
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', $payload)->assertOk();
    Http::fake([
        'https://api.xephatnguoi.com/v2/search*' => Http::response(['status' => 'error'], 503),
        'https://api.xephatnguoi.com/v1/search*' => Http::response(['status' => 'success', 'plate' => '30K12345', 'total' => 0, 'data' => []]),
    ]);
    $source = app(TrafficFineSourceRegistry::class)->resolveForVersion('v2');
    expect($source->name())->toBe('xp_backup_v2');
    $source->lookup('30K12345', VehicleType::Car);
    Http::assertSentCount(2);
    foreach (Http::recorded() as [$request]) {
        expect($request->hasHeader('Authorization', 'Bearer managed-xp-token'))->toBeTrue();
    }
});

it('protects assigned managed accounts from deletion', function (): void {
    TrafficFineProvider::factory()->create(['name' => 'protected', 'driver' => 'traloixe', 'api_url' => 'https://traloixe.vn/api/v1/search']);
    $payload = independentRoutingPayload();
    $payload['v2']['provider'] = 'protected';
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', $payload)->assertOk();
    $this->deleteJson('/api/admin-api/traffic-fines/provider/protected')->assertUnprocessable();
    expect(TrafficFineProvider::query()->where('name', 'protected')->exists())->toBeTrue();
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', independentRoutingPayload())->assertOk();
    $this->deleteJson('/api/admin-api/traffic-fines/provider/protected')->assertOk();
});

it('creates an account with the correct default endpoint when no URL is entered', function (): void {
    $this->postJson('/api/admin-api/traffic-fines/provider', [
        'label' => 'Traloixe phụ', 'code' => 'tl_secondary', 'driver' => 'traloixe', 'enabled' => false,
        'token' => 'secret', 'timeout' => 10, 'connect_timeout' => 3, 'retry_times' => 1, 'retry_sleep_ms' => 200,
    ])->assertCreated()->assertJsonPath('data.assigned_versions', []);
    expect(TrafficFineProvider::query()->where('name', 'tl_secondary')->sole()->api_url)->toBe('https://traloixe.vn/api/v1/search');
});

it('reports today metrics per account excluding cache hits and older requests', function (): void {
    $this->travelTo(now()->startOfDay()->addHours(12));
    $base = ['source' => 'provider', 'provider' => 'traloixe', 'created_at' => now(), 'cache_hit' => false, 'provider_latency_ms' => 100];
    TrafficFineLookupLog::factory()->create([...$base, 'status' => 'success']);
    TrafficFineLookupLog::factory()->create([...$base, 'provider' => 'traloixe_v2', 'status' => 'provider_error', 'provider_latency_ms' => 300]);
    TrafficFineLookupLog::factory()->create([...$base, 'source' => 'redis', 'cache_hit' => true, 'status' => 'success']);
    TrafficFineLookupLog::factory()->create([...$base, 'source' => 'negative_cache', 'status' => 'provider_error']);
    TrafficFineLookupLog::factory()->create([...$base, 'created_at' => now()->subDay(), 'status' => 'success']);
    $this->getJson('/api/admin-api/traffic-fines/provider')->assertOk()
        ->assertJsonPath('data.operations.summary.requests', 2)
        ->assertJsonPath('data.operations.summary.errors', 1)
        ->assertJsonPath('data.operations.summary.success_rate', 50)
        ->assertJsonPath('data.operations.providers.traloixe.latency_ms', 200)
        ->assertJsonPath('data.operations.providers.xephatnguoi.success_rate', null)
        ->assertJsonPath('data.providers.1.last_error', now()->toISOString());
});

it('forbids non admins from changing routing', function (): void {
    Sanctum::actingAs(User::factory()->create(['role' => 'user']));
    $this->putJson('/api/admin-api/traffic-fines/provider-routing', independentRoutingPayload())->assertForbidden();
});
