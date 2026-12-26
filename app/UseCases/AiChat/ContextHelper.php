<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\CertificationStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AiChatConversation;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ContextHelper
{
    public function allowedEnrollments(User $student): Builder
    {
        return Enrollment::query()->where('user_id', $student->id)
            ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value])
            ->whereHas('certification', fn (Builder $q) => $q->where('status', CertificationStatus::Published->value));
    }

    public function allowedSections(User $student): Builder
    {
        return Section::query()->published()
            ->whereHas('chapter.part', fn (Builder $q) => $q->whereIn(
                'certification_id', $this->allowedEnrollments($student)->select('certification_id'),
            ));
    }

    public function section(User $student, string $id): Section
    {
        // 本文を select せず、現在公開・受講可能な階層のタイトル/番号だけ取得。
        $section = $this->allowedSections($student)
            ->select(['id', 'chapter_id', 'title', 'order'])
            ->with([
                'chapter:id,part_id,title,order',
                'chapter.part:id,certification_id,title,order',
                'chapter.part.certification:id,name',
            ])->find($id);

        abort_unless($section, 403, 'この教材で AI 相談を利用できません。');

        return $section;
    }

    public function defaultEnrollment(User $student): ?Enrollment
    {
        return $student->default_enrollment_id
            ? $this->allowedEnrollments($student)->with('certification:id,name')->find($student->default_enrollment_id)
            : null;
    }

    public function enrollmentForSection(User $student, Section $section): Enrollment
    {
        return $this->allowedEnrollments($student)
            ->where('certification_id', $section->chapter->part->certification_id)->firstOrFail();
    }

    /** 保存時の文脈を使うが、送信のたびに現在の閲覧権限を確認する。 */
    public function prompt(User $student, AiChatConversation $conversation): array
    {
        if ($conversation->context_type === 'section') {
            abort_unless($conversation->section_id, 403, 'この教材で AI 相談を利用できません。');
            $section = $this->section($student, $conversation->section_id);
            $chapter = $section->chapter;
            $part = $chapter->part;

            return [
                '資格' => $part->certification->name,
                'Part' => ['番号' => $part->order, 'タイトル' => $part->title],
                'Chapter' => ['番号' => $chapter->order, 'タイトル' => $chapter->title],
                'Section' => ['番号' => $section->order, 'タイトル' => $section->title],
            ];
        }

        $enrollment = $conversation->enrollment_id
            ? $this->allowedEnrollments($student)->with('certification:id,name')->find($conversation->enrollment_id)
            : null;

        return $enrollment ? ['資格' => $enrollment->certification->name] : [];
    }

    /** 履歴は残すが、現在アクセス不能な教材名・資格名は新たに取得しない。 */
    public function history(User $student): HasMany
    {
        return $student->aiChatConversations()->with([
            'section' => fn ($q) => $q->whereIn('id', $this->allowedSections($student)->select('id'))->select('id', 'title'),
            'enrollment' => fn ($q) => $q->whereIn('id', $this->allowedEnrollments($student)->select('id'))
                ->with('certification:id,name')->select('id', 'certification_id', 'status'),
        ])->orderByDesc('last_message_at')->orderByDesc('id');
    }
}
