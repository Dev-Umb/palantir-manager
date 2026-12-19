<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReimbursementDraft extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'user_id', 'payload', 'revision', 'version_id', 'batch_id'];

    protected $attributes = ['revision' => 0];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ReimbursementBatch::class, 'batch_id');
    }

    public function stationItems(): HasMany
    {
        return $this->hasMany(InvoiceStationItem::class, 'draft_id');
    }

    /** @return list<string> */
    public function attachmentIds(): array
    {
        return collect($this->payload['items'])->flatMap(fn (array $item): array => $item['attachments'])->unique()->values()->all();
    }

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime', 'payload' => 'array', 'user_id' => 'integer', 'revision' => 'integer', 'version_id' => 'integer'];
    }
}
