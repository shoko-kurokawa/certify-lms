<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

final class ProfileAvatarSeeder extends Seeder
{
    public function run(): void
    {
        // 固定コーチのみ設定済みサンプルにし、既存の画像は上書きしない。
        $coach = User::query()->where('email', 'coach@certify-lms.test')->first();
        if ($coach === null || $coach->avatar_url !== null) {
            return;
        }

        $path = 'avatars/'.$coach->id.'/demo-avatar.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAA4klEQVR4nO3Y0Q2DMAyEYUbqZp2oa/apUukCFPt8yWFykt/9f0KIhO3xfLWeTV5ggLrAAHWBAeoCA9QFBgxe8P58+wF+0UdzdcCf9EEMJiBYzzXQAKl6ooEDAOpZBgIArqcYlgcU6+sGAwxQAij1RcPaT8AAA/wlvgWgYqiv9n0ANbCW+k6cZNB3+b+QegxQjwFn0+wl7vod6H0WanwaLaZTGDiAWF8xgAB6PWxAAIPqMUMaMLQeMOQAE+qzhgRgWn3KEAVMro8b1gBI6oOGBQDC+ojBgIsD5PWnBgMMMKA5YAdGYjtIvRitEgAAAABJRU5ErkJggg==', true);

        if ($png !== false && Storage::disk('public')->put($path, $png)) {
            $coach->update(['avatar_url' => '/storage/'.$path]);
        }
    }
}
