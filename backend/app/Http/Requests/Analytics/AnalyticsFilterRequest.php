<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

use App\Domain\Ads\AdRequestContext;
use App\Domain\Analytics\AnalyticsFilterCriteria;
use Illuminate\Foundation\Http\FormRequest;

class AnalyticsFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach ([
            'date_from',
            'date_to',
            'platform_id',
            'store_id',
            'ad_account_id',
            'account_id',
            'brand',
            'product_line',
            'owner_user_id',
            'campaign_id',
            'ad_group_id',
        ] as $field) {
            if ($this->has($field)) {
                $raw = $this->input($field);
                if (is_string($raw)) {
                    $trimmed = trim($raw);
                    $normalized[$field] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        foreach ([
            'attribution_window',
            'window',
            'account_type',
            'seller_type',
            'campaign_type',
            'targeting_type',
        ] as $lowerField) {
            if ($this->has($lowerField)) {
                $raw = $this->input($lowerField);
                if (is_string($raw)) {
                    $trimmed = strtolower(trim($raw));
                    $normalized[$lowerField] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        foreach (['display_currency', 'marketplace'] as $upperField) {
            if ($this->has($upperField)) {
                $raw = $this->input($upperField);
                if (is_string($raw)) {
                    $trimmed = strtoupper(trim($raw));
                    $normalized[$upperField] = $trimmed === '' ? null : $trimmed;
                }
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
        $dateToRules = ['sometimes', 'nullable', 'date'];
        $rawFrom = $this->input('date_from');
        if (is_string($rawFrom) && trim($rawFrom) !== '') {
            $dateToRules[] = 'after_or_equal:date_from';
        }

        return [
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => $dateToRules,
            'attribution_window' => ['sometimes', 'nullable', 'string', 'in:3d,14d,30d'],
            'window' => ['sometimes', 'nullable', 'string', 'in:3d,14d,30d'],
            'display_currency' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'platform_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'marketplace' => ['sometimes', 'nullable', 'string', 'max:16'],
            'store_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'ad_account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'account_type' => ['sometimes', 'nullable', 'string', 'in:3p_seller,1p_supplier'],
            'seller_type' => ['sometimes', 'nullable', 'string', 'in:3p_seller,1p_supplier'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:128'],
            'product_line' => ['sometimes', 'nullable', 'string', 'max:128'],
            'owner_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'campaign_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'ad_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'campaign_type' => ['sometimes', 'nullable', 'string', 'in:sponsored_products,sponsored_brands,sponsored_videos,dss'],
            'targeting_type' => ['sometimes', 'nullable', 'string', 'in:auto,manual,audience'],
        ];
    }

    public function toCriteria(AdRequestContext $requestContext): AnalyticsFilterCriteria
    {
        $validated = $this->validated();

        $window = $validated['attribution_window']
            ?? $validated['window']
            ?? '14d';

        $accountId = $validated['ad_account_id'] ?? $validated['account_id'] ?? null;
        $accountType = $validated['account_type'] ?? $validated['seller_type'] ?? null;

        return new AnalyticsFilterCriteria(
            dateFrom: isset($validated['date_from']) && is_string($validated['date_from']) ? $validated['date_from'] : null,
            dateTo: isset($validated['date_to']) && is_string($validated['date_to']) ? $validated['date_to'] : null,
            attributionWindow: (string) $window,
            displayCurrency: $requestContext->resolveDisplayCurrency($this),
            platformId: isset($validated['platform_id']) ? (int) $validated['platform_id'] : null,
            marketplace: isset($validated['marketplace']) && is_string($validated['marketplace']) ? $validated['marketplace'] : null,
            storeId: isset($validated['store_id']) ? (int) $validated['store_id'] : null,
            adAccountId: $accountId !== null ? (int) $accountId : null,
            accountType: is_string($accountType) ? $accountType : null,
            brand: isset($validated['brand']) && is_string($validated['brand']) ? $validated['brand'] : null,
            productLine: isset($validated['product_line']) && is_string($validated['product_line']) ? $validated['product_line'] : null,
            ownerUserId: isset($validated['owner_user_id']) ? (int) $validated['owner_user_id'] : null,
            campaignId: isset($validated['campaign_id']) ? (int) $validated['campaign_id'] : null,
            adGroupId: isset($validated['ad_group_id']) ? (int) $validated['ad_group_id'] : null,
            campaignType: isset($validated['campaign_type']) && is_string($validated['campaign_type']) ? $validated['campaign_type'] : null,
            targetingType: isset($validated['targeting_type']) && is_string($validated['targeting_type']) ? $validated['targeting_type'] : null,
        );
    }
}
