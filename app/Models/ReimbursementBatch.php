<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReimbursementBatch extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['id', 'user_id', 'status', 'source'];

    protected $attributes = ['status' => 'uploading', 'source' => 'upload'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'finished_at' => 'datetime'];
    }
}
