<?php

namespace App\Features\TrafficFine\Services;

use App\Models\TrafficFineLookupLog;
use Illuminate\Support\Collection;

class TrafficFineProviderOverviewService
{
    /** @param list<string> $providers
     * @return array<string, mixed>
     */
    public function today(array $providers): array
    {
        $rows = TrafficFineLookupLog::query()
            ->whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()])
            ->where('source', 'provider')
            ->select('provider')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw("SUM(CASE WHEN status = 'provider_error' THEN 1 ELSE 0 END) as errors")
            ->selectRaw('SUM(provider_latency_ms) as latency_total')
            ->selectRaw('COUNT(provider_latency_ms) as latency_count')
            ->groupBy('provider')
            ->get();

        $summarize = static function (Collection $items): array {
            $requests = (int) $items->sum('requests');
            $errors = (int) $items->sum('errors');
            $latencyCount = (int) $items->sum('latency_count');

            return [
                'requests' => $requests,
                'errors' => $errors,
                'success_rate' => $requests > 0 ? round(($requests - $errors) / $requests * 100, 1) : null,
                'latency_ms' => $latencyCount > 0 ? (int) round($items->sum('latency_total') / $latencyCount) : null,
            ];
        };

        return [
            'from' => now()->startOfDay()->toISOString(),
            'to' => now()->toISOString(),
            'summary' => $summarize($rows),
            'providers' => collect($providers)->mapWithKeys(fn (string $provider): array => [
                $provider => $summarize($rows->whereIn('provider', [$provider, $provider.'_v2'])),
            ])->all(),
        ];
    }
}
