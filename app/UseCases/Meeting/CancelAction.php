<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\InteractionNotificationService;
use App\UseCases\MeetingQuota\RefundQuotaAction;
use Illuminate\Support\Facades\DB;

final class CancelAction
{
    public function __construct(
        private readonly RefundQuotaAction $refundAction,
        private readonly InteractionNotificationService $notifications,
        private readonly GoogleCalendarService $calendar,
    ) {}

    public function __invoke(Meeting $meeting, User $actor): Meeting
    {
        $canceled = DB::transaction(function () use ($meeting, $actor) {
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== MeetingStatus::Reserved) {
                throw MeetingStatusTransitionException::forCancel();
            }

            if ($locked->scheduled_at->lessThanOrEqualTo(now())) {
                throw new MeetingAlreadyStartedException;
            }

            $locked->update([
                'status' => MeetingStatus::Canceled->value,
                'canceled_by_user_id' => $actor->id,
                'canceled_at' => now(),
            ]);

            // B-B-10: キャンセルと残数返却を同一トランザクションにする。
            ($this->refundAction)($locked->student, $locked->id);

            return $locked->fresh();
        });

        $this->notifications->meetingCanceled($canceled, $actor);
        $this->calendar->meetingCanceled($canceled);

        return $canceled;
    }
}
