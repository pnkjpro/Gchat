<?php

namespace App\Models;

use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['title', 'visibility', 'category', 'tags', 'blocks', 'search_text', 'version'])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    public const BLOCK_TYPES = ['paragraph', 'heading', 'bullets', 'numbered', 'checklist', 'quote', 'code'];

    protected function casts(): array
    {
        return ['tags' => 'array', 'blocks' => 'array', 'version' => 'integer'];
    }

    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $audience) => $audience
            ->where('visibility', 'private')->orWhere('user_id', $userId));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
