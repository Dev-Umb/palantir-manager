<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[Fillable(['draft_id', 'category', 'fingerprint'])]
class ReimbursementDraftVoucherPdf extends Model
{
    use HasFactory, HasUuids;

    public const DIRECTORY = 'tmp-draft-vouchers';

    public const LIFETIME_HOURS = 2;

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['page_count' => 'integer', 'size' => 'integer'];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(ReimbursementDraft::class, 'draft_id');
    }

    public function key(): string
    {
        return self::DIRECTORY.'/'.$this->id.'.pdf';
    }

    public function filename(): string
    {
        return '报销草稿-'.substr($this->draft_id, 0, 8).'-'.$this->category.'.pdf';
    }

    public function isAvailable(): bool
    {
        return $this->status === 'ready' && $this->page_count > 0 && $this->size > 0 && $this->sha256
            && $this->updated_at->gt(now()->subHours(self::LIFETIME_HOURS))
            && Storage::disk('local')->exists($this->key());
    }

    public function discard(): void
    {
        $this->delete();
        $key = $this->key();
        DB::afterCommit(static fn () => Storage::disk('local')->delete($key));
    }
}
