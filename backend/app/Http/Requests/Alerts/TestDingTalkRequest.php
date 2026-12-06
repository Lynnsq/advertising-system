<?php

declare(strict_types=1);

namespace App\Http\Requests\Alerts;

use App\Domain\Automation\DingTalkNotifier;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TestDingTalkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (is_string($this->input('delivery_mode'))) {
            $trimmed = trim((string) $this->input('delivery_mode'));
            $normalized['delivery_mode'] = $trimmed === '' ? null : $trimmed;
        }

        foreach (['webhook_url', 'webhook_secret', 'title', 'message'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim((string) $this->input($field));
                $normalized[$field] = $trimmed === '' ? null : $trimmed;
            }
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

        return [
            'alert_rule_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('alert_rules', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'delivery_mode' => ['sometimes', 'nullable', 'string', 'in:mock,real'],
            'webhook_url' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:512'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $url = $this->input('webhook_url');
                if (! is_string($url) || trim($url) === '') {
                    return;
                }

                if (app(DingTalkNotifier::class)->isMaskedValue($url)) {
                    return;
                }

                if (filter_var($url, FILTER_VALIDATE_URL) === false || ! preg_match('/^https?:\/\//i', $url)) {
                    $validator->errors()->add('webhook_url', 'webhook_url must be a valid HTTP or HTTPS URL.');
                }
            },
        ];
    }
}
