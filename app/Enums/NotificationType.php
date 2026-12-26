<?php

declare(strict_types=1);

namespace App\Enums;

enum NotificationType: string
{
    case ChatMessageReceived = 'chat_message_received';
    case QaReplyReceived = 'qa_reply_received';
    case MeetingReserved = 'meeting_reserved';
    case MeetingCanceled = 'meeting_canceled';
    case MeetingReminder = 'meeting_reminder';
    case AdminAnnouncement = 'admin_announcement';

    public function title(): string
    {
        return match ($this) {
            self::ChatMessageReceived => 'チャット新着メッセージ',
            self::QaReplyReceived => '質問への新着回答',
            self::MeetingReserved => '面談予約',
            self::MeetingCanceled => '面談キャンセル',
            self::MeetingReminder => '面談リマインダー',
            self::AdminAnnouncement => '運営からのお知らせ',
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::ChatMessageReceived => '新しいチャットメッセージが届きました。',
            self::QaReplyReceived => 'あなたの質問に回答が投稿されました。',
            self::MeetingReserved => '新しい面談が予約されました。',
            self::MeetingCanceled => '予約されていた面談がキャンセルされました。',
            self::MeetingReminder => '予約済みの面談が近づいています。',
            self::AdminAnnouncement => '運営からお知らせが届きました。',
        };
    }
}
