<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Models\User;

/**
 * "View as role": a role the signed-in user really holds, or nothing to go
 * back to all their roles. The roles are read from the database, never from
 * the user model, which may already be narrowed to one of them.
 */
class SwitchViewAsRoleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->user();

        return [
            'role_id' => ['nullable', 'integer', Rule::in($user->roles()->pluck('roles.id')->map(fn (mixed $id): int => (int) $id)->all())],
        ];
    }
}
