<?php

declare(strict_types=1);

namespace App\Http\Requests\Iam;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
        $userParam = $this->route('user');
        $userId = match (true) {
            $userParam instanceof User => (int) $userParam->id,
            is_int($userParam) => $userParam,
            is_string($userParam) && ctype_digit($userParam) => (int) $userParam,
            default => null,
        };

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:128'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', 'in:active,inactive'],
            'locale' => ['sometimes', 'string', 'in:zh-CN,en-US'],
            'theme' => ['sometimes', 'string', 'in:light,dark'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', 'min:1'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', 'max:128'],
        ];
    }
}
