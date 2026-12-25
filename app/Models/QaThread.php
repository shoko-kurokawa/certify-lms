<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QaThread extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'certification_id', 'user_id', 'title', 'body', 'status', 'resolved_at',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected $casts = [
        'status' => QaThreadStatus::class,
        'resolved_at' => 'datetime',
    ];

    public function certification(): BelongsTo
    {
        return $this->belongsTo(Certification::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function replies(): HasMany
    {
        return $this->hasMany(QaReply::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === UserRole::Admin) {
            return $query;
        }

        return $query->whereHas('certification', function (Builder $certifications) use ($user): void {
            $certifications->published();

            if ($user->role === UserRole::Coach) {
                $certifications->assignedTo($user);
            }
        });
    }

    /** 検索条件は認可による絞り込みの内側にまとめ、OR 条件による越境を防ぐ。 */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        if (! empty($filters['certification_id'])) {
            $query->where('certification_id', $filters['certification_id']);
        }

        if (in_array($filters['status'] ?? '', ['unresolved', 'open'], true)) {
            $query->where('status', QaThreadStatus::Open->value);
        } elseif (($filters['status'] ?? '') === 'resolved') {
            $query->where('status', QaThreadStatus::Resolved->value);
        }

        if (($filters['keyword'] ?? '') !== '') {
            $keyword = '%'.strtr($filters['keyword'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $q) use ($keyword): void {
                $q->whereRaw("title LIKE ? ESCAPE '!'", [$keyword])
                    ->orWhereRaw("body LIKE ? ESCAPE '!'", [$keyword])
                    ->orWhereHas('replies', fn (Builder $replies) => $replies->whereRaw("body LIKE ? ESCAPE '!'", [$keyword]));
            });
        }

        return $query;
    }
}
