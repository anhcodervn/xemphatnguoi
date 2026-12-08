<?php

namespace App\Features\TrafficFine\Requests;

use App\Exceptions\ApiException;
use App\Features\TrafficFine\Services\TrafficFineProviderSettingsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTrafficFineRoutingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'v1' => ['required', 'array:provider,api_version'],
            'v2' => ['required', 'array:provider,api_version'],
            'v1.provider' => ['present', 'nullable', 'string'],
            'v2.provider' => ['present', 'nullable', 'string'],
            'v1.api_version' => ['required', Rule::in(['v1', 'v2'])],
            'v2.api_version' => ['required', Rule::in(['v1', 'v2'])],
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $settings = app(TrafficFineProviderSettingsService::class);

            foreach (['v1', 'v2'] as $version) {
                $provider = $this->input("{$version}.provider");

                if ($provider === null || $provider === '') {
                    continue;
                }

                if (! is_string($provider) || ! $settings->exists($provider)) {
                    $validator->errors()->add("{$version}.provider", 'Nguồn dữ liệu không tồn tại.');

                    continue;
                }

                $configuration = $settings->adminConfiguration($provider);

                if ($configuration['status'] !== 'configured') {
                    $validator->errors()->add("{$version}.provider", 'Cần cấu hình API key và endpoint trước khi gán nguồn.');
                }

                if (! in_array($this->input("{$version}.api_version"), $configuration['supported_versions'], true)) {
                    $validator->errors()->add("{$version}.api_version", 'Nguồn chưa hỗ trợ phiên bản API này.');
                }
            }
        }];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ApiException($validator->errors()->first(), 422, ['errors' => $validator->errors()]);
    }
}
