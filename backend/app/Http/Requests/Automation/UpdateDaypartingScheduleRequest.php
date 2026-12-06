<?php

declare(strict_types=1);

namespace App\Http\Requests\Automation;

use App\Domain\Automation\DaypartingService;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UpdateDaypartingScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('name'))) {
            $trimmed = trim((string) $this->input('name'));
            $normalized['name'] = $trimmed === '' ? null : $trimmed;
        }

        if (is_string($this->input('timezone'))) {
            $normalized['timezone'] = trim((string) $this->input('timezone'));
        }

        if (is_string($this->input('mode'))) {
            $normalized['mode'] = trim((string) $this->input('mode'));
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;
        $supportedTimezones = app(DaypartingService::class)->supportedTimezones();

        return [
            'ad_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'campaign_id' => [
                'sometimes',
                'integer',
                Rule::exists('ad_campaigns', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'timezone' => ['sometimes', 'string', Rule::in($supportedTimezones)],
            'mode' => ['sometimes', 'string', Rule::in(DaypartingService::SUPPORTED_MODES)],
            'hourly_matrix' => ['sometimes', 'array'],
            'base_daily_budget' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->has('hourly_matrix')) {
                    return;
                }

                $matrix = $this->input('hourly_matrix');
                if (! is_array($matrix)) {
                    return;
                }

                try {
                    app(DaypartingService::class)->normalizeHourlyMatrix($matrix);
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $key => $messages) {
                        foreach ($messages as $message) {
                            $validator->errors()->add($key, $message);
                        }
                    }
                }
            },
        ];
    }
}
