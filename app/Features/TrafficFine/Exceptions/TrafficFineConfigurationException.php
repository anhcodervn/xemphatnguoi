<?php

namespace App\Features\TrafficFine\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrafficFineConfigurationException extends TrafficFineProviderException
{
    public function render(Request $request): JsonResponse|false
    {
        if (! $request->expectsJson()) {
            return false;
        }

        return response()->json([
            'success' => false,
            'status' => 'provider_error',
            'message' => $this->getMessage(),
        ], 503);
    }
}
