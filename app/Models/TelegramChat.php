<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Orchid\Screen\AsSource;

#[Fillable(['user_id', 'chat_id', 'title', 'project_id', 'is_active'])]
class TelegramChat extends Model
{
    use AsSource;

    protected function casts(): array
    {
        return ['chat_id' => 'integer', 'is_active' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
