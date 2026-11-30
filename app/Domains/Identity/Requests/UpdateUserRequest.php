<?php

namespace App\Domains\Identity\Requests;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    /**
     * @return array<int, int>
     */
    private function leafExpenseAccountIds(): array
    {
        $parentIds = DB::table('accounts')->whereNotNull('parent_id')->pluck('parent_id')->unique()->all();

        return DB::table('accounts')
            ->where('type', 'expense')
            ->where('is_active', true)
            ->whereNotIn('id', $parentIds)
            ->pluck('id')
            ->all();
    }

    public function authorize(): bool
    {
        return $this->user()?->hasPermission(Permissions::USERS_MANAGE) ?? false;
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id ?? $this->route('user');

        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'username' => ['sometimes', 'string', 'max:60', 'alpha_dash', Rule::unique('users', 'username')->ignore($userId)],
            'email' => ['sometimes', 'nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'password' => ['sometimes', 'confirmed', Password::min(10)->letters()->mixedCase()->numbers()],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            'theme' => ['sometimes', Rule::in(['light', 'dark', 'system'])],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:100'],
            'staff_type' => ['sometimes', 'nullable', Rule::in(['doctor', 'nurse'])],
            'specialty' => ['sometimes', 'nullable', 'string', 'max:150'],
            'salary_mode' => ['sometimes', 'nullable', Rule::in(['none', 'fixed', 'monthly'])],
            'salary_account_id' => ['sometimes', 'nullable', 'integer', Rule::in($this->leafExpenseAccountIds())],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
        ];
    }
}
