<?php

declare(strict_types=1);

namespace App\UseCases\Certificate;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificateAlreadyIssuedException;
use App\Exceptions\Certification\CertificatePdfGenerationException;
use App\Exceptions\Certification\EnrollmentNotPassedException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CertificatePdfService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** 修了状態の受講登録に対し、DB レコードと private disk の PDF を 1 件だけ作成する。 */
final class IssueAction
{
    public function __construct(private readonly CertificatePdfService $pdf) {}

    /**
     * issuedAt は過去の修了時点を持つ開発用初期データに限って指定する。
     * 通常の受領操作は現在時刻で発行する。
     */
    public function __invoke(Enrollment $enrollment, ?CarbonInterface $issuedAt = null): Certificate
    {
        $path = null;

        try {
            return DB::transaction(function () use ($enrollment, $issuedAt, &$path) {
                // 親の行をロックして直列化する。既存の enrollment_id UNIQUE も維持する。
                $locked = Enrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== EnrollmentStatus::Passed || $locked->passed_at === null) {
                    throw new EnrollmentNotPassedException;
                }

                if (Certificate::query()->where('enrollment_id', $locked->id)->lockForUpdate()->first() !== null) {
                    throw new CertificateAlreadyIssuedException;
                }

                $certificate = new Certificate([
                    'user_id' => $locked->user_id,
                    'enrollment_id' => $locked->id,
                    'certification_id' => $locked->certification_id,
                    'issued_at' => $issuedAt ?? now(),
                ]);
                $certificate->id = strtolower((string) Str::ulid());
                $certificate->pdf_path = 'certificates/'.$certificate->id.'.pdf';
                $certificate->save();

                try {
                    $bytes = $this->pdf->render($certificate);
                    $disk = Storage::disk('private');
                    if ($disk->exists($certificate->pdf_path)) {
                        throw new RuntimeException('Certificate PDF path already exists.');
                    }

                    // 書き込み途中の失敗に備え、保存を試みる直前に掃除対象を確定する。
                    $path = $certificate->pdf_path;
                    if (! $disk->put($path, $bytes, ['visibility' => 'private'])) {
                        throw new RuntimeException('Certificate PDF could not be saved.');
                    }
                } catch (Throwable $e) {
                    report($e);
                    throw new CertificatePdfGenerationException($e);
                }

                return $certificate;
            });
        } catch (Throwable $e) {
            // DB は transaction で戻す。今回作成したファイルのみ削除し、既発行ファイルは触らない。
            if ($path !== null) {
                self::discardFile($path);
            }
            throw $e;
        }
    }

    /** 外側の受領トランザクションのコミット失敗も同様に補償する。 */
    public static function discardFile(string $path): void
    {
        try {
            $disk = Storage::disk('private');
            if ($disk->exists($path) && ! $disk->delete($path)) {
                Log::error('Failed to remove incomplete certificate PDF.', ['path' => $path]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
