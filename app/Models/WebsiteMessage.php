<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['website_inquiry_id', 'request_id', 'sender', 'user_id', 'body', 'attachments', 'delivery'])]
class WebsiteMessage extends Model
{
    use HasFactory;

    protected $hidden = ['body', 'attachments', 'request_id'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'attachments' => 'encrypted:array'];
    }

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(WebsiteInquiry::class, 'website_inquiry_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
