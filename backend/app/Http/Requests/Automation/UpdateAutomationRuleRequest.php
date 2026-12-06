<?php

declare(strict_types=1);

namespace App\Http\Requests\Automation;

use App\Domain\Automation\RuleEngineService;
use App\Models\AutomationRule;
use Cron\CronExpression;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAutomationRuleRequest extends FormRequest
{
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
        if ($this->has('description') && is_string($this->input('description'))) {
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
            'name' => ['sometimes', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'entity_type' => ['sometimes', 'string', Rule::in(RuleEngineService::SUPPORTED_ENTITY_TYPES)],
            'scope_filter' => ['sometimes', 'nullable', 'array'],
            'conditions' => ['sometimes', 'array'],
            'actions' => ['sometimes', 'array', 'min:1'],
            'execution_mode' => ['sometimes', 'string', Rule::in(['auto', 'approval', 'dry_run'])],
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
                if ($this->has('conditions') && is_array($conditions)) {
                    StoreAutomationRuleRequest::validateConditions($validator, $conditions);
                }

                if ($this->has('actions') || $this->has('entity_type')) {
                    $routeParam = $this->route('automationRule') ?? $this->route('rule');
                    $existingRule = null;
                    if (is_string($routeParam) && ctype_digit($routeParam)) {
                        $existingRule = AutomationRule::query()->find((int) $routeParam);
                    } elseif ($routeParam instanceof AutomationRule) {
                        $existingRule = $routeParam;
                    }

                    $entityType = is_string($this->input('entity_type'))
                        ? (string) $this->input('entity_type')
                        : (string) ($existingRule?->entity_type ?? '');

                    $actions = $this->has('actions') && is_array($this->input('actions'))
                        ? $this->input('actions')
                        : ($existingRule?->actions ?? []);

                    if (is_array($actions) && $actions !== []) {
                        StoreAutomationRuleRequest::validateActions($validator, $actions, $entityType);
                    }
                }
            },
        ];
    }
}
