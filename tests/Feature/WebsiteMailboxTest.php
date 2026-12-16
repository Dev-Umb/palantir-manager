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
        $this->postJson(self::PATH.'/mailbox/connect', ['password' => $secret])->assertOk()->assertDontSee($secret);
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
        $this->postJson(self::PATH.'/mailbox/connect', ['password' => 'synthetic-only'])->assertUnprocessable()->assertDontSee('synthetic-only');
        $this->assertDatabaseCount('website_mailboxes', 0);
        $box = WebsiteMailbox::factory()->create();
        $this->postJson(self::PATH.'/mailbox/connect', ['password' => 'different'])->assertUnprocessable();
        $this->assertSame($box->password, WebsiteMailbox::sales()->password);
        $this->postJson(self::PATH.'/mailbox/sync')->assertStatus(503);
        $this->assertTrue($box->refresh()->sync_failed);
        $thread = WebsiteInquiry::factory()->create(['channel' => 'email', 'contact' => ['email' => 'buyer@example.org'], 'visitor_hash' => null]);
        $this->postJson(self::PATH.'/threads/'.$thread->id.'/reply', [
            'message' => 'test', 'channel' => 'email', 'request_id' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('delivery', 'failed');
        $this->assertSame('array', config('mail.default'));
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
