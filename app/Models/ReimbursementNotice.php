<?php

namespace App\Models;

use App\Integrations\Volcengine\ApprovalSms;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

#[Hidden(['sms_version', 'sms_status'])]
#[Fillable(['version_id', 'user_id', 'event', 'message', 'read_at', 'delivery_status', 'attempts', 'delivery_error', 'claimed_at'])]
class ReimbursementNotice extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $notice): void {
            if (! preg_match('/^(approval:[0-9]+|progress:[0-9]+|approved|rejected)$/D', $notice->event) || ! ApprovalSms::enabled(explode(':', $notice->event, 2)[0])) {
                return;
            }
            $version = DB::table('wechat_account_bindings')->where('user_id', $notice->user_id)
                ->where('appid', config('wechat.appid'))->whereNotNull('openid')->whereNotNull('sms_phone')->value('sms_version');
            if ($version) {
                $notice->sms_version = $version;
                $notice->sms_status = 'pending';
            }
        });
    }

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'claimed_at' => 'datetime'];
    }
}
