<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 受講登録に対するスタッフ専用の業務記録。 */
final class EnrollmentNote extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = ['enrollment_id', 'author_user_id', 'body'];

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function author(): BelongsTo
    {
        // 離任・退会後も元の作成者を保持する。
        return $this->belongsTo(User::class, 'author_user_id')->withTrashed();
    }
}
