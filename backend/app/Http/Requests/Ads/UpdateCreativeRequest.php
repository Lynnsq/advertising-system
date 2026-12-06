<?php

declare(strict_types=1);

namespace App\Http\Requests\Ads;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCreativeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'headline', 'brand_name', 'logo_url', 'media_url', 'click_url', 'creative_type'] as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $val = $this->input($field);
            if (is_string($val)) {
                $trimmed = trim($val);
                if ($field === 'creative_type') {
                    $trimmed = strtolower($trimmed);
                }
                $this->merge([$field => $trimmed === '' ? null : $trimmed]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId() ?? 0;

        return [
            'ad_account_id' => [
                'sometimes',
                'integer',
                Rule::exists('ad_accounts', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'campaign_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('ad_campaigns', 'id')->where(
                    static fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->whereNull('deleted_at'),
                ),
            ],
            'creative_type' => ['sometimes', 'string', 'in:sb_banner,sv_video,dss_display'],
            'name' => ['sometimes', 'string', 'max:180'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'media_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'click_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'media_meta' => ['sometimes', 'nullable', 'array'],
            'media_meta.width' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'media_meta.height' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'media_meta.aspect_ratio' => ['sometimes', 'nullable', 'string', 'max:32'],
            'media_meta.duration_sec' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'media_meta.file_size_kb' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'media_meta.file_size_mb' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'media_meta.mime_type' => ['sometimes', 'nullable', 'string', 'max:120'],
            'media_meta.format' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
