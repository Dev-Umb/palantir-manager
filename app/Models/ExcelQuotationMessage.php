<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['role', 'content', 'cards', 'client_request_id', 'answers', 'status'])]
class ExcelQuotationMessage extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return ['cards' => 'array', 'answers' => 'array'];
    }
}
