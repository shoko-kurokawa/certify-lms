<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class GoogleCalendarCredentialSeeder extends Seeder
{
    public function run(): void
    {
        // ローカル画面確認用。認証情報を含まず、Google API へは一切通信しない。
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $coach = User::query()->where('email', 'coach2@certify-lms.test')->where('role', 'coach')->first();
        if ($coach === null) {
            return;
        }

        $coach->googleCredential()->firstOrCreate(['user_id' => $coach->id], [
            'calendar_id' => 'demo-primary',
            'connected_at' => now(),
            'is_demo' => true,
        ]);
    }
}
