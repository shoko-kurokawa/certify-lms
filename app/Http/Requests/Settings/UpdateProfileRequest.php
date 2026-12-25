<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'bio' => ['nullable', 'string', 'max:1000'],
            'meeting_url' => $this->user()->role === UserRole::Coach
                ? ['nullable', 'string', 'url:http,https', 'max:500']
                : ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => '氏名', 'bio' => '自己紹介', 'meeting_url' => '固定面談 URL'];
    }
}
