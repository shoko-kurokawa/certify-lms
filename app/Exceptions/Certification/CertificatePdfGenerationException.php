<?php

declare(strict_types=1);

namespace App\Exceptions\Certification;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class CertificatePdfGenerationException extends ConflictHttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('修了証PDFの生成に失敗しました。時間をおいてもう一度お試しください。', $previous);
    }
}
