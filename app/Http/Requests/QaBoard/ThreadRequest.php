<?php

declare(strict_types=1);

namespace App\Http\Requests\QaBoard;

use App\Enums\CertificationStatus;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ThreadRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');
        if ($thread instanceof QaThread) {
            Gate::authorize('update', $thread);
        } else {
            Gate::authorize('create', QaThread::class);
        }

        return true;
    }

    public function rules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
        ];

        if ($this->isMethod('POST')) {
            $rules['certification_id'] = [
                'required', 'ulid',
                Rule::exists('certifications', 'id')->where('status', CertificationStatus::Published->value),
            ];
        } else {
            $rules['certification_id'] = ['prohibited'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return ['title' => 'タイトル', 'body' => '本文', 'certification_id' => '資格'];
    }
}
