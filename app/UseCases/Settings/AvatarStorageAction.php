<?php

declare(strict_types=1);

namespace App\UseCases\Settings;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * public disk 上の本人所有アバターのみを管理する。
 * 新画像保存後に DB を更新し、成功してから旧画像を削除する。
 */
final class AvatarStorageAction
{
    public function replace(User $user, UploadedFile $file): void
    {
        // クライアントのファイル名・拡張子を使わず、検証済み MIME から生成する。
        $extension = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['avatar' => 'PNG・JPG・WebP の画像を指定してください。']),
        };

        $directory = 'avatars/'.$user->id;
        $filename = Str::uuid()->toString().'.'.$extension;
        $path = $directory.'/'.$filename;

        try {
            if (Storage::disk('public')->putFileAs($directory, $file, $filename) === false) {
                throw new RuntimeException('Avatar storage write failed.');
            }
        } catch (Throwable $e) {
            $this->deleteManagedFile($user, '/storage/'.$path);
            Log::warning('アバター画像の保存に失敗しました。', ['user_id' => $user->id, 'exception' => $e::class]);

            throw ValidationException::withMessages(['avatar' => '画像を保存できませんでした。再度お試しください。']);
        }

        try {
            DB::transaction(function () use ($user, $path): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                $oldUrl = $locked->avatar_url;
                $locked->update(['avatar_url' => '/storage/'.$path]);
                DB::afterCommit(fn () => $this->deleteManagedFile($user, $oldUrl));
            });
        } catch (Throwable $e) {
            $this->deleteManagedFile($user, '/storage/'.$path);

            throw $e;
        }

        $user->refresh();
    }

    public function remove(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $oldUrl = $locked->avatar_url;
            $locked->update(['avatar_url' => null]);
            DB::afterCommit(fn () => $this->deleteManagedFile($user, $oldUrl));
        });

        $user->refresh();
    }

    private function deleteManagedFile(User $user, ?string $url): void
    {
        // 旧データが外部 URL や他人の画像を指していても、そのファイルを削除しない。
        $prefix = '/storage/avatars/'.$user->id.'/';
        if ($url === null || ! str_starts_with($url, $prefix)) {
            return;
        }

        $filename = substr($url, strlen($prefix));
        if (! preg_match('/\A[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp)\z/', $filename)) {
            return;
        }

        try {
            if (! Storage::disk('public')->delete('avatars/'.$user->id.'/'.$filename)) {
                Log::warning('旧アバター画像を削除できませんでした。', ['user_id' => $user->id]);
            }
        } catch (Throwable $e) {
            Log::warning('旧アバター画像の削除に失敗しました。', ['user_id' => $user->id, 'exception' => $e::class]);
        }
    }
}
