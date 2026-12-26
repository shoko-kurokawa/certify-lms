<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateController extends Controller
{
    public function download(Certificate $certificate): StreamedResponse
    {
        // ファイル有無を確認する前に認可し、他者の PDF の存在を漏らさない。
        $this->authorize('download', $certificate);

        $path = $certificate->pdf_path;
        abort_unless(preg_match('/\Acertificates\/[A-Za-z0-9_-]+\.pdf\z/', $path) === 1, 404);

        $disk = Storage::disk('private');
        abort_unless($disk->exists($path), 404);

        // 既発行レコードの PDF が欠けていても自動再発行はしない。
        return $disk->download($path, 'certificate-'.$certificate->id.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
