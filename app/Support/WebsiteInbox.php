<?php

namespace App\Support;

use App\Models\WebsiteInquiry;
use App\Models\WebsiteMailbox;
use App\Models\WebsiteMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebsiteInbox
{
    public static function reference(): string
    {
        return 'XYC-'.strtoupper(bin2hex(random_bytes(6)));
    }

    public function visitor(string $hash): WebsiteInquiry
    {
        return WebsiteInquiry::query()->where('visitor_hash', $hash)
            ->whereIn('channel', ['chat', 'rfq'])->where('expires_at', '>', now())->firstOrFail();
    }

    /** @param array<string,mixed> $input */
    public function receive(string $hash, array $input, bool $start): WebsiteInquiry
    {
        return DB::transaction(function () use ($hash, $input, $start): WebsiteInquiry {
            if ($start) {
                WebsiteInquiry::query()->firstOrCreate(['visitor_hash' => $hash], [
                    'reference' => self::reference(),
                    'channel' => $input['channel'],
                    'language' => $input['language'],
                    'source' => $input['source'],
                    'expires_at' => now()->addDays(14),
                    'contact' => Arr::only($input, ['name', 'email', 'company', 'destination', 'product', 'project']),
                    'subject' => $input['product'] ?? Str::limit($input['message'], 72),
                    'last_activity_at' => now(),
                ]);
            }

            $thread = WebsiteInquiry::query()->where('visitor_hash', $hash)->whereIn('channel', ['chat', 'rfq'])
                ->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            $existing = $thread->messages()->where('sender', 'visitor')->where('request_id', $input['request_id'])->first();
            if ($existing) {
                abort_unless($existing->body === $input['message'], 409);

                return $thread;
            }
            abort_if($start && $thread->messages()->exists(), 409);
            $thread->messages()->create(['request_id' => $input['request_id'], 'sender' => 'visitor', 'delivery' => 'online', 'body' => $input['message']]);
            $thread->update(['last_activity_at' => now(), 'unread' => true, 'closed_at' => null, 'expires_at' => now()->addDays(14)]);

            return $thread;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function forVisitor(WebsiteInquiry $thread, ?string $version = null): array
    {
        $messages = $thread->messages()->where('delivery', 'online');
        $base = ['reference' => $thread->reference, 'closed' => $thread->closed_at !== null];
        if ($version !== null && $messages->clone()->latest('id')->value('request_id') === $version) {
            return $base + ['unchanged' => true];
        }

        $items = $messages->latest('id')->limit(100)->get()->reverse()->values();

        return $base + ['version' => $items->last()?->request_id, 'messages' => $items->map(fn (WebsiteMessage $message) => [
            'sender' => $message->sender, 'message' => $message->body, 'time' => $message->created_at->toISOString(),
        ])];
    }

    /** @return array<string,mixed> */
    public function summary(WebsiteInquiry $thread): array
    {
        $contact = $thread->contact;
        $subject = $thread->subject;
        if ($thread->channel === 'email' && strtolower($contact['email'] ?? '') === WebsiteMailbox::ADDRESS
            && preg_match('/\A'.preg_quote(WebsiteMailbox::TEST_SUBJECT, '/').' [a-zA-Z0-9]{16}\z/', $subject)) {
            $subject = WebsiteMailbox::TEST_SUBJECT;
        }

        return [
            'id' => $thread->id,
            'reference' => $thread->reference,
            'channel' => $thread->channel,
            'subject' => $subject,
            'contact' => $contact,
            'source' => $thread->source,
            'language' => $thread->language,
            'closed' => $thread->closed_at !== null,
            'unread' => $thread->unread,
            'expired' => $thread->expires_at?->isPast() ?? false,
            'time' => $thread->last_activity_at->toISOString(),
        ];
    }

    /** @return array<string,mixed> */
    public function detail(WebsiteInquiry $thread, ?int $before = null): array
    {
        $messages = $thread->messages()->with('author:id,name')->when($before, fn ($q) => $q->where('id', '<', $before))
            ->latest('id')->limit(51)->get();

        return $this->summary($thread) + [
            'has_more' => $messages->count() > 50,
            'messages' => $messages->take(50)->reverse()->values()->map(fn (WebsiteMessage $message) => [
                'id' => $message->id,
                'sender' => $message->sender,
                'author' => $message->author?->name,
                'body' => $message->body,
                'time' => $message->created_at->toISOString(),
                'attachments' => $message->attachments ?? [],
                'delivery' => $message->delivery,
            ]),
        ];
    }

    public function respond(int $id, int $user, string $body, string $requestId, string $channel): WebsiteMessage
    {
        return DB::transaction(function () use ($id, $user, $body, $requestId, $channel): WebsiteMessage {
            $thread = WebsiteInquiry::query()->lockForUpdate()->findOrFail($id);
            abort_if($thread->channel === 'email' ? $channel !== 'email' : $channel !== 'online', 422);
            $prior = $thread->messages()->where('sender', 'admin')->where('request_id', $requestId)->first();
            if ($prior) {
                abort_if($prior->user_id !== $user || $prior->body !== $body, 409);

                return $prior;
            }
            abort_if($thread->closed_at || $thread->expires_at?->isPast(), 409);
            if ($channel === 'email') {
                abort_unless(filter_var($thread->contact['email'] ?? '', FILTER_VALIDATE_EMAIL), 422);
            }

            $message = $thread->messages()->create([
                'request_id' => $requestId, 'sender' => 'admin', 'user_id' => $user, 'body' => $body,
                'delivery' => $channel === 'email' ? 'pending' : 'online',
            ]);
            $thread->update(['last_activity_at' => now(), 'unread' => false]);

            return $message;
        }, 3);
    }
}
