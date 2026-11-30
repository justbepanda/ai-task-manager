<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProjectMemoryKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Orchid\Screen\AsSource;

#[Fillable([
    'project_id',
    'kind',
    'body',
    'pinned',
    'source_message_id',
])]
class ProjectMemoryFact extends Model
{
    use AsSource;

    protected function casts(): array
    {
        return [
            'kind' => ProjectMemoryKind::class,
            'pinned' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function sourceMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'source_message_id');
    }
}
