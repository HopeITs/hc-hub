<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\Programs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Program;
use Modules\Tracking\Models\Strategy;

/**
 * Create or edit a program (W-34b slice 2, D-68): the hub owns programs, so
 * the name, code and active flag are written here, alongside the strategy and
 * manager links. Creating needs `programs.create`; editing needs
 * `programs.update`. The slug is made once from the name when the program is
 * created and never changes, so existing links keep working after a rename.
 */
final class SaveProgram
{
    /**
     * @param  array{name?: ?string, code?: ?string, is_active?: bool|int|string|null, strategy_id?: int|string|null, manager_id?: int|string|null}  $input
     *
     * @throws ValidationException
     */
    public function handle(?int $programId, array $input): Program
    {
        $existing = $programId === null ? null : Program::query()->findOrFail($programId);

        if ($existing === null) {
            Gate::authorize('create', Program::class);
        } else {
            Gate::authorize('update', $existing);
        }

        $validated = $this->validate($existing, $input);

        return DB::transaction(function () use ($programId, $validated): Program {
            $program = $programId === null
                ? new Program(['slug' => $this->uniqueSlug($validated['name'])])
                : Program::query()->lockForUpdate()->findOrFail($programId);

            $program->fill([
                'name' => $validated['name'],
                'code' => $validated['code'] ?? '',
                'strategy_id' => $validated['strategy_id'],
                'manager_id' => $validated['manager_id'],
                'is_active' => $validated['is_active'],
            ]);
            $program->save();

            return $program;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, code: ?string, is_active: bool, strategy_id: ?int, manager_id: ?int}
     */
    private function validate(?Program $existing, array $input): array
    {
        $trimmed = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $id = fn (mixed $value): mixed => $value === '' ? null : $value;
        $code = $trimmed($input['code'] ?? null);

        // Indicator Library codes start with the program code, so a new or changed code must be unique (D-10a).
        // HR's older codes are not unique, so a program keeps the code it already has.
        $codeRules = ['nullable', 'string', 'max:50'];

        if ($code !== null && $code !== trim((string) $existing?->code)) {
            $codeRules[] = Rule::unique(Program::class, 'code')->ignore($existing?->id);
        }

        $validated = Validator::make(
            [
                'name' => $trimmed($input['name'] ?? null),
                'code' => $code,
                'is_active' => $input['is_active'] ?? true,
                'strategy_id' => $id($input['strategy_id'] ?? null),
                'manager_id' => $id($input['manager_id'] ?? null),
            ],
            [
                'name' => ['required', 'string', 'max:255'],
                'code' => $codeRules,
                'is_active' => ['boolean'],
                'strategy_id' => ['nullable', 'integer', Rule::exists(Strategy::class, 'id')],
                'manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')],
            ],
            [
                'name.required' => __('programs.enter_name'),
                'code.unique' => __('programs.code_taken'),
                'strategy_id.exists' => __('programs.the_selected_strategy_is_no_longer_available'),
                'manager_id.exists' => __('programs.the_selected_manager_is_no_longer_available'),
            ],
        )->validate();

        return [
            'name' => $validated['name'],
            'code' => $validated['code'],
            'is_active' => (bool) $validated['is_active'],
            'strategy_id' => $validated['strategy_id'] === null ? null : (int) $validated['strategy_id'],
            'manager_id' => $validated['manager_id'] === null ? null : (int) $validated['manager_id'],
        ];
    }

    /**
     * A slug made from the name, with a number added while another program holds it.
     */
    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'program';
        $slug = $base;

        for ($suffix = 2; Program::query()->where('slug', $slug)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }
}
