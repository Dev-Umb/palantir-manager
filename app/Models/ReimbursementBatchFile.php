<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReimbursementBatchFile extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['id', 'batch_id', 'name', 'disk', 'object_key', 'size', 'mime', 'status', 'sha256', 'upload_id', 'draft_id', 'result', 'issues', 'reviewed', 'error'];

    protected $attributes = ['status' => 'uploading', 'reviewed' => false];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(ReimbursementUpload::class);
    }

    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('reviewed', false)
            ->whereDoesntHave('upload', fn (Builder $upload) => $upload->where('evidence_status', 'reviewed'));
    }

    public function scopeAvailableForDraft(Builder $query): Builder
    {
        return $query->whereNull('draft_id')->whereIn('upload_id', ReimbursementUpload::whereNull('draft_id')->whereNull('reimbursement_id')->select('id'));
    }

    protected function casts(): array
    {
        return ['size' => 'integer', 'result' => 'array', 'issues' => 'array', 'reviewed' => 'boolean'];
    }
}
