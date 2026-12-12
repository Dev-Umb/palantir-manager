<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['stored_disk', 'stored_path', 'sha256'])]
#[Fillable(['user_id', 'kind', 'revision', 'original_name', 'stored_disk', 'stored_path', 'mime_type', 'size_bytes', 'sha256', 'meta'])]
class ExcelQuotationFile extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function card(): array
    {
        return ['type' => $this->revision ? 'excel_result' : 'file_upload', 'name' => $this->original_name,
            'size_bytes' => $this->size_bytes, 'revision' => $this->revision, ...($this->meta ?? []),
            'content_url' => route('excel-quotation.download', ['session' => $this->session_id, 'file' => $this->id], absolute: false)];
    }
}
