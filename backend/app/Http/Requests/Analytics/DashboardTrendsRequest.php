<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

class DashboardTrendsRequest extends AnalyticsFilterRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $normalized = [];

        if ($this->has('granularity')) {
            $raw = $this->input('granularity');
            if (is_string($raw)) {
                $trimmed = strtolower(trim($raw));
                $normalized['granularity'] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($this->has('compare')) {
            $rawCompare = $this->input('compare');
            if (is_string($rawCompare)) {
                $lower = strtolower(trim($rawCompare));
                if ($lower === '') {
                    $normalized['compare'] = null;
                } elseif (in_array($lower, ['true', '1', 'yes'], true)) {
                    $normalized['compare'] = true;
                } elseif (in_array($lower, ['false', '0', 'no'], true)) {
                    $normalized['compare'] = false;
                }
            }
        }

        if ($this->has('event_types')) {
            $rawEventTypes = $this->input('event_types');
            if (is_string($rawEventTypes)) {
                $parts = array_values(array_filter(
                    array_map(static fn (string $v): string => trim($v), explode(',', $rawEventTypes)),
                    static fn (string $v): bool => $v !== '',
                ));
                $normalized['event_types'] = $parts;
            } elseif (is_array($rawEventTypes)) {
                $parts = array_values(array_filter(
                    array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $rawEventTypes),
                    static fn (string $v): bool => $v !== '',
                ));
                $normalized['event_types'] = $parts;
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
            'granularity' => ['sometimes', 'nullable', 'string', 'in:day,week,month'],
            'compare' => ['sometimes', 'nullable', 'boolean'],
            'event_types' => ['sometimes', 'nullable', 'array'],
            'event_types.*' => ['string', 'max:32'],
        ];
    }
}
