@component('mail::message')
# Certify LMS からの通知

{{ $messageText }}

ログインして通知一覧から詳細をご確認ください。

@component('mail::button', ['url' => $notificationUrl])
通知を確認する
@endcomponent
@endcomponent
