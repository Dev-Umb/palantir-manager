<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteInquiry;
use App\Models\WebsiteMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteMailboxTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/admin/website-inquiries';

    private function signIn(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['label' => 'Admin']));
        $this->actingAs($admin);
    }

    public function test_email_is_private_deduplicated_and_only_replies_to_original_sender(): void
    {
        $this->signIn();
        $secret = Str::random(32);
        $out = [];
        $incoming = [
            'uid' => 51, 'email' => 'buyer@example.com', 'name' => 'Buyer', 'subject' => 'RFQ 100',
            'message' => 'Quote <script>untrusted</script>', 'attachments' => ['drawing.pdf'],
            'message_id' => '<request@example.com>',
        ];
        Process::fake(function (PendingProcess $process) use (&$out, $incoming) {
            $input = json_decode($process->input, true);
            $out[] = $input;
            $data = $input['action'] === 'receive' ? ['epoch' => '200', 'messages' => [$incoming]] : [];

            return Process::result(output: json_encode(['ok' => true] + $data));
        });
        $this->postJson(self::PATH.'/mailbox/connect', ['password' => $secret])->assertNotFound()->assertDontSee($secret);
        $this->assertDatabaseCount('website_mailboxes', 0);
        $this->artisan('xyc:sync-website-mail --connect')
            ->expectsQuestion('Feishu sales mailbox app password', $secret)
            ->doesntExpectOutputToContain($secret)
            ->assertSuccessful();
        $this->assertSame('check', $out[0]['action']);
        $this->assertNotSame($secret, DB::table('website_mailboxes')->value('password'));
        $this->assertSame($secret, WebsiteMailbox::sales()->password);
        $this->assertStringNotContainsString($secret, WebsiteMailbox::sales()->toJson());
        $this->postJson(self::PATH.'/mailbox/sync')->assertOk()->assertJsonPath('imported', 1);
        $this->postJson(self::PATH.'/mailbox/sync')->assertOk()->assertJsonPath('imported', 0);
        $this->assertSame(51, $out[2]['cursor']);
        $this->assertDatabaseCount('website_inquiries', 1);
        $thread = WebsiteInquiry::first();
        $this->assertNull($thread->visitor_hash);
        $url = self::PATH.'/threads/'.$thread->id;
        $this->getJson(self::PATH.'/threads?filter=email')->assertJsonPath('threads.0.subject', 'RFQ 100')->assertDontSee($secret);
        $this->getJson($url)->assertJsonPath('messages.0.attachments.0', 'drawing.pdf')->assertJsonPath('messages.0.body', $incoming['message']);
        $message = ['message' => 'Thank you', 'channel' => 'email', 'request_id' => (string) Str::uuid()];
        $this->postJson($url.'/reply', [...$message, 'to' => 'another@example.net'])->assertUnprocessable();
        $this->postJson($url.'/reply', [...$message, 'channel' => 'online'])->assertUnprocessable();
        $this->postJson($url.'/reply', $message)->assertOk()->assertJsonPath('delivery', 'sent');
        $this->postJson($url.'/reply', $message)->assertOk()->assertJsonPath('delivery', 'sent');
        $this->assertCount(4, $out);
        $this->assertSame('buyer@example.com', $out[3]['to']);
        $this->assertSame('<request@example.com>', $out[3]['reply_to']);
        $this->assertDatabaseCount('website_messages', 2);
    }

    public function test_disconnected_or_failed_transport_never_marks_success_or_changes_global_mail(): void
    {
        $this->signIn();
        Process::fake(['*' => Process::result(exitCode: 1)]);
        $this->postJson(self::PATH.'/mailbox/sync')->assertStatus(503);
        $this->artisan('xyc:sync-website-mail --connect')
            ->expectsQuestion('Feishu sales mailbox app password', 'synthetic-only')
            ->doesntExpectOutputToContain('synthetic-only')
            ->assertFailed();
        $this->assertDatabaseCount('website_mailboxes', 0);
        $box = WebsiteMailbox::factory()->create();
        $this->artisan('xyc:sync-website-mail --connect')
            ->expectsQuestion('Feishu sales mailbox app password', 'different')
            ->assertFailed();
        $this->assertSame($box->password, WebsiteMailbox::sales()->password);
        $this->postJson(self::PATH.'/mailbox/sync')->assertStatus(503);
        $this->assertTrue($box->refresh()->sync_failed);
        $thread = WebsiteInquiry::factory()->create(['channel' => 'email', 'contact' => ['email' => 'buyer@example.org'], 'visitor_hash' => null]);
        $this->postJson(self::PATH.'/threads/'.$thread->id.'/reply', [
            'message' => 'test', 'channel' => 'email', 'request_id' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('delivery', 'failed');
        $this->assertSame('array', config('mail.default'));
    }

    public function test_credentials_are_never_accepted_by_http_or_noninteractive_commands(): void
    {
        Process::fake();
        $existing = WebsiteMailbox::factory()->create(['verified_at' => now(), 'cursor' => 91]);
        $secret = $existing->password;
        $this->postJson(self::PATH.'/mailbox/connect', [])->assertNotFound();
        $this->signIn();
        $this->postJson(self::PATH.'/mailbox/connect', ['password' => 'unused'])->assertNotFound();
        $this->artisan('xyc:sync-website-mail --connect --self-test')->assertFailed();
        $this->artisan('xyc:sync-website-mail --connect --no-interaction')->assertFailed();
        $this->artisan('xyc:sync-website-mail --connect')
            ->expectsQuestion('Feishu sales mailbox app password', '')
            ->assertFailed();
        Process::assertNothingRan();
        $this->assertSame($secret, $existing->refresh()->password);
        $this->assertSame(91, $existing->cursor);
        $this->getJson(self::PATH.'/threads')->assertOk()
            ->assertJsonPath('mailbox.verified', true)->assertDontSee($secret)
            ->assertJsonMissingPath('mailbox.password')->assertJsonMissingPath('mailbox.test_hash');
    }

    public function test_only_internal_test_suffix_is_hidden_from_inbox_subjects(): void
    {
        $this->signIn();
        $marker = Str::random(16);
        $subject = WebsiteMailbox::TEST_SUBJECT.' '.$marker;
        $diagnostic = WebsiteInquiry::factory()->create([
            'channel' => 'email', 'visitor_hash' => null,
            'contact' => ['email' => WebsiteMailbox::ADDRESS], 'subject' => $subject,
        ]);
        $this->getJson(self::PATH.'/threads?filter=email')->assertOk()
            ->assertJsonPath('threads.0.subject', WebsiteMailbox::TEST_SUBJECT)->assertDontSee($marker);
        $this->getJson(self::PATH.'/threads/'.$diagnostic->id)->assertOk()
            ->assertJsonPath('subject', WebsiteMailbox::TEST_SUBJECT)->assertDontSee($marker);
        $this->assertSame($subject, $diagnostic->refresh()->subject);
        $other = WebsiteInquiry::factory()->create([
            'channel' => 'email', 'visitor_hash' => null,
            'contact' => ['email' => 'customer@example.org'], 'subject' => $subject,
        ]);
        $this->getJson(self::PATH.'/threads/'.$other->id)->assertOk()->assertJsonPath('subject', $subject);
    }

    public function test_only_successful_self_test_enables_public_mailbox_address(): void
    {
        WebsiteMailbox::factory()->create();
        $subject = null;
        Process::fake(function (PendingProcess $process) use (&$subject) {
            $data = json_decode($process->input, true);
            if ($data['action'] === 'send') {
                $this->assertSame(WebsiteMailbox::ADDRESS, $data['to']);
                $subject = $data['subject'];

                return Process::result(output: '{"ok":true}');
            }

            return Process::result(output: json_encode(['ok' => true, 'epoch' => '123', 'messages' => [
                ['uid' => 123, 'email' => WebsiteMailbox::ADDRESS, 'name' => 'Test', 'subject' => $subject, 'message' => 'test'],
            ]]));
        });
        $this->artisan('xyc:sync-website-mail --self-test')->assertExitCode(0);
        $this->getJson('https://en.xygmb.com/api/inquiries/status')->assertJsonPath('mail', null);
        $this->artisan('xyc:sync-website-mail')->assertExitCode(0);
        $this->getJson('https://en.xygmb.com/api/inquiries/status')->assertJsonPath('mail', WebsiteMailbox::ADDRESS);
        $this->assertNull(WebsiteMailbox::sales()->test_hash);
    }
}
