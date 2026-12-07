<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

class AnalyticsDrilldownRequest extends AnalyticsFilterRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $normalized = [];

        foreach (['level', 'sort_by', 'sort_dir'] as $lowerField) {
            if ($this->has($lowerField)) {
                $raw = $this->input($lowerField);
                if (is_string($raw)) {
                    $trimmed = strtolower(trim($raw));
                    $normalized[$lowerField] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        foreach (['keyword', 'page', 'per_page'] as $trimField) {
            if ($this->has($trimField)) {
                $raw = $this->input($trimField);
                if (is_string($raw)) {
                    $trimmed = trim($raw);
                    $normalized[$trimField] = $trimmed === '' ? null : $trimmed;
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
        return [
            ...parent::rules(),
            'level' => ['sometimes', 'nullable', 'string', 'in:platform,marketplace,store,account_type,account,brand,product_line,owner,campaign,ad_group,keyword,dss_line_item'],
            'sort_by' => ['sometimes', 'nullable', 'string', 'in:impressions,clicks,orders,units,spend,advertised_sales,other_sales,sales,roas,acos,tacos,ctr,cpc,cpm,cvr,spend_share,sales_share,label,code'],
            'sort_dir' => ['sometimes', 'nullable', 'string', 'in:asc,desc'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
