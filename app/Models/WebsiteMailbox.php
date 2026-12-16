<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['address', 'password', 'epoch', 'cursor', 'synced_at', 'sync_failed', 'verified_at', 'test_hash'])]
class WebsiteMailbox extends Model
{
    use HasFactory;

    public const ADDRESS = 'sales@en.xygmb.com';

    public const TEST_SUBJECT = '[XYC TEST] 官网询价邮箱自检';

    protected $attributes = ['cursor' => 0, 'sync_failed' => false];

    protected $hidden = ['password', 'epoch', 'cursor', 'test_hash'];

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'cursor' => 'integer', 'verified_at' => 'datetime', 'synced_at' => 'datetime', 'sync_failed' => 'boolean'];
    }

    public static function sales(): ?self
    {
        return self::query()->where('address', self::ADDRESS)->first();
    }
}
