<?php

namespace App\Integrations\Feishu;

use App\Models\WebsiteInquiry;
use App\Models\WebsiteMailbox;
use App\Models\WebsiteMessage;
use App\Support\WebsiteInbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

class SalesMailbox
{
    private const LOCK = 'website-inquiries:mail-fetch';

    public function connect(#[SensitiveParameter] string $password): bool
    {
        return (bool) Cache::lock(self::LOCK, 90)->get(function () use ($password): bool {
            if (! $this->run(['action' => 'check', 'password' => $password])) {
                return false;
            }

            WebsiteMailbox::query()->updateOrCreate(['address' => WebsiteMailbox::ADDRESS], [
                'password' => $password, 'sync_failed' => false,
            ]);

            return true;
        });
    }

    /** @return array{ok:bool,imported:int} */
    public function sync(): array
    {
        $failure = ['ok' => false, 'imported' => 0];
        $result = Cache::lock(self::LOCK, 90)->get(function () use ($failure): array {
            $mailbox = WebsiteMailbox::sales();
            if (! $mailbox) {
                return $failure;
            }

            $payload = $this->run(['action' => 'receive', 'password' => $mailbox->password, 'epoch' => $mailbox->epoch, 'cursor' => $mailbox->cursor]);
            if (! $payload || ! preg_match('/\A\d{1,24}\z/', (string) ($payload['epoch'] ?? '')) || ! is_array($payload['messages'] ?? null)) {
                $mailbox->update(['sync_failed' => true]);

                return $failure;
            }

            return DB::transaction(function () use ($payload, $mailbox): array {
                $epoch = (string) $payload['epoch'];
                $cursor = $mailbox->epoch === $epoch ? $mailbox->cursor : 0;
                $count = 0;
                foreach ($payload['messages'] as $item) {
                    $uid = (int) $item['uid'];
                    if ($uid <= $cursor) {
                        continue;
                    }
                    if ($mailbox->test_hash && strtolower($item['email']) === WebsiteMailbox::ADDRESS
                        && hash_equals($mailbox->test_hash, hash('sha256', $item['subject']))) {
                        $mailbox->verified_at = now();
                        $mailbox->test_hash = null;
                    }
                    $key = $epoch.':'.$uid;
                    $thread = WebsiteInquiry::query()->firstOrCreate(['mail_key' => $key], [
                        'channel' => 'email', 'reference' => WebsiteInbox::reference(),
                        'subject' => $item['subject'], 'source' => 'Feishu',
                        'last_activity_at' => now(),
                        'contact' => [
                            'name' => $item['name'], 'email' => $item['email'],
                            'sent_at' => $item['date'] ?? null, 'message_id' => $item['message_id'] ?? null,
                        ],
                    ]);
                    if ($thread->wasRecentlyCreated) {
                        $thread->messages()->create([
                            'sender' => 'email', 'delivery' => 'received', 'body' => $item['message'],
                            'request_id' => (string) Str::uuid(), 'attachments' => $item['attachments'] ?? [],
                        ]);
                        $count++;
                    }
                    $cursor = $uid;
                }
                $mailbox->update(['cursor' => $cursor, 'epoch' => $epoch, 'synced_at' => now(), 'sync_failed' => false]);

                return ['ok' => true, 'imported' => $count];
            });
        });

        return is_array($result) ? $result : $failure;
    }

    public function deliver(WebsiteMessage $message): void
    {
        if (! $message->wasRecentlyCreated || $message->delivery !== 'pending' || $message->sender !== 'admin') {
            return;
        }
        $thread = $message->inquiry;
        $to = $thread->contact['email'] ?? '';
        $mailbox = WebsiteMailbox::sales();
        $result = null;
        if ($thread->channel === 'email' && $mailbox && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $result = $this->run([
                'action' => 'send', 'password' => $mailbox->password,
                'to' => $to, 'subject' => 'Re: '.Str::squish($thread->subject),
                'message' => $message->body, 'reply_to' => $thread->contact['message_id'] ?? null,
            ]);
        }
        $message->update(['delivery' => $result ? 'sent' : 'failed']);
    }

    public function sendSelfTest(): bool
    {
        $mailbox = WebsiteMailbox::sales();

        if (! $mailbox) {
            return false;
        }
        $subject = WebsiteMailbox::TEST_SUBJECT.' '.Str::random(16);
        $mailbox->update(['test_hash' => hash('sha256', $subject)]);

        return (bool) $this->run([
            'action' => 'send', 'password' => $mailbox->password, 'to' => WebsiteMailbox::ADDRESS,
            'subject' => $subject,
            'message' => '此为鑫源昌官网询价邮箱的内部测试，仅用于核对飞书收件与管理员平台同步，无须处理。',
        ]);
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    private function run(#[SensitiveParameter] array $data): ?array
    {
        try {
            $process = Process::timeout(42)->input(json_encode($data, JSON_THROW_ON_ERROR))
                ->run(['python3', '-I', base_path('scripts/website_mail.py')]);
            if ($process->successful()) {
                $result = json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);

                return ($result['ok'] ?? false) === true ? $result : null;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
