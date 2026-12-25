<?php

declare(strict_types=1);

namespace App\Http\Requests\QaBoard;

use App\Models\QaReply;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');
        $reply = $this->route('reply');
        if ($reply instanceof QaReply) {
            abort_unless($reply->qa_thread_id === $thread->id, 404);
            Gate::authorize('update', $reply);
        } else {
            Gate::authorize('create', [QaReply::class, $thread]);
        }

        return true;
    }

    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:5000']];
    }

    public function attributes(): array
    {
        return ['body' => '回答本文'];
    }
}
