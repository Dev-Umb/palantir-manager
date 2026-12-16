<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteInquiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class WebsiteInquiryTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://en.xygmb.com';

    private const API = self::SITE.'/api/inquiries';

    private const INBOX = '/admin/website-inquiries';

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['label' => $role]));

        return $user;
    }

    private function headers(string $key): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Origin' => self::SITE];
    }

    private function quote(): array
    {
        return ['request_id' => (string) Str::uuid(), 'channel' => 'rfq', 'language' => 'en', 'source' => '/contact.html',
            'message' => 'Two sets for project <test>', 'name' => 'Buyer', 'company' => 'Example Ltd', 'email' => 'buyer@example.com',
            'product' => 'Pier cap formwork', 'destination' => 'Manila', 'project' => 'Case A'];
    }

    public function test_quotes_are_idempotent_and_never_listed_to_a_visitor(): void
    {
        $key = bin2hex(random_bytes(32));
        $payload = $this->quote();
        $this->getJson(self::API.'/status')->assertOk()->assertExactJson(['enabled' => true, 'mail' => null]);
        $response = $this->postJson(self::API.'/conversation', $payload, $this->headers($key))->assertCreated()
            ->assertJsonPath('messages.0.message', $payload['message'])->assertDontSee('buyer@example.com')->assertDontSee($key);
        $this->postJson(self::API.'/conversation', $payload, $this->headers($key))->assertCreated()
            ->assertJsonPath('reference', $response->json('reference'));
        $this->postJson(self::API.'/conversation', [...$payload, 'message' => 'other'], $this->headers($key))->assertConflict();
        $this->postJson(self::API.'/conversation', $this->quote(), $this->headers($key))->assertConflict();
        $this->assertDatabaseCount('website_inquiries', 1);
        $this->assertDatabaseCount('website_messages', 1);
        $record = WebsiteInquiry::first();
        $this->assertSame('Manila', $record->contact['destination']);
        $this->assertSame('Case A', $record->contact['project']);
        $this->assertStringNotContainsString('buyer@example.com', DB::table('website_inquiries')->value('contact'));
        $this->assertStringNotContainsString('Two sets', DB::table('website_messages')->value('body'));
        $this->assertSame(hash('sha256', $key), $record->visitor_hash);
        $this->getJson(self::API.'/conversation', $this->headers(bin2hex(random_bytes(32))))->assertNotFound();
        $this->getJson(self::API.'/conversation?token='.$key)->assertUnauthorized();
        $this->getJson(self::API.'/conversation', [...$this->headers($key), 'X-Conversation-Version' => $payload['request_id']])
            ->assertOk()->assertJsonPath('unchanged', true)->assertJsonMissingPath('messages');
        $this->travel(15)->days();
        $this->getJson(self::API.'/conversation', $this->headers($key))->assertNotFound();
        $this->postJson(self::API.'/messages', ['request_id' => (string) Str::uuid(), 'message' => 'x'], $this->headers($key))->assertNotFound();
        $this->assertDatabaseCount('website_messages', 1);
    }

    public function test_admin_and_visitor_can_reply_read_close_and_reopen(): void
    {
        $key = bin2hex(random_bytes(32));
        $this->postJson(self::API.'/conversation', [
            'message' => 'Can you quote?', 'request_id' => (string) Str::uuid(), 'channel' => 'chat',
            'source' => '/zh/product-form-travellers.html', 'language' => 'zh-CN',
        ], $this->headers($key))->assertCreated();
        $thread = WebsiteInquiry::firstOrFail();
        $old = $thread->latestMessage->id;
        $admin = $this->account('admin');
        $url = self::INBOX.'/threads/'.$thread->id;
        $this->actingAs($admin)->getJson(self::INBOX.'/threads?filter=chat')->assertOk()->assertJsonPath('unread', 1)->assertJsonCount(1, 'threads');
        $this->getJson($url)->assertOk()->assertJsonPath('messages.0.body', 'Can you quote?');
        $this->postJson($url.'/read', ['through' => $old])->assertOk();
        $this->assertFalse($thread->refresh()->unread);
        $reply = ['message' => 'Please send drawings.', 'channel' => 'online', 'request_id' => (string) Str::uuid()];
        $this->postJson($url.'/reply', $reply)->assertOk()->assertJsonPath('delivery', 'online');
        $this->postJson($url.'/reply', $reply)->assertOk();
        $this->getJson(self::API.'/conversation', $this->headers($key))->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.message', $reply['message'])->assertDontSee($admin->name)->assertDontSee($admin->email);
        $this->patchJson($url, ['closed' => true])->assertOk()->assertJsonPath('closed', true);
        $this->postJson($url.'/reply', [...$reply, 'request_id' => (string) Str::uuid()])->assertConflict();
        $next = ['request_id' => (string) Str::uuid(), 'message' => 'Thanks!'];
        $this->postJson(self::API.'/messages', $next, $this->headers($key))->assertOk()->assertJsonPath('closed', false);
        $this->postJson(self::API.'/messages', $next, $this->headers($key))->assertOk();
        $this->postJson($url.'/read', ['through' => $old])->assertOk();
        $this->assertTrue($thread->refresh()->unread);
        $this->assertDatabaseCount('website_messages', 3);
        $this->getJson(self::INBOX.'/threads?filter=unread')->assertJsonCount(1, 'threads');
        $this->getJson(self::INBOX.'/threads?filter=email')->assertJsonCount(0, 'threads');
        $this->getJson(self::INBOX.'/threads?reference='.$thread->reference)->assertJsonCount(1, 'threads');
    }

    public function test_staff_do_not_get_menu_or_any_inbox_access_even_via_direct_url(): void
    {
        $this->withoutVite();
        $this->getJson(self::INBOX.'/threads')->assertRedirect('/login');
        $staff = $this->account('business');
        $this->actingAs($staff);
        $this->get('/settings')->assertOk()->assertDontSee('website-inquiries')->assertSee('notifications');
        foreach (['', '/threads', '/threads/999'] as $path) {
            $this->getJson(self::INBOX.$path)->assertForbidden();
        }
        foreach (['/threads/999/reply', '/threads/999/read', '/mailbox/sync'] as $path) {
            $this->postJson(self::INBOX.$path, [])->assertForbidden();
        }
        $this->postJson(self::INBOX.'/mailbox/connect', [])->assertNotFound();
        $this->patchJson(self::INBOX.'/threads/999', [])->assertForbidden();
        $this->actingAs($this->account('admin'))->get(self::INBOX)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('WebsiteInquiries/Index')->has('nav'))
            ->assertSee('website-inquiries')->assertSee('notifications');
    }

    public function test_foreign_origin_bad_source_spam_and_missing_contact_are_rejected(): void
    {
        $key = bin2hex(random_bytes(32));
        $good = $this->headers($key);
        $this->postJson('/api/inquiries/conversation', $this->quote(), $good)->assertNotFound();
        $this->postJson(self::API.'/conversation', $this->quote(), [...$good, 'Origin' => 'https://attacker.example'])->assertForbidden();
        foreach ([['email' => 'bad'], ['source' => '/contact.html?email=test'], ['channel' => 'email'], ['website' => 'bot'], ['message' => '   '], ['product' => '']] as $invalid) {
            $this->postJson(self::API.'/conversation', [...$this->quote(), ...$invalid], $good)->assertUnprocessable();
        }
        $this->assertDatabaseCount('website_inquiries', 0);
        foreach (range(1, 2) as $i) {
            $this->postJson(self::API.'/conversation', $this->quote(), $this->headers(bin2hex(random_bytes(32))))->assertCreated();
        }
        $this->postJson(self::API.'/conversation', $this->quote(), $good)->assertTooManyRequests();
        $this->assertDatabaseCount('website_inquiries', 2);
    }
}
