<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class InvoiceStationItem extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const FINISHED = ['recognized', 'attention', 'failed'];

    protected $fillable = ['id', 'user_id', 'original_name', 'disk', 'object_key', 'size', 'mime'];

    protected $attributes = [
        'recognition_status' => 'uploading', 'reimbursement_status' => 'available',
        'item_count' => 0, 'is_manually_edited' => false, 'revision' => 0,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'size' => 'integer', 'amount_cents' => 'integer', 'revision' => 'integer',
            'occurred_on' => 'date:Y-m-d', 'recognition_result' => 'array', 'manual_items' => 'array',
            'is_manually_edited' => 'boolean', 'issues' => 'array', 'manually_edited_at' => 'datetime',
            'submitted_at' => 'datetime', 'reimbursed_at' => 'datetime', 'archived_at' => 'datetime',
        ];
    }

    public function editable(): bool
    {
        return $this->reimbursement_status === 'available' && in_array($this->recognition_status, self::FINISHED, true);
    }
}
