<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

class AnalyticsQuadrantRequest extends AnalyticsFilterRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $normalized = [];

        foreach (['entity_type', 'mode', 'x_metric', 'y_metric'] as $lowerField) {
            if ($this->has($lowerField)) {
                $raw = $this->input($lowerField);
                if (is_string($raw)) {
                    $trimmed = strtolower(trim($raw));
                    $normalized[$lowerField] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        foreach (['x_benchmark', 'y_benchmark', 'limit'] as $trimField) {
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
            'entity_type' => ['sometimes', 'nullable', 'string', 'in:campaign,ad_group,item,keyword,dss_line_item,account'],
            'mode' => ['sometimes', 'nullable', 'string', 'in:spend_roas,spend_acos,clicks_cvr'],
            'x_metric' => ['sometimes', 'nullable', 'string', 'in:impressions,clicks,orders,units,spend,advertised_sales,other_sales,sales,roas,acos,tacos,ctr,cpc,cpm,cvr'],
            'y_metric' => ['sometimes', 'nullable', 'string', 'in:impressions,clicks,orders,units,spend,advertised_sales,other_sales,sales,roas,acos,tacos,ctr,cpc,cpm,cvr'],
            'x_benchmark' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'y_benchmark' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
