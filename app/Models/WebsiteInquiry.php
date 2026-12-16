<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['reference', 'channel', 'visitor_hash', 'expires_at', 'mail_key', 'contact', 'subject', 'source', 'language', 'unread', 'closed_at', 'last_activity_at'])]
class WebsiteInquiry extends Model
{
    use HasFactory;

    protected $attributes = ['unread' => true];

    protected $hidden = ['visitor_hash', 'mail_key', 'contact', 'subject'];

    protected function casts(): array
    {
        return [
            'contact' => 'encrypted:array',
            'subject' => 'encrypted',
            'unread' => 'boolean',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WebsiteMessage::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(WebsiteMessage::class)->latestOfMany();
    }
}
