<?php

declare(strict_types=1);

namespace App\Http\Requests\Automation;

use App\Domain\Automation\DaypartingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class ApplyDaypartingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'day_of_week' => ['sometimes', 'nullable'],
            'hour' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:23'],
            'simulated_at' => ['sometimes', 'nullable', 'date'],
            'dry_run' => ['sometimes', 'boolean'],
            'force' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $rawDay = $this->input('day_of_week');
                if ($rawDay === null || $rawDay === '') {
                    return;
                }

                if (! is_int($rawDay) && ! is_string($rawDay)) {
                    $validator->errors()->add('day_of_week', 'day_of_week must be 0..6 or mon..sun.');

                    return;
                }

                try {
                    app(DaypartingService::class)->resolveDayOfWeekIndex($rawDay);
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
