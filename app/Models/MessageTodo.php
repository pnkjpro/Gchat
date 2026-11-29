<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'visibility', 'completed_at'])]
class MessageTodo extends Model
{
    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }

    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $audience) => $audience
            ->where('visibility', 'private')
            ->orWhere(fn (Builder $personal) => $personal->where('visibility', 'personal')->where('user_id', $userId)));
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
