<?php

declare(strict_types=1);

namespace App\Http\Requests\Automation;

use App\Domain\Automation\RuleEngineService;
use Cron\CronExpression;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAutomationRuleRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    public const array SUPPORTED_METRICS = [
        'spend',
        'sales',
        'roas',
        'acos',
        'cpc',
        'ctr',
        'cvr',
        'clicks',
        'impressions',
        'orders',
    ];

    /**
     * @var list<string>
     */
    public const array SUPPORTED_OPERATORS = [
        'gt',
        'gte',
        'lt',
        'lte',
        'eq',
        'neq',
        '>',
        '>=',
        '<',
        '<=',
        '==',
        '=',
        '!=',
    ];

    /**
     * @var list<string>
     */
    public const array SUPPORTED_ACTION_TYPES = [
        'adjust_bid_pct',
        'set_bid',
        'adjust_budget_pct',
        'set_budget',
        'pause',
        'enable',
        'add_negative_keyword',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if (is_string($this->input('name'))) {
            $merged['name'] = trim((string) $this->input('name'));
        }
        if (is_string($this->input('description'))) {
            $desc = trim((string) $this->input('description'));
            $merged['description'] = $desc === '' ? null : $desc;
        }
        if (is_string($this->input('entity_type'))) {
            $merged['entity_type'] = strtolower(trim((string) $this->input('entity_type')));
        }
        if (is_string($this->input('execution_mode'))) {
            $merged['execution_mode'] = strtolower(trim((string) $this->input('execution_mode')));
        }
        if (is_string($this->input('schedule_cron'))) {
            $merged['schedule_cron'] = trim((string) $this->input('schedule_cron'));
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'entity_type' => ['required', 'string', Rule::in(RuleEngineService::SUPPORTED_ENTITY_TYPES)],
            'scope_filter' => ['sometimes', 'nullable', 'array'],
            'conditions' => ['required', 'array'],
            'actions' => ['required', 'array', 'min:1'],
            'execution_mode' => ['required', 'string', Rule::in(['auto', 'approval', 'dry_run'])],
            'schedule_cron' => ['sometimes', 'nullable', 'string', 'max:64'],
            'cooldown_hours' => ['sometimes', 'integer', 'min:0', 'max:8760'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $cron = $this->input('schedule_cron');
                if (is_string($cron) && $cron !== '' && ! CronExpression::isValidExpression($cron)) {
                    $validator->errors()->add('schedule_cron', 'Invalid cron expression.');
                }

                $conditions = $this->input('conditions');
                if (is_array($conditions)) {
                    self::validateConditions($validator, $conditions);
                }

                $actions = $this->input('actions');
                $entityType = is_string($this->input('entity_type')) ? $this->input('entity_type') : '';
                if (is_array($actions)) {
                    self::validateActions($validator, $actions, $entityType);
                }
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    public static function validateConditions(Validator $validator, array $conditions): void
    {
        $logic = strtolower(trim((string) ($conditions['logic'] ?? $conditions['match'] ?? 'and')));
        if (! in_array($logic, ['and', 'or', 'all', 'any'], true)) {
            $validator->errors()->add('conditions.logic', 'Condition logic must be and/or.');
        }

        if (isset($conditions['lookback_days']) && (! is_numeric($conditions['lookback_days']) || (int) $conditions['lookback_days'] < 1 || (int) $conditions['lookback_days'] > 90)) {
            $validator->errors()->add('conditions.lookback_days', 'lookback_days must be between 1 and 90.');
        }

        if (isset($conditions['window_days']) && (! is_numeric($conditions['window_days']) || (int) $conditions['window_days'] < 1 || (int) $conditions['window_days'] > 90)) {
            $validator->errors()->add('conditions.window_days', 'window_days must be between 1 and 90.');
        }

        if (isset($conditions['attribution_window']) && ! in_array(strtolower(trim((string) $conditions['attribution_window'])), ['3d', '14d', '30d'], true)) {
            $validator->errors()->add('conditions.attribution_window', 'attribution_window must be 3d, 14d, or 30d.');
        }

        $rawItems = $conditions['items'] ?? $conditions['conditions'] ?? null;
        if (! is_array($rawItems) || $rawItems === []) {
            $validator->errors()->add('conditions.items', 'At least one condition item is required.');

            return;
        }

        foreach (array_values($rawItems) as $idx => $item) {
            if (! is_array($item)) {
                $validator->errors()->add("conditions.items.{$idx}", 'Condition item must be an object.');

                continue;
            }

            $metric = strtolower(trim((string) ($item['metric'] ?? '')));
            if (! in_array($metric, self::SUPPORTED_METRICS, true)) {
                $validator->errors()->add("conditions.items.{$idx}.metric", "Unsupported condition metric '{$metric}'.");
            }

            $operator = strtolower(trim((string) ($item['operator'] ?? '')));
            if (! in_array($operator, self::SUPPORTED_OPERATORS, true)) {
                $validator->errors()->add("conditions.items.{$idx}.operator", "Unsupported condition operator '{$operator}'.");
            }

            $val = $item['value'] ?? null;
            if ($val === null || $val === '' || ! is_numeric($val)) {
                $validator->errors()->add("conditions.items.{$idx}.value", 'Condition threshold value must be numeric.');
            }
        }
    }

    /**
     * @param  array<int|string, mixed>  $actions
     */
    public static function validateActions(Validator $validator, array $actions, string $entityType): void
    {
        if ($actions === []) {
            $validator->errors()->add('actions', 'At least one action is required.');

            return;
        }

        foreach (array_values($actions) as $idx => $action) {
            if (! is_array($action)) {
                $validator->errors()->add("actions.{$idx}", 'Action must be an object.');

                continue;
            }

            $type = strtolower(trim((string) ($action['type'] ?? '')));
            if (! in_array($type, self::SUPPORTED_ACTION_TYPES, true)) {
                $validator->errors()->add("actions.{$idx}.type", "Unsupported action type '{$type}'.");

                continue;
            }

            if (in_array($type, ['adjust_bid_pct', 'set_bid'], true)) {
                if ($entityType !== '' && ! in_array($entityType, ['ad_group', 'keyword', 'item'], true)) {
                    $validator->errors()->add("actions.{$idx}.type", "Action '{$type}' requires entity_type in [ad_group, keyword, item].");
                }
                if (! isset($action['value']) || ! is_numeric($action['value'])) {
                    $validator->errors()->add("actions.{$idx}.value", "Numeric value is required for '{$type}'.");
                } elseif ($type === 'set_bid' && bccomp((string) $action['value'], '0', 4) <= 0) {
                    $validator->errors()->add("actions.{$idx}.value", 'Bid value must be greater than 0.');
                }
            } elseif (in_array($type, ['adjust_budget_pct', 'set_budget'], true)) {
                if ($entityType !== '' && $entityType !== 'campaign') {
                    $validator->errors()->add("actions.{$idx}.type", "Action '{$type}' requires entity_type 'campaign'.");
                }
                if (! isset($action['value']) || ! is_numeric($action['value'])) {
                    $validator->errors()->add("actions.{$idx}.value", "Numeric value is required for '{$type}'.");
                } elseif ($type === 'set_budget' && bccomp((string) $action['value'], '0', 2) <= 0) {
                    $validator->errors()->add("actions.{$idx}.value", 'Budget value must be greater than 0.');
                }
            } elseif (in_array($type, ['pause', 'enable'], true)) {
                if ($entityType !== '' && ! in_array($entityType, ['campaign', 'ad_group', 'keyword', 'item'], true)) {
                    $validator->errors()->add("actions.{$idx}.type", "Action '{$type}' is not supported for entity_type '{$entityType}'.");
                }
            } elseif ($type === 'add_negative_keyword') {
                if ($entityType !== '' && $entityType !== 'search_term') {
                    $validator->errors()->add("actions.{$idx}.type", "Action 'add_negative_keyword' requires entity_type 'search_term'.");
                }
                if (isset($action['match_type']) && ! in_array(strtolower(trim((string) $action['match_type'])), ['negative_exact', 'negative_phrase'], true)) {
                    $validator->errors()->add("actions.{$idx}.match_type", 'Invalid negative keyword match_type.');
                }
                if (isset($action['level']) && ! in_array(strtolower(trim((string) $action['level'])), ['campaign', 'ad_group'], true)) {
                    $validator->errors()->add("actions.{$idx}.level", 'Negative keyword level must be campaign or ad_group.');
                }
            }

            if (isset($action['min_value']) && $action['min_value'] !== null && $action['min_value'] !== '' && ! is_numeric($action['min_value'])) {
                $validator->errors()->add("actions.{$idx}.min_value", 'min_value must be numeric.');
            }
            if (isset($action['max_value']) && $action['max_value'] !== null && $action['max_value'] !== '' && ! is_numeric($action['max_value'])) {
                $validator->errors()->add("actions.{$idx}.max_value", 'max_value must be numeric.');
            }
        }
    }
}
