<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['version_id', 'category', 'item_indexes', 'original_count'])]
class ReimbursementVoucherPdf extends Model
{
    use HasFactory, HasUuids;

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['item_indexes' => 'array', 'original_count' => 'integer', 'page_count' => 'integer'];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(ReimbursementVersion::class, 'version_id');
    }

    public function storedAttachment(): BelongsTo
    {
        return $this->belongsTo(StoredAttachment::class);
    }

    public function hasCompletePdf(): bool
    {
        return $this->status === 'ready' && $this->page_count > 0
            && $this->storedAttachment?->status === StoredAttachment::STATUS_ATTACHED
            && $this->storedAttachment->mime_type === 'application/pdf'
            && $this->storedAttachment->size > 0;
    }

    public function filename(ReimbursementVersion $version): string
    {
        return "BX-{$version->reimbursement_id}-V{$version->number}-{$this->category}.pdf";
    }

    public static function storageKey(string $id): string
    {
        return 'reimbursement-vouchers/'.$id.'.pdf';
    }
}
