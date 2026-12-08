<?php

namespace App\Features\TrafficFine\Services;

use App\Exceptions\ApiException;
use App\Features\Client\Wallet\Services\WalletService;
use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\SettingStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApiLookupBillingService
{
    public const PRICE_SETTING_KEY = 'traffic_fine_api_request_price';

    public const V2_PRICE_SETTING_KEY = 'traffic_fine_api_v2_request_price';

    public const COST_SETTING_KEY = 'traffic_fine_api_request_cost';

    public const V2_COST_SETTING_KEY = 'traffic_fine_api_v2_request_cost';

    public const ATTRIBUTE_UNIT_PRICE = 'api_billing_unit_price';

    public const ATTRIBUTE_CHARGED_AMOUNT = 'api_billing_charged_amount';

    public const ATTRIBUTE_PROVIDER_COST = 'api_billing_provider_cost';

    public const ATTRIBUTE_STATUS = 'api_billing_status';

    public const ATTRIBUTE_TRANSACTION_ID = 'api_billing_transaction_id';

    public const ATTRIBUTE_LOG_ID = 'api_billing_log_id';

    public function __construct(
        private readonly SettingStore $settingStore,
        private readonly WalletService $walletService,
        private readonly TrafficFineProviderSettingsService $providerSettings,
    ) {}

    public function pricePerRequest(): int
    {
        $defaultPrice = max(1, (int) config('traffic-fines.billing.api_request_price', 20));

        return $this->configuredPrice(self::PRICE_SETTING_KEY, $defaultPrice);
    }

    public function v2PricePerRequest(): int
    {
        $defaultPrice = max(1, (int) config('traffic-fines.billing.api_v2_request_price', 150));

        return $this->configuredPrice(self::V2_PRICE_SETTING_KEY, $defaultPrice);
    }

    public function costPerRequest(): int
    {
        $defaultCost = max(0, (int) config('traffic-fines.billing.api_request_cost', 0));

        return $this->configuredCost(self::COST_SETTING_KEY, $defaultCost);
    }

    public function v2CostPerRequest(): int
    {
        $defaultCost = max(0, (int) config('traffic-fines.billing.api_v2_request_cost', 0));

        return $this->configuredCost(self::V2_COST_SETTING_KEY, $defaultCost);
    }

    private function configuredPrice(string $settingKey, int $defaultPrice): int
    {
        $configuredPrice = filter_var(
            $this->settingStore->getString($settingKey, (string) $defaultPrice),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 1_000_000]],
        );

        return $configuredPrice === false ? $defaultPrice : $configuredPrice;
    }

    private function configuredCost(string $settingKey, int $defaultCost): int
    {
        $configuredCost = filter_var(
            $this->settingStore->getString($settingKey, (string) $defaultCost),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 1_000_000]],
        );

        return $configuredCost === false ? $defaultCost : $configuredCost;
    }

    public function ensureSufficientBalance(Request $request, User $user, ?int $price = null): void
    {
        $price ??= $this->pricePerRequest();
        $wallet = $this->walletService->getWallet($user);

        $this->setAttribute($request, self::ATTRIBUTE_UNIT_PRICE, $price);
        $this->setAttribute($request, self::ATTRIBUTE_CHARGED_AMOUNT, 0);
        $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'not_charged');

        if ((float) $wallet->balance < $price) {
            $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'insufficient_balance');

            throw new ApiException('Số dư ví không đủ để thực hiện tra cứu API.', 402, [
                'code' => 'insufficient_balance',
                'required_amount' => $price,
                'balance' => (string) $wallet->balance,
            ]);
        }
    }

    public function charge(Request $request, User $user, ApiKey $apiKey): void
    {
        $price = (int) $request->attributes->get(self::ATTRIBUTE_UNIT_PRICE, $this->pricePerRequest());
        $isV2 = $request->routeIs('v2.traffic-fines.lookup');
        $providerVersion = $isV2 ? $this->providerSettings->effectiveV2ApiVersion() : $this->providerSettings->routing()['v1']['api_version'];
        $cost = $providerVersion === 'v2' ? $this->v2CostPerRequest() : $this->costPerRequest();
        $referenceType = $isV2 ? 'traffic_fine_api_v2_request' : 'traffic_fine_api_request';
        $descriptionVersion = $isV2 ? ' API v2' : ' API';

        try {
            [$transaction, $apiLog] = DB::transaction(function () use ($request, $user, $apiKey, $price, $cost, $referenceType, $descriptionVersion): array {
                $transaction = $this->walletService->debitWithTransaction(
                    user: $user,
                    amount: $price,
                    referenceType: $referenceType,
                    referenceId: $apiKey->id,
                    description: sprintf(
                        'Phí tra cứu%s biển số %s',
                        $descriptionVersion,
                        mb_strtoupper($request->string('plate')->toString()),
                    ),
                );

                $apiLog = ApiLog::query()->create([
                    'user_id' => $user->id,
                    'api_key_id' => $apiKey->id,
                    'wallet_transaction_id' => $transaction->id,
                    'endpoint' => $request->path(),
                    'method' => $request->method(),
                    'ip' => $request->ip(),
                    'request_data' => [
                        'query' => [
                            'plate' => $request->string('plate')->toString(),
                            'vehicle_type' => $request->string('vehicle_type')->toString(),
                        ],
                        'body' => [],
                        'route' => [],
                    ],
                    'service_response_data' => $request->attributes->get('service_response_data'),
                    'response_data' => null,
                    'status_code' => 200,
                    'response_time_ms' => 0,
                    'unit_price' => $price,
                    'charged_amount' => $price,
                    'provider_cost' => $cost,
                    'billing_status' => 'charged',
                    'created_at' => now(),
                ]);

                return [$transaction, $apiLog];
            });
        } catch (ApiException) {
            $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'insufficient_balance');

            throw new ApiException('Số dư ví không đủ để thực hiện tra cứu API.', 402, [
                'code' => 'insufficient_balance',
                'required_amount' => $price,
            ]);
        }

        $this->setAttribute($request, self::ATTRIBUTE_TRANSACTION_ID, $transaction->id);
        $this->setAttribute($request, self::ATTRIBUTE_LOG_ID, $apiLog->id);
        $this->setAttribute($request, self::ATTRIBUTE_CHARGED_AMOUNT, $price);
        $this->setAttribute($request, self::ATTRIBUTE_PROVIDER_COST, $cost);
        $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'charged');
    }

    public function chargeWeb(Request $request, User $user, string $apiVersion): WalletTransaction
    {
        $defaultPrice = $apiVersion === 'v2' ? $this->v2PricePerRequest() : $this->pricePerRequest();
        $price = (int) $request->attributes->get(self::ATTRIBUTE_UNIT_PRICE, $defaultPrice);

        try {
            $transaction = $this->walletService->debitWithTransaction(
                user: $user,
                amount: $price,
                referenceType: "traffic_fine_web_{$apiVersion}_request",
                referenceId: $user->id,
                description: sprintf(
                    'Phí tra cứu nâng cao biển số %s',
                    mb_strtoupper($request->string('plate')->toString()),
                ),
            );
        } catch (ApiException) {
            $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'insufficient_balance');

            throw new ApiException('Số dư ví không đủ để thực hiện tra cứu nâng cao.', 402, [
                'code' => 'insufficient_balance',
                'required_amount' => $price,
            ]);
        }

        $this->setAttribute($request, self::ATTRIBUTE_TRANSACTION_ID, $transaction->id);
        $this->setAttribute($request, self::ATTRIBUTE_CHARGED_AMOUNT, $price);
        $this->setAttribute($request, self::ATTRIBUTE_STATUS, 'charged');

        return $transaction;
    }

    private function setAttribute(Request $request, string $key, mixed $value): void
    {
        $request->attributes->set($key, $value);

        $baseRequest = app('request');
        if ($baseRequest instanceof Request && $baseRequest !== $request) {
            $baseRequest->attributes->set($key, $value);
        }
    }
}
