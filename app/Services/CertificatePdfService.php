<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/** 提供済みテンプレートを日本語フォント埋め込みの A4 横向き PDF に変換する。 */
class CertificatePdfService
{
    public function render(Certificate $certificate): string
    {
        $certificate->loadMissing(['user', 'certification']);
        $tempDir = storage_path('app/mpdf-certificates');
        File::ensureDirectoryExists($tempDir, 0700, true);

        // mPDF 同梱の Unicode CJK フォントを使い、閲覧側の Adobe フォントパックに依存しない。
        $font = 'sun-exta';
        $fontDirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fontData = (new FontVariables)->getDefaults()['fontdata'];

        // 日本語固有の字形を使いたい環境では、IPA ゴシック等の TrueType を指定できる。
        $fontPath = config('certificates.font_path');
        if (filled($fontPath)) {
            if (! is_string($fontPath) || ! is_file($fontPath) || ! is_readable($fontPath)) {
                throw new RuntimeException('Configured certificate font is not readable.');
            }

            $font = 'certificatejp';
            $fontDirs[] = dirname($fontPath);
            $fontData[$font] = ['R' => basename($fontPath)];
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'orientation' => 'L',
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 12,
            'tempDir' => $tempDir,
            'fontDir' => $fontDirs,
            'fontdata' => $fontData,
            'default_font' => $font,
            'useAdobeCJK' => false,
            'autoLangToFont' => false,
            'autoScriptToLang' => false,
            'useSubstitutions' => true,
        ]);
        $mpdf->SetTitle('修了証');
        $mpdf->WriteHTML(view('certificates.pdf', ['certificate' => $certificate])->render());

        $pdf = $mpdf->Output('', Destination::STRING_RETURN);

        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF-') || ! str_ends_with(rtrim($pdf), '%%EOF')) {
            throw new RuntimeException('Certificate renderer returned an invalid PDF.');
        }

        return $pdf;
    }
}
