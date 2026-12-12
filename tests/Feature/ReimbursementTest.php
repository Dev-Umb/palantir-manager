<?php

namespace Tests\Feature;

use App\Actions\ReimbursementBatchService;
use App\Actions\ReimbursementDraftService;
use App\Actions\ReimbursementService;
use App\Http\Controllers\AuthController;
use App\Integrations\Wechat\WechatClient;
use App\Jobs\SendReimbursementWechatNotice;
use App\Models\Permission;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementNotice;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementWorkflow;
use App\Models\Role;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\BusinessFileStorage;
use App\Support\InvoicePdfRecognition;
use App\Support\ReimbursementEvidenceRecognition;
use App\Support\WechatSubscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;
use ZipArchive;

class ReimbursementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $reviewer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        config(['services.business_files.disk' => 'local']);
        $this->owner = $this->person(['submit']);
        $this->reviewer = $this->person();
        $this->admin = $this->person(['manage', 'configure']);
        $this->flow([[$this->reviewer->id]]);
    }

    public function test_pc_applicant_view_hides_oa_but_preserves_json_review_and_cc_contracts(): void
    {
        $input = $this->input();
        $input['cc'] = [$this->reviewer->id];
        $record = $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertCreated()->json('record');
        $this->get('/reimbursements?workspace=approval&scope=all')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Reimbursements/Index')->where('approval_ui', false)->where('can_review', false)
            ->where('filters.workspace', 'application')->where('filters.scope', 'mine')->has('records.data', 1)
            ->where('nav.2.key', 'reimbursements')->where('nav.2.label', '报销申请')
            ->where('nav.2.href', route('reimbursements.index'))
            ->where('nav', fn ($nav) => ! collect($nav)->contains('key', 'reimbursement-approvals')));
        $this->actingAs($this->reviewer)->get('/reimbursements?scope=cc')->assertOk()->assertInertia(fn ($page) => $page
            ->where('filters.scope', 'cc')->has('records.data', 1));
        $this->getJson('/reimbursements?scope=review')->assertOk()->assertJsonPath('records.data.0.id', $record['id'])
            ->assertJsonMissingPath('can_review');
        $this->getJson('/reimbursements/versions/'.$record['id'])->assertJsonPath('record.can_decide', true);
        $this->get('/reimbursements/versions/'.$record['id'])->assertOk()->assertInertia(fn ($page) => $page->where('approval_ui', false));
        $role = Role::firstOrCreate(['name' => 'admin'], ['label' => '管理员']);
        $this->admin->roles()->attach($role);
        $this->actingAs($this->admin)->get('/reimbursements?workspace=approval')->assertOk()->assertInertia(fn ($page) => $page
            ->where('approval_ui', true)->where('can_review', true)->where('filters.workspace', 'approval')->where('filters.scope', 'all')
            ->where('nav.2.label', '报销与审批')->where('nav.2.visible', true));
        $this->get('/reimbursements?scope=mine')->assertInertia(fn ($page) => $page
            ->where('approval_ui', true)->where('filters.scope', 'mine')->has('records.data', 0));
    }

    public function test_pc_form_and_new_manual_draft_reuse_existing_authorization_and_revision_rules(): void
    {
        $this->actingAs($this->reviewer)->get('/reimbursements/create')->assertForbidden();
        $this->actingAs($this->owner)->get('/reimbursements/create')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Reimbursements/Form')->where('draft', null)->where('source', null)->has('types')->has('users'));
        $id = (string) Str::uuid();
        $payload = ['title' => 'PC草稿', 'type' => '其他', 'note' => '', 'items' => [], 'cc' => []];
        $data = ['id' => $id, 'revision' => 0, 'payload' => $payload];
        $this->postJson('/reimbursements/drafts', $data)->assertCreated()->assertJsonPath('draft.revision', 1);
        $this->postJson('/reimbursements/drafts', $data)->assertCreated()->assertJsonPath('draft.revision', 1);
        $this->get('/reimbursements/create?draft='.$id)->assertOk()->assertInertia(fn ($page) => $page->where('draft.id', $id));
        $this->actingAs($this->reviewer)->get('/reimbursements/create?draft='.$id)->assertForbidden();
        $other = $this->person(['submit']);
        $this->actingAs($other)->get('/reimbursements/create?draft='.$id)->assertForbidden();
        $this->actingAs($this->owner)->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => [...$payload, 'note' => '小程序修改']])->assertOk();
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => [...$payload, 'note' => 'PC旧修改']])->assertConflict();
        $this->get('/reimbursements/create?draft='.$id)->assertInertia(fn ($page) => $page->where('draft.payload.note', '小程序修改'));
        $this->assertSame(0, ReimbursementVersion::count());
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        ReimbursementDraft::whereKey($id)->update(['batch_id' => $batch->id]);
        $this->get('/reimbursements/create?draft='.$id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('draft.batch_id', $batch->id)->where('draft.payload.note', '小程序修改'));
        $this->get('/reimbursements/drafts/'.$id)->assertOk()->assertInertia(fn ($page) => $page->where('can_submit', true));
        $this->owner->roles()->detach();
        $this->actingAs($this->owner->fresh())->get('/reimbursements/drafts/'.$id)->assertInertia(fn ($page) => $page
            ->where('can_submit', false)->where('draft.id', $id));
        $this->get('/reimbursements/drafts')->assertInertia(fn ($page) => $page->where('can_submit', false));
        $this->get('/reimbursements/create?draft='.$id)->assertForbidden();
    }

    public function test_pc_recognized_draft_preserves_multi_ticket_sources_on_edit_upload_and_submit(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $original = $this->input()['items'][0]['attachments'][0];
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $original]);
        $service = app(ReimbursementBatchService::class);
        $service->recordRecognition($file, $file->upload, [
            'status' => 'completed', 'issues' => [],
            'items' => array_map(fn (int $page): array => [
                'type' => '加油费', 'id' => $page.'-1', 'page' => $page, 'region' => '整页',
                'category' => '加油费', 'kind' => 'invoice', 'voucher_label' => '电子发票',
                'description' => "95号车用汽油\n凭证号码：1234567890123456789".$page, 'amount' => '10.00',
            ], [1, 2]),
        ]);
        $service->finish($batch);
        $draft = ReimbursementDraft::sole();
        $url = '/reimbursements/drafts/'.$draft->id;
        $edit = '/reimbursements/create?draft='.$draft->id;
        $this->actingAs($this->person(['submit']))->get($edit)->assertForbidden();
        $this->get($url.'/files/'.$original)->assertForbidden();
        $this->actingAs($this->owner)->get('/reimbursements/drafts')->assertInertia(fn ($page) => $page
            ->where('can_submit', true)->where('records.data.0.unread', true));
        $this->getJson('/reimbursements/drafts')->assertJsonMissingPath('can_submit')->assertJsonPath('unread_drafts', 1);
        $this->assertNull($draft->fresh()->viewed_at);
        $this->travel(1)->minute();
        $this->get($edit)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Reimbursements/Form')->where('draft.unread', false)->where('draft.batch_id', $batch->id)
            ->where('categories', config('reimbursements.categories'))->where('voucher_labels', config('reimbursements.voucher_labels'))
            ->where('max_items', config('reimbursements.max_items'))->where('draft.revision', $draft->revision)
            ->where('draft.payload.items.0.description', $draft->payload['items'][0]['description'])
            ->where('draft.payload.items.1.evidence_source.candidate_id', '2-1')
            ->where('draft.payload.items.1.attachments.0.id', $original));
        $this->assertNotNull($draft->fresh()->viewed_at);
        $this->getJson('/reimbursements/drafts')->assertJsonPath('unread_drafts', 0);
        $this->assertTrue($draft->fresh()->updated_at->equalTo($draft->updated_at));
        $this->getJson($url)->assertJsonPath('draft.unread', false)->assertJsonMissingPath('can_submit');
        $this->get($url.'/files/'.$original)->assertOk();

        $payload = [...$draft->payload, 'note' => '项目出差', 'cc' => [$this->admin->id]];
        $payload['items'][0]['amount'] = '12.34';
        $payload['items'][1]['payment_date'] = '2026-12-07';
        $saved = $this->putJson($url, ['payload' => $payload, 'revision' => $draft->revision])->assertOk()->json('draft');
        $this->putJson($url, ['payload' => $draft->payload, 'revision' => $draft->revision])->assertConflict();
        $this->deleteJson($url, ['revision' => $draft->revision])->assertConflict();
        $context = ['id' => $draft->id, 'operation' => (string) Str::uuid(), 'item' => 1, 'payload' => $payload];
        $upload = fn (int $revision): TestResponse => $this->postJson('/reimbursements/uploads', [
            'draft_context' => json_encode([...$context, 'revision' => $revision], JSON_THROW_ON_ERROR),
            'file' => UploadedFile::fake()->createWithContent('supplement.pdf', "%PDF-1.4\nreceipt"),
        ]);
        $upload($draft->revision)->assertConflict();
        $uploaded = $upload($saved['revision'])->assertCreated()
            ->assertJsonPath('draft.payload.items.1.attachments.1.evidence_status', null)
            ->assertJsonPath('draft.payload.items.1.payment_date', '2026-12-07')->json();
        $upload($saved['revision'])->assertCreated()->assertJsonPath('file.id', $uploaded['file']['id']);
        $payload['items'][1]['attachments'][] = $uploaded['file']['id'];
        $this->assertEquals($payload, $draft->fresh()->payload);
        $this->get($edit)->assertInertia(fn ($page) => $page->where('draft.payload.items.0.amount', '12.34')
            ->has('draft.payload.items.1.attachments', 2));
        $submission = [...$payload, 'draft_id' => $draft->id, 'draft_revision' => $uploaded['draft']['revision'],
            'batch_review_confirmed' => true, 'submission_key' => (string) Str::uuid()];
        $this->postJson('/reimbursements', [...$submission, 'draft_revision' => $saved['revision']])->assertConflict();
        $this->postJson('/reimbursements', [...$submission, 'manual_submission' => true])->assertUnprocessable();
        $this->postJson('/reimbursements', [...$submission, 'title' => ''])->assertUnprocessable()->assertJsonValidationErrors('title');
        $record = $this->submit($submission);
        $this->assertSame($record['id'], $this->submit($submission)['id']);
        $this->assertSame(2234, $record['total_cents']);
        $this->assertSame(['1-1', '2-1'], array_column(array_column($record['items'], 'evidence_source'), 'candidate_id'));
        $this->assertSame([$original, $uploaded['file']['id']], array_column($record['items'][1]['attachments'], 'id'));
        foreach (['description', 'category', 'kind', 'voucher_label', 'payment_date'] as $field) {
            $this->assertSame($payload['items'][1][$field], $record['items'][1][$field]);
        }
        $this->assertSame($record['id'], $draft->fresh()->version_id);
        $this->get($edit)->assertConflict();
    }

    public function test_pc_failed_original_requires_review_and_can_be_reused_after_rejection(): void
    {
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id, 'status' => 'processing']);
        $original = $this->input()['items'][0]['attachments'][0];
        ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $original, 'status' => 'failed']);
        app(ReimbursementBatchService::class)->finish($batch);
        $draft = ReimbursementDraft::sole();
        $this->actingAs($this->owner)->get('/reimbursements/create?draft='.$draft->id)->assertInertia(fn ($page) => $page
            ->where('draft.batch_pending_review', 1)->where('draft.payload.items.0.attachments.0.evidence_status', 'attention')
            ->where('draft.payload.items.0.attachments.0.id', $original));
        $payload = [...$draft->payload, 'note' => '出差打车'];
        $payload['items'][0]['description'] = '出租车';
        $payload['items'][0]['amount'] = '26.50';
        $payload['items'][0]['kind'] = 'receipt';
        $payload['items'][0]['voucher_label'] = '纸质收据';
        $revision = $this->putJson('/reimbursements/drafts/'.$draft->id, [
            'payload' => $payload, 'revision' => $draft->revision,
        ])->assertOk()->json('draft.revision');
        $submission = [...$payload, 'draft_id' => $draft->id, 'draft_revision' => $revision,
            'batch_review_confirmed' => true, 'submission_key' => (string) Str::uuid()];
        $this->postJson('/reimbursements', $submission)->assertUnprocessable()->assertJsonValidationErrors('items.0.attachments');
        $this->postJson('/reimbursements/uploads/'.$original.'/evidence/review')->assertOk();
        $first = $this->submit($submission);
        $this->decision($this->reviewer, $first, 'reject', note: '请补充用途')->assertOk();
        $this->actingAs($this->owner)->get('/reimbursements/create?version='.$first['id'])->assertInertia(fn ($page) => $page
            ->where('source.status', 'rejected')->where('source.items.0.attachments.0.id', $original));
        $this->postJson('/reimbursements', [...$payload, 'manual_submission' => true, 'submission_key' => (string) Str::uuid()])
            ->assertUnprocessable();
        $next = [...$payload, 'reimbursement_id' => $first['reimbursement_id'], 'expected_version' => 1, 'note' => '拜访客户打车'];
        $id = (string) Str::uuid();
        $this->postJson('/reimbursements/drafts', ['id' => $id, 'payload' => $next, 'revision' => 0])->assertCreated();
        $this->get('/reimbursements/create?draft='.$id)->assertInertia(fn ($page) => $page
            ->where('draft.source_status', 'rejected')->where('draft.payload.items.0.attachments.0.evidence_status', 'reviewed'));
        $this->postJson('/reimbursements', [...$next, 'manual_submission' => true, 'submission_key' => (string) Str::uuid(),
            'draft_id' => $id, 'draft_revision' => 1])->assertCreated()->assertJsonPath('record.number', 2)
            ->assertJsonPath('record.items.0.attachments.0.id', $original)->assertJsonPath('record.items.0.voucher_label', '纸质收据');
        $this->getJson($first['url'])->assertJsonPath('record.status', 'rejected')->assertJsonPath('record.note', $payload['note']);
    }

    public function test_pc_rejected_form_preserves_source_and_existing_non_admin_approval_flow(): void
    {
        $input = $this->input();
        $record = $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertCreated()->json('record');
        $url = '/reimbursements/create?version='.$record['id'];
        $this->get($url)->assertConflict();
        $this->actingAs($this->reviewer)->postJson($record['url'].'/decision', ['node_index' => 0, 'decision' => 'reject', 'note' => '补充说明'])->assertOk();
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Reimbursements/Form')->where('source.id', $record['id'])->where('source.can_resubmit', true)
            ->where('source.items.0.attachments.0.id', $input['items'][0]['attachments'][0]));
        $other = $this->person(['submit']);
        $this->actingAs($other)->get($url)->assertForbidden();
        $next = [...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1];
        $this->actingAs($this->owner)->postJson('/reimbursements', $next)->assertCreated()->assertJsonPath('record.number', 2)->assertJsonPath('record.node_index', 0);
        $this->get($url)->assertConflict();
        $this->assertSame('rejected', ReimbursementVersion::findOrFail($record['id'])->status);
    }

    public function test_submission_notifies_finance_once_and_respects_existing_cc_and_cashier_triggers(): void
    {
        $finance = Role::firstOrCreate(['name' => 'finance'], ['label' => '财务']);
        $cashier = Role::firstOrCreate(['name' => 'cashier'], ['label' => '出纳']);
        $accountant = $this->person();
        $additional = $this->person();
        $dualRole = $this->person();
        $fixed = $this->person();
        $finance->users()->attach([$accountant->id, $additional->id, $dualRole->id]);
        $dualRole->roles()->attach($cashier);
        $this->flow([[$this->reviewer->id], [$this->admin->id]], cc: [$fixed->id, $additional->id], triggers: ['node:0']);
        $this->actingAs($this->owner)->get('/reimbursements/create')->assertInertia(fn ($page) => $page
            ->has('finance_cc', 2)->where('finance_cc.0.id', $accountant->id));

        $input = [...$this->input(), 'cc' => [$additional->id]];
        $record = $this->submit($input);
        $this->assertSame([$accountant->id, $additional->id], array_column($record['flow']['finance_cc'], 'id'));
        $this->assertSame([$additional->id], array_column($record['cc'], 'id'));
        $this->assertSame($record['id'], $this->submit($input)['id']);
        $this->assertSame(2, ReimbursementNotice::where('event', 'cc:submitted')->count());
        $this->actingAs($fixed)->getJson($record['url'])->assertForbidden();
        $this->actingAs($accountant)->getJson('/reimbursements?scope=cc')->assertJsonPath('records.data.0.id', $record['id']);
        $this->get($record['items'][0]['attachments'][0]['preview_url'])->assertOk();
        $this->getJson('/reimbursements?scope=all')->assertForbidden();
        $this->decision($accountant, $record)->assertForbidden();
        $this->postJson($record['url'].'/withdraw')->assertForbidden();
        $this->decision($this->reviewer, $record)->assertOk();
        $this->actingAs($fixed)->getJson($record['url'])->assertOk();
        $this->assertSame(0, ReimbursementNotice::where('user_id', $dualRole->id)->count());
        $this->decision($this->admin, $record, node: 1)->assertOk();
        $this->assertSame(['cc:approved'], ReimbursementNotice::where('user_id', $dualRole->id)->pluck('event')->all());
        $this->assertSame(['cc:submitted'], ReimbursementNotice::where('user_id', $accountant->id)->pluck('event')->all());
        $this->assertSame(['cc:submitted', 'cc:node:0', 'cc:approved'], ReimbursementNotice::where('user_id', $additional->id)->orderBy('id')->pluck('event')->all());
    }

    public function test_finance_cc_is_resolved_per_version_and_skips_unavailable_and_restricted_accounts(): void
    {
        $finance = Role::firstOrCreate(['name' => 'finance'], ['label' => '财务']);
        $operator = $this->person();
        $operator->roles()->attach(Role::firstOrCreate(['name' => 'timebook_operator'], ['label' => '计工']));
        $deleted = $this->person();
        $old = $this->person();
        $new = $this->person();
        $finance->users()->attach([$operator->id, $deleted->id, $old->id]);
        $deleted->delete();
        $this->actingAs($this->owner)->getJson('/reimbursements/options')
            ->assertJsonPath('finance_cc', [['id' => $old->id, 'name' => $old->name]])
            ->assertJsonStructure(['users', 'types', 'capabilities']);
        $input = $this->input();
        $first = $this->submit($input);
        $this->assertSame([$old->id], array_column($first['flow']['finance_cc'], 'id'));
        $this->decision($this->reviewer, $first, 'reject', note: '补充材料')->assertOk();
        $this->assertSame(['cc:submitted'], ReimbursementNotice::where('user_id', $old->id)->pluck('event')->all());
        $finance->users()->sync([$operator->id, $deleted->id, $new->id]);
        $this->assertSame($first['flow'], $this->submit($input)['flow']);
        $next = $this->submit([...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $first['reimbursement_id'], 'expected_version' => 1]);
        $this->assertSame([$new->id], array_column($next['flow']['finance_cc'], 'id'));
        $this->actingAs($old)->getJson($first['url'])->assertOk();
        $this->getJson($next['url'])->assertForbidden();
        $this->actingAs($new)->getJson($next['url'])->assertOk();
        $this->getJson($first['url'])->assertForbidden();
        $this->actingAs($this->owner)->getJson('/reimbursements/options')->assertJsonPath('finance_cc.0.id', $new->id);
        $finance->users()->detach($new->id);
        $this->getJson('/reimbursements/options')->assertJsonPath('finance_cc', []);
        $this->assertSame([], $this->submit($this->input())['flow']['finance_cc']);
        $this->assertSame(0, ReimbursementNotice::whereIn('user_id', [$operator->id, $deleted->id])->count());
    }

    public function test_cashier_reads_all_and_receives_only_final_approval_notice(): void
    {
        $this->artisan('reimbursements:install-permissions')->assertSuccessful();
        $cashier = User::factory()->create();
        $cashier->roles()->attach(Role::where('name', 'cashier')->firstOrFail());
        $last = $this->person();
        $this->flow([[$this->reviewer->id], [$last->id]]);
        $input = $this->input();
        $input['cc'] = [$cashier->id];
        $record = $this->submit($input);
        $this->assertSame(0, ReimbursementNotice::where('user_id', $cashier->id)->count());
        $this->actingAs($cashier)->get('/reimbursements?workspace=approval')->assertOk()->assertInertia(fn ($page) => $page
            ->where('approval_ui', true)->where('can_review', false)->where('filters.scope', 'all')->has('records.data', 1)
            ->where('capabilities.submit', false)->where('capabilities.configure', false));
        $this->decision($cashier, $record)->assertForbidden();
        $this->actingAs($cashier)->postJson('/reimbursements', $input)->assertForbidden();
        $this->putJson('/reimbursements/workflow', [])->assertForbidden();
        $this->assertSame(route('reimbursements.index', ['workspace' => 'approval']), app(AuthController::class)->loginFallback($cashier));
        $this->decision($this->reviewer, $record)->assertOk();
        $this->assertSame(0, ReimbursementNotice::where('user_id', $cashier->id)->count());
        $this->decision($last, $record, node: 1)->assertOk();
        $this->assertSame(1, ReimbursementNotice::where('user_id', $cashier->id)->where('event', 'cc:approved')->count());
        $this->decision($last, $record, node: 1)->assertConflict();
        $this->assertSame(1, ReimbursementNotice::where('user_id', $cashier->id)->count());
        $this->actingAs($cashier)->getJson($record['url'])->assertOk()->assertJsonPath('record.can_decide', false);
    }

    public function test_cashier_is_not_an_approver_even_if_assigned_and_receives_no_rejection_notice(): void
    {
        $this->artisan('reimbursements:install-permissions')->assertSuccessful();
        $cashier = User::factory()->create();
        $cashier->roles()->attach(Role::where('name', 'cashier')->firstOrFail());
        $this->flow([[$cashier->id, $this->reviewer->id]]);
        $record = $this->submit($this->input());
        $this->assertFalse(app(ReimbursementService::class)->canDecide($cashier, ReimbursementVersion::findOrFail($record['id'])));
        $this->decision($cashier, $record)->assertForbidden();
        $this->decision($this->reviewer, $record, 'reject', note: '需补充附件')->assertOk();
        $this->assertSame(0, ReimbursementNotice::where('user_id', $cashier->id)->count());
    }

    private function person(array $permissions = []): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'test-'.$user->id, 'label' => '测试']);
        foreach ($permissions as $action) {
            $permission = Permission::firstOrCreate(['key' => 'reimbursements.'.$action], ['module' => 'reimbursements', 'action' => $action, 'label' => $action]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user->roles()->attach($role);

        return $user;
    }

    public function test_draft_delete_is_owner_only_revision_checked_and_preserves_files_and_other_drafts(): void
    {
        $input = $this->input();
        $payload = array_intersect_key($input, array_flip(['title', 'type', 'note', 'items', 'cc']));
        $service = app(ReimbursementDraftService::class);
        $draft = $service->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => $payload], true);
        $otherPayload = $payload;
        $otherPayload['items'][0]['attachments'] = [];
        $other = $service->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => $otherPayload], true);
        $url = '/reimbursements/drafts/'.$draft->id;
        $this->actingAs($this->admin)->deleteJson($url, ['revision' => 1])->assertForbidden();
        $this->actingAs($this->owner)->deleteJson($url, ['revision' => 2])->assertConflict();
        $this->deleteJson($url, [])->assertUnprocessable();
        $this->getJson($url)->assertOk();
        $this->deleteJson($url, ['revision' => 1])->assertOk();
        $this->assertSoftDeleted('reimbursement_drafts', ['id' => $draft->id]);
        $this->getJson($url)->assertNotFound();
        $this->deleteJson($url, ['revision' => 1])->assertNotFound();
        $this->putJson($url, ['revision' => 1, 'payload' => $payload])->assertConflict();
        $this->postJson('/reimbursements', [...$input, 'draft_id' => $draft->id, 'draft_revision' => 1])->assertNotFound();
        $context = ['id' => $draft->id, 'revision' => 0, 'operation' => (string) Str::uuid(), 'item' => 0, 'payload' => $otherPayload];
        $this->postJson('/reimbursements/uploads', ['draft_context' => json_encode($context), 'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\ninvoice")])->assertConflict();
        $this->getJson('/reimbursements/drafts')->assertJsonCount(1, 'records.data')->assertJsonPath('records.data.0.id', $other->id);
        $this->putJson('/reimbursements/drafts/'.$other->id, ['revision' => 1, 'payload' => $otherPayload])->assertOk();
        $this->assertSame(1, ReimbursementUpload::count());
        $file = StoredAttachment::findOrFail(ReimbursementUpload::firstOrFail()->stored_attachment_id);
        Storage::disk($file->disk)->assertExists($file->object_key);
        $this->assertSame(0, ReimbursementVersion::count());
    }

    public function test_pdf_upload_atomically_saves_incomplete_draft_and_retry_does_not_duplicate(): void
    {
        $id = (string) Str::uuid();
        $context = ['id' => $id, 'operation' => (string) Str::uuid(), 'revision' => 0, 'item' => 0, 'payload' => ['title' => '', 'type' => '其他', 'note' => '', 'cc' => [], 'items' => [['description' => '', 'amount' => '1.', 'invoice_date' => null, 'attachments' => []]]]];
        $upload = fn () => $this->actingAs($this->owner)->postJson('/reimbursements/uploads', ['draft_context' => json_encode($context), 'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\ninvoice")]);
        $first = $upload()->assertCreated()->json();
        $this->assertSame($id, $first['draft']['id']);
        $this->assertSame('1.', $first['draft']['payload']['items'][0]['amount']);
        $upload()->assertCreated()->assertJsonPath('file.id', $first['file']['id']);
        $this->assertSame(1, ReimbursementUpload::count());
        $this->assertSame(0, ReimbursementVersion::count());
        $this->assertSame(0, ReimbursementNotice::count());
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts')->assertJsonCount(1, 'records.data');
        $this->getJson('/reimbursements')->assertJsonPath('pending_count', 0);
        $this->get('/reimbursements/drafts/'.$id.'/files/'.$first['file']['id'])->assertOk();
        $this->actingAs($this->admin)->getJson('/reimbursements/drafts/'.$id)->assertForbidden();
        $this->get('/reimbursements/drafts/'.$id.'/files/'.$first['file']['id'])->assertForbidden();
        $this->getJson('/reimbursements/drafts')->assertJsonCount(0, 'records.data');
    }

    public function test_draft_revision_preserves_newer_edits_and_submission_consumes_only_after_success(): void
    {
        $input = $this->input();
        $payload = array_intersect_key($input, array_flip(['title', 'type', 'note', 'items', 'cc']));
        $id = (string) Str::uuid();
        $service = app(ReimbursementDraftService::class);
        $draft = $service->save($this->owner, $id, ['revision' => 0, 'payload' => $payload], true);
        $payload['title'] = '新标题';
        $this->actingAs($this->owner)->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => $payload])->assertOk()->assertJsonPath('draft.revision', 2);
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => $payload])->assertOk()->assertJsonPath('draft.revision', 2);
        $older = $payload;
        $older['title'] = '旧页面';
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => 1, 'payload' => $older])->assertConflict();
        $this->actingAs($this->reviewer)->putJson('/reimbursements/drafts/'.$id, ['revision' => 2, 'payload' => $older])->assertForbidden();
        $input = [...$input, 'title' => '新标题', 'draft_id' => $id, 'draft_revision' => 2];
        $this->actingAs($this->owner)->postJson('/reimbursements', [...$input, 'note' => ''])->assertUnprocessable();
        $this->getJson('/reimbursements/drafts/'.$id)->assertOk();
        $record = $this->submit($input);
        $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertCreated()->assertJsonPath('record.id', $record['id']);
        $this->getJson('/reimbursements/drafts')->assertJsonCount(0, 'records.data');
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => 2, 'payload' => $payload])->assertConflict();
        $this->deleteJson('/reimbursements/drafts/'.$id, ['revision' => 2])->assertConflict();
        $this->assertSame(1, ReimbursementVersion::count());
    }

    public function test_drafts_reject_foreign_attachments_and_preserve_multiple_drafts(): void
    {
        $input = $this->input();
        $payload = array_intersect_key($input, array_flip(['title', 'type', 'note', 'items', 'cc']));
        $service = app(ReimbursementDraftService::class);
        $first = $service->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => $payload], true);
        $payload['items'][0]['attachments'] = [];
        $second = $service->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => $payload], true);
        $payload['items'][0]['attachments'] = $input['items'][0]['attachments'];
        $this->actingAs($this->owner)->putJson('/reimbursements/drafts/'.$second->id, ['revision' => 1, 'payload' => $payload])->assertUnprocessable();
        $this->getJson('/reimbursements/drafts')->assertJsonCount(2, 'records.data');
        $this->postJson('/reimbursements', $input)->assertUnprocessable();
    }

    public function test_draft_upload_conflict_rolls_back_and_rejected_versions_can_be_drafted_again(): void
    {
        $input = $this->input();
        $payload = array_intersect_key($input, array_flip(['title', 'type', 'note', 'items', 'cc']));
        $service = app(ReimbursementDraftService::class);
        $id = (string) Str::uuid();
        $service->save($this->owner, $id, ['revision' => 0, 'payload' => $payload], true);
        $context = ['id' => $id, 'revision' => 0, 'operation' => (string) Str::uuid(), 'item' => 0, 'payload' => $payload];
        $this->actingAs($this->owner)->postJson('/reimbursements/uploads', ['draft_context' => json_encode($context), 'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\ninvoice")])->assertConflict();
        $this->assertSame(1, ReimbursementUpload::count());
        $record = $this->submit([...$input, 'draft_id' => $id, 'draft_revision' => 1]);
        $this->decision($this->reviewer, $record, 'reject', note: '补充')->assertOk();
        $source = ['reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1];
        $next = $service->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => [...$payload, ...$source]], true);
        $this->actingAs($this->owner)->getJson('/reimbursements/drafts/'.$next->id)->assertOk()->assertJsonPath('draft.source_version_id', $record['id']);
        $result = $this->submit([...$input, ...$source, 'submission_key' => (string) Str::uuid(), 'draft_id' => $next->id, 'draft_revision' => 1]);
        $this->assertSame(2, $result['number']);
        $this->assertSame($record['items'][0]['attachments'][0]['id'], $result['items'][0]['attachments'][0]['id']);
    }

    public function test_invoice_date_is_validated_and_preserved_with_historical_attachments(): void
    {
        $input = $this->input();
        foreach (['2026-02-30', '29/10/2026', '2026-1-01', 'invalid'] as $date) {
            $input['items'][0]['invoice_date'] = $date;
            $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertUnprocessable()->assertJsonValidationErrors('items.0.invoice_date');
        }
        $input['items'][0]['invoice_date'] = '2026-10-29';
        $extra = $this->input();
        $input['items'][0]['attachments'][] = $extra['items'][0]['attachments'][0];
        $record = $this->submit($input);
        $this->assertSame('2026-10-29', $record['items'][0]['invoice_date']);
        $this->assertCount(2, $record['items'][0]['attachments']);
        $this->decision($this->reviewer, $record, 'reject', note: '补充说明')->assertOk();
        $input = [...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1];
        $input['items'][0]['invoice_date'] = '2026-10-28';
        $next = $this->submit($input);
        $this->assertSame('2026-10-28', $next['items'][0]['invoice_date']);
        $this->assertCount(2, $next['items'][0]['attachments']);
        $this->assertSame(10, $next['items'][0]['cents']);
        $this->actingAs($this->owner)->getJson($record['url'])->assertJsonPath('record.items.0.invoice_date', '2026-10-29');
        $legacy = $this->submit($this->input());
        $this->assertNull($legacy['items'][0]['invoice_date']);
    }

    public function test_upload_accepts_100_mib_and_rejects_larger_files(): void
    {
        $pdf = fn (int $kb) => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\ninvoice")->size($kb);
        $this->actingAs($this->owner)->postJson('/reimbursements/uploads', ['file' => $pdf(102400)])->assertCreated();
        $this->postJson('/reimbursements/uploads', ['file' => $pdf(102401)])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_upload_timing_contains_only_stage_metrics_and_keeps_private_file(): void
    {
        Log::spy();
        $response = $this->actingAs($this->owner)->postJson('/reimbursements/uploads', ['file' => UploadedFile::fake()->image('private-invoice.png')])->assertCreated();
        $timing = $response->json('timing');
        $this->assertEqualsCanonicalizing(['trace', 'server_ms', 'storage_write', 'storage_verify'], array_keys($timing));
        $this->assertTrue(Str::isUuid($timing['trace']));
        $this->assertGreaterThanOrEqual(0, $timing['storage_write']);
        $this->assertGreaterThanOrEqual(0, $timing['storage_verify']);
        Log::shouldHaveReceived('info')->withArgs(function ($message, $context): bool {
            $this->assertSame(['trace', 'stage', 'bytes', 'duration_ms', 'success'], array_keys($context));

            return $message === 'reimbursement.invoice_timing' && $context['success'];
        })->twice();
        $stored = StoredAttachment::firstOrFail();
        $this->assertSame(hash('sha256', Storage::disk('local')->get($stored->object_key)), $stored->sha256);
        $this->assertDatabaseHas('reimbursement_uploads', ['id' => $response->json('file.id'), 'user_id' => $this->owner->id]);
    }

    public function test_administrator_inbox_filters_before_pagination_without_changing_review_scope(): void
    {
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['label' => '管理员']));
        $flow = ['nodes' => [['name' => '审批', 'mode' => 'all', 'people' => [['id' => $this->admin->id, 'name' => '管理员'], ['id' => $this->reviewer->id, 'name' => '审批人']]]], 'cc' => [], 'triggers' => []];
        $make = function (array $attributes = []) use ($flow): ReimbursementVersion {
            $version = ReimbursementVersion::factory()->create([...['status' => 'pending', 'flow' => $flow], ...$attributes]);
            DB::table('reimbursement_access')->insert(['version_id' => $version->id, 'user_id' => $this->admin->id, 'kind' => 'approver']);

            return $version;
        };
        $eligible = collect(range(1, 21))->map(fn () => $make());
        $make(['decisions' => [['node' => 0, 'user_id' => $this->admin->id, 'name' => '管理员', 'decision' => 'approve', 'note' => '']]]);
        $make(['flow' => [...$flow, 'nodes' => [['name' => '前置', 'mode' => 'any', 'people' => [['id' => $this->reviewer->id, 'name' => '审批人']]], ...$flow['nodes']]]]);
        $make(['status' => 'approved']);
        $historical = $make();
        DB::table('reimbursements')->where('id', $historical->reimbursement_id)->update(['latest_version' => 2]);
        $deleted = $this->person();
        $make(['flow' => [...$flow, 'nodes' => [['name' => '失效会签', 'mode' => 'all', 'people' => [['id' => $this->admin->id, 'name' => '管理员'], ['id' => $deleted->id, 'name' => '失效人员']]]]]]);
        $deleted->delete();
        $this->actingAs($this->admin)->getJson('/reimbursements/approvals')->assertOk()->assertJsonPath('records.total', 21)->assertJsonCount(20, 'records.data')->assertJsonPath('records.data.0.id', $eligible->last()->id);
        $this->getJson('/reimbursements/approvals?page=2')->assertOk()->assertJsonCount(1, 'records.data')->assertJsonPath('records.data.0.id', $eligible->first()->id);
        $this->getJson('/reimbursements?scope=review&status=pending')->assertOk()->assertJsonPath('records.total', 24)->assertJsonPath('pending_count', 24);
        $this->getJson('/reimbursements/approvals?page=0')->assertUnprocessable();
        $this->actingAs($this->reviewer)->getJson('/reimbursements/approvals')->assertForbidden();
        $this->actingAs($this->owner)->getJson('/reimbursements?scope=mine')->assertOk();
    }

    public function test_admin_inbox_tracks_decisions_and_preserves_assigned_non_admin_pc_approval(): void
    {
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['label' => '管理员']));
        $this->flow([[$this->admin->id, $this->reviewer->id]], 'all');
        $record = $this->submit($this->input());
        $this->actingAs($this->admin)->getJson('/reimbursements/approvals')->assertJsonPath('records.total', 1);
        $this->decision($this->admin, $record, 'reject')->assertUnprocessable();
        $this->decision($this->admin, $record)->assertOk()->assertJsonPath('record.status', 'pending');
        $this->getJson('/reimbursements/approvals')->assertJsonPath('records.total', 0);
        $this->decision($this->admin, $record)->assertForbidden();
        $this->decision($this->reviewer, $record)->assertOk()->assertJsonPath('record.status', 'approved');
        $this->flow([[$this->reviewer->id]]);
        $other = $this->submit($this->input());
        $this->actingAs($this->admin)->getJson('/reimbursements/approvals')->assertJsonPath('records.total', 0);
        $this->decision($this->admin, $other)->assertForbidden();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'timebook_operator'], ['label' => '工日簿']));
        $this->actingAs($this->admin->fresh())->getJson('/reimbursements/approvals')->assertForbidden();
    }

    public function test_completed_approvals_only_list_assigned_final_versions_even_after_resubmission(): void
    {
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['label' => '管理员']));
        $this->flow([[$this->admin->id]]);
        $input = $this->input();
        $old = $this->submit($input);
        $this->decision($this->admin, $old, 'reject', note: '补票')->assertOk();
        $next = $this->submit([...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $old['reimbursement_id'], 'expected_version' => 1]);
        $this->decision($this->admin, $next)->assertOk();
        $withdrawn = $this->submit($this->input());
        $this->postJson($withdrawn['url'].'/withdraw')->assertOk();
        $pending = $this->submit($this->input());
        $this->flow([[$this->reviewer->id]]);
        $other = $this->submit([...$this->input(), 'cc' => [$this->admin->id]]);
        $this->decision($this->reviewer, $other)->assertOk();

        $url = '/reimbursements/approvals?scope=completed';
        $this->getJson($url)->assertForbidden();
        $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('records.total', 2)
            ->assertJsonPath('records.data.0.id', $next['id'])->assertJsonPath('records.data.0.can_decide', false)
            ->assertJsonPath('records.data.1.id', $old['id'])->assertJsonPath('records.data.1.decisions.0.note', '补票');
        $this->getJson($url.'&page=2')->assertJsonPath('records.total', 2)->assertJsonCount(0, 'records.data');
        $this->getJson('/reimbursements/approvals')->assertJsonPath('records.total', 1)->assertJsonPath('records.data.0.id', $pending['id']);
        $this->get($old['items'][0]['attachments'][0]['preview_url'])->assertOk();
        $this->decision($this->admin, $old)->assertConflict();
    }

    public function test_invoice_recognition_is_owner_scoped_cached_and_does_not_submit(): void
    {
        $input = $this->input();
        $upload = $input['items'][0]['attachments'][0];
        $result = ['status' => 'recognized', 'fields' => ['total_cents' => 11300], 'warnings' => []];
        $this->mock(InvoicePdfRecognition::class)->shouldReceive('recognize')->once()->andReturn($result);
        $this->actingAs($this->reviewer)->postJson('/reimbursements/uploads/'.$upload.'/recognize')->assertForbidden();
        $other = $this->person(['submit']);
        $this->actingAs($other)->postJson('/reimbursements/uploads/'.$upload.'/recognize')->assertNotFound();
        $this->actingAs($this->owner)->postJson('/reimbursements/uploads/'.$upload.'/recognize')->assertOk()->assertJsonPath('fields.total_cents', 11300);
        $this->postJson('/reimbursements/uploads/'.$upload.'/recognize')->assertOk();
        $this->assertDatabaseCount('reimbursement_versions', 0);
        $this->assertDatabaseHas('reimbursement_uploads', ['id' => $upload]);
    }

    public function test_invoice_recognition_failure_keeps_attachment_and_manual_submission(): void
    {
        $input = $this->input();
        $upload = $input['items'][0]['attachments'][0];
        $this->mock(InvoicePdfRecognition::class)->shouldReceive('recognize')->once()->andThrow(new \RuntimeException('timeout'));
        $this->actingAs($this->owner)->postJson('/reimbursements/uploads/'.$upload.'/recognize')->assertUnprocessable();
        $this->postJson('/reimbursements', $input)->assertCreated();
        $this->assertDatabaseHas('reimbursement_uploads', ['id' => $upload]);
    }

    private function flow(array $groups, string $mode = 'any', array $cc = [], array $triggers = []): void
    {
        ReimbursementWorkflow::findOrFail(1)->update(['definition' => ['nodes' => array_map(fn ($ids) => ['name' => '审批', 'mode' => $mode, 'people' => $ids], $groups), 'cc' => $cc, 'triggers' => $triggers]]);
    }

    public function test_evidence_failures_block_submission_until_explicit_manual_resolution(): void
    {
        $input = $this->input();
        $id = $input['items'][0]['attachments'][0];
        foreach (['queued', 'processing', 'attention', 'failed'] as $status) {
            ReimbursementUpload::findOrFail($id)->forceFill(['evidence_status' => $status])->save();
            $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertUnprocessable();
        }
        $this->postJson('/reimbursements/uploads/'.$id.'/evidence/review')->assertOk();
        $this->postJson('/reimbursements', $input)->assertCreated();
        $this->postJson('/reimbursements/uploads/'.$id.'/evidence/review')->assertConflict();
    }

    public function test_multi_ticket_original_submits_once_and_retains_manual_values_and_sources(): void
    {
        $input = $this->input();
        $id = $input['items'][0]['attachments'][0];
        ReimbursementUpload::findOrFail($id)->forceFill(['evidence_status' => 'completed', 'evidence_result' => ['items' => [['id' => '1-1', 'type' => '加油费', 'description' => "95号\n凭证号码：123"], ['id' => '2-1', 'type' => '话费', 'description' => '通信服务']]]])->save();
        $input['items'] = array_map(fn ($candidate) => [...$input['items'][0], 'description' => '手工核对', 'amount' => '8.88', 'evidence_source' => ['upload_id' => $id, 'candidate_id' => $candidate]], ['1-1', '2-1']);
        $result = $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertCreated();
        $result->assertJsonPath('record.items.0.amount', '8.88')->assertJsonPath('record.items.1.evidence_source.candidate_id', '2-1');
        $this->getJson($result->json('record.url'))->assertOk()
            ->assertJsonPath('record.items.0.recognized_expense', ['type' => '加油费', 'description' => '95号'])
            ->assertJsonPath('record.items.1.recognized_expense.type', '话费')
            ->assertJsonPath('record.items.1.description', '手工核对');
        $response = $this->get($result->json('record.zip_url'))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertSame(1, $zip->numFiles);
        $zip->close();
        unlink($path);
        $this->postJson('/reimbursements', $input)->assertCreated();
        $this->assertDatabaseCount('reimbursements', 1);
    }

    public function test_lodging_ai_amount_can_be_overridden_saved_reopened_and_submitted_above_nightly_cap(): void
    {
        $input = $this->input();
        $input['type'] = '住宿费';
        $upload = ReimbursementUpload::findOrFail($input['items'][0]['attachments'][0]);
        $result = app(ReimbursementEvidenceRecognition::class)->normalize(['items' => [['page' => 1, 'region' => '整页', 'type' => '住宿费', 'kind' => 'invoice', 'status' => 'issued', 'currency' => 'CNY', 'amount' => '450.00', 'lodging_nights' => 3, 'date' => null, 'number' => 'lodging-1', 'description' => '住宿', 'uncertain' => false, 'warnings' => []]], 'page_issues' => []], [1]);
        $source = $result['items'][0];
        $this->assertSame('300.00', $source['amount']);
        $upload->forceFill(['evidence_status' => 'completed', 'evidence_result' => $result])->save();
        $input['items'][0] = [...$input['items'][0], 'description' => $source['description'], 'amount' => $source['amount'], 'evidence_source' => ['upload_id' => $upload->id, 'candidate_id' => $source['id']]];
        $payload = array_intersect_key($input, array_flip(['title', 'type', 'note', 'items', 'cc']));
        $draft = app(ReimbursementDraftService::class)->save($this->owner, (string) Str::uuid(), ['revision' => 0, 'payload' => $payload], true);
        $url = '/reimbursements/drafts/'.$draft->id;
        foreach (['90.00', '450.00'] as $manual) {
            $payload['items'][0]['amount'] = $manual;
            $this->actingAs($this->owner)->putJson($url, ['revision' => $draft->fresh()->revision, 'payload' => $payload])->assertOk();
            $this->getJson($url)->assertOk()->assertJsonPath('draft.payload.items.0.amount', $manual);
        }
        $record = $this->submit([...$input, 'items' => $payload['items'], 'draft_id' => $draft->id, 'draft_revision' => $draft->fresh()->revision]);
        $this->assertSame('450.00', $record['items'][0]['amount']);
        $this->assertSame('450.00', $upload->fresh()->evidence_result['items'][0]['original_amount']);
    }

    private function bindWechat(User $user, string $openid, ?string $version = null): void
    {
        DB::table('wechat_account_bindings')->insert([
            'user_id' => $user->id,
            'appid' => config('wechat.appid'),
            'openid' => hash('sha256', $openid),
            'openid_encrypted' => Crypt::encryptString($openid),
            'version' => $version ?? (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_manual_submission_requires_an_amount_and_accepts_application_level_documents(): void
    {
        $input = $this->input();
        $input['manual_submission'] = true;
        unset($input['title']);
        $uploads = [];
        foreach (['保养费', '过路费(1)', '加油费', '客户支出', '通讯费', '住宿费'] as $name) {
            $stored = app(BusinessFileStorage::class)->storeBytes('attachments/'.Str::uuid().'.pdf', "%PDF-1.4\n".$name, $name.'.pdf', 'application/pdf');
            $uploads[] = ReimbursementUpload::create(['user_id' => $this->owner->id, 'stored_attachment_id' => $stored->id])->id;
        }
        $input['items'] = [['attachments' => $uploads], ['attachments' => []]];
        $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertUnprocessable();
        $input['items'][1]['amount'] = '0';
        $this->postJson('/reimbursements', $input)->assertUnprocessable();
        $this->assertDatabaseCount('reimbursement_versions', 0);
        $input['items'][1]['amount'] = '13501';
        $withoutFiles = $input;
        $withoutFiles['items'][0]['attachments'] = [];
        $this->postJson('/reimbursements', $withoutFiles)->assertUnprocessable();
        $withoutNote = $input;
        unset($withoutNote['note']);
        $this->postJson('/reimbursements', $withoutNote)->assertUnprocessable();
        $record = $this->submit($input);
        $this->assertSame('pending', $record['status']);
        $this->assertSame(1350100, $record['total_cents']);
        $this->assertSame($uploads, array_column($record['items'][0]['attachments'], 'id'));
        $this->assertNull($record['items'][0]['invoice_date']);
    }

    private function input(?User $owner = null): array
    {
        $owner ??= $this->owner;
        $stored = app(BusinessFileStorage::class)->storeBytes('attachments/'.Str::uuid().'.pdf', "%PDF-1.4\n测试发票", '中文发票.pdf', 'application/pdf');
        $upload = ReimbursementUpload::create(['user_id' => $owner->id, 'stored_attachment_id' => $stored->id]);

        return ['submission_key' => (string) Str::uuid(), 'title' => '客户拜访', 'type' => '差旅交通', 'note' => '出差费用', 'items' => [['description' => '车票', 'amount' => '0.10', 'attachments' => [$upload->id]]], 'cc' => []];
    }

    private function submit(array $input): array
    {
        return $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertCreated()->json('record');
    }

    private function decision(User $actor, array $record, string $decision = 'approve', int $node = 0, string $note = ''): TestResponse
    {
        return $this->actingAs($actor)->postJson($record['url'].'/decision', ['decision' => $decision, 'node_index' => $node, 'note' => $note]);
    }

    public function test_batch_review_blocks_submission_but_confirmed_new_type_uses_existing_flow(): void
    {
        $input = $this->input();
        $input['type'] = '住宿费';
        $batch = ReimbursementBatch::factory()->create(['user_id' => $this->owner->id]);
        $file = ReimbursementBatchFile::factory()->create(['batch_id' => $batch->id, 'upload_id' => $input['items'][0]['attachments'][0], 'status' => 'recognized', 'reviewed' => false]);
        $this->actingAs($this->owner)->postJson('/reimbursements', $input)->assertUnprocessable();
        $this->assertDatabaseCount('reimbursement_versions', 0);
        $file->update(['reviewed' => true]);
        $record = $this->submit($input);
        $this->assertSame('住宿费', $record['type']);
        $this->assertSame($this->reviewer->id, $record['flow']['nodes'][0]['people'][0]['id']);
    }

    public function test_owner_withdraws_after_partial_approval_and_resubmits_from_first_node(): void
    {
        $this->flow([[$this->reviewer->id], [$this->admin->id]]);
        $input = $this->input();
        $record = $this->submit($input);
        $url = $record['url'].'/withdraw';
        $this->assertTrue($record['can_withdraw']);
        $this->get('/reimbursements?scope=mine')->assertInertia(fn ($page) => $page
            ->where('records.data.0.can_withdraw', true)->where('filters.workspace', 'application'));
        $this->actingAs($this->reviewer)->postJson($url)->assertForbidden();
        $this->assertDatabaseCount('reimbursement_drafts', 0);
        $this->decision($this->reviewer, $record)->assertOk();
        $this->actingAs($this->owner)->get($record['url'])->assertInertia(fn ($page) => $page
            ->where('approval_ui', false)->where('record.can_withdraw', true)->where('record.can_decide', false));
        $this->postJson($url)->assertOk()
            ->assertJsonPath('record.status', 'withdrawn')->assertJsonPath('record.can_resubmit', true)
            ->assertJsonPath('record.can_withdraw', false)->assertJsonPath('record.decisions.0.decision', 'approve')
            ->assertJsonPath('record.items.0.attachments.0.id', $input['items'][0]['attachments'][0]);
        $this->postJson($url)->assertOk();
        $this->get('/reimbursements/create?version='.$record['id'])->assertInertia(fn ($page) => $page
            ->where('source.status', 'withdrawn')->where('source.can_resubmit', true));
        $this->decision($this->admin, $record, node: 1)->assertConflict();
        $this->assertDatabaseMissing('reimbursement_notices', ['version_id' => $record['id'], 'delivery_status' => 'pending']);
        $next = $this->submit([...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1]);
        $this->assertSame(2, $next['number']);
        $this->assertSame(0, $next['node_index']);
        $this->assertSame([], $next['decisions']);
        $this->assertSame(0, ReimbursementDraft::whereNull('version_id')->count());
        $this->postJson($url)->assertConflict();
    }

    public function test_withdrawal_creates_one_private_editable_draft_and_reuses_original_files(): void
    {
        $input = [...$this->input(), 'cc' => [$this->admin->id]];
        $input['items'][0]['invoice_date'] = '2026-11-02';
        $record = $this->submit($input);
        $url = $record['url'].'/withdraw';
        $id = $this->postJson($url)->assertOk()->json('record.withdrawal_draft_id');
        $this->assertNotNull($id);
        $this->getJson('/reimbursements/drafts')->assertJsonPath('records.total', 1)->assertJsonPath('records.data.0.id', $id);
        $draft = $this->getJson('/reimbursements/drafts/'.$id)->assertOk()->assertJsonPath('draft.source_version_id', $record['id'])
            ->assertJsonPath('draft.payload.items.0.invoice_date', '2026-11-02')->assertJsonPath('draft.payload.cc', $input['cc'])->json('draft');
        $file = $draft['payload']['items'][0]['attachments'][0];
        $this->assertSame($input['items'][0]['attachments'][0], $file['id']);
        $this->get($file['url'])->assertOk();
        $this->get('/reimbursements/create?draft='.$id)->assertInertia(fn ($page) => $page
            ->where('draft.source_status', 'withdrawn')->where('draft.id', $id));
        $this->actingAs($this->admin)->getJson($record['url'])->assertJsonMissingPath('record.withdrawal_draft_id');
        $this->getJson($draft['url'])->assertForbidden();
        $this->get($file['url'])->assertForbidden();
        $payload = ReimbursementDraft::findOrFail($id)->payload;
        $payload['note'] = '更正说明';
        $this->actingAs($this->owner)->putJson($draft['url'], ['revision' => 1, 'payload' => $payload])->assertOk();
        $this->postJson($url)->assertJsonPath('record.withdrawal_draft_id', $id);
        $this->get('/reimbursements/create?version='.$record['id'])->assertInertia(fn ($page) => $page
            ->where('draft.id', $id)->where('draft.revision', 2)->where('draft.payload.note', '更正说明'));
        $next = [...$payload, 'submission_key' => (string) Str::uuid()];
        $this->postJson('/reimbursements', $next)->assertConflict();
        $this->postJson('/reimbursements', [...$next, 'draft_id' => $id, 'draft_revision' => 2])
            ->assertCreated()->assertJsonPath('record.number', 2)->assertJsonPath('record.note', '更正说明');
        $this->getJson('/reimbursements/drafts')->assertJsonPath('records.total', 0);
        $this->assertDatabaseCount('reimbursement_drafts', 1);
        $this->getJson($record['url'])->assertJsonPath('record.note', $input['note'])->assertJsonPath('record.status', 'withdrawn');
    }

    public function test_owner_cannot_withdraw_a_completed_approval_or_rejection(): void
    {
        foreach (['approve', 'reject'] as $decision) {
            $record = $this->submit($this->input());
            $this->decision($this->reviewer, $record, $decision, note: '已核对')->assertOk();
            $this->actingAs($this->owner)->postJson($record['url'].'/withdraw')->assertConflict();
            $this->assertDatabaseCount('reimbursement_drafts', 0);
        }
    }

    public function test_money_idempotency_upload_ownership_and_adjacent_permissions(): void
    {
        $input = $this->input();
        $second = $this->input()['items'][0];
        $second['amount'] = '0.20';
        $input['items'][] = $second;
        $input['total_cents'] = 1;
        $record = $this->submit($input);
        $this->assertSame(30, $record['total_cents']);
        $this->assertSame($record['id'], $this->submit($input)['id']);
        $this->assertSame(1, ReimbursementVersion::count());
        $this->postJson('/reimbursements', [...$input, 'title' => '试图覆盖'])->assertConflict();
        $this->actingAs($this->reviewer)->postJson('/reimbursements', $this->input())->assertForbidden();
        $this->actingAs($this->owner)->postJson('/reimbursements', $this->input($this->reviewer))->assertUnprocessable();
        foreach (['0', '-1', '0.001', '1e2'] as $amount) {
            $bad = $this->input();
            $bad['items'][0]['amount'] = $amount;
            $this->postJson('/reimbursements', $bad)->assertUnprocessable();
        }
        $this->getJson('/reimbursements/workflow')->assertForbidden();
        $this->getJson('/reimbursements?scope=all')->assertForbidden();
        $this->assertFalse($this->owner->canDo('projects.manage'));
    }

    public function test_sequential_countersign_permissions_duplicate_and_final_notification(): void
    {
        $other = $this->person();
        $last = $this->person();
        $this->flow([[$this->reviewer->id, $other->id], [$last->id]], 'all');
        $record = $this->submit($this->input());
        $this->decision($this->admin, $record)->assertForbidden();
        $this->decision($last, $record)->assertForbidden();
        $this->decision($this->reviewer, $record)->assertOk()->assertJsonPath('record.node_index', 0);
        $this->decision($this->reviewer, $record)->assertForbidden();
        $this->assertSame(0, ReimbursementNotice::whereIn('event', ['approved', 'rejected'])->count());
        $this->assertSame(2, ReimbursementNotice::where('event', 'approval:0')->count());
        $this->decision($other, $record)->assertOk()->assertJsonPath('record.node_index', 1);
        $this->decision($last, $record, node: 0)->assertConflict();
        $this->decision($last, $record, node: 1)->assertOk()->assertJsonPath('record.status', 'approved');
        $this->decision($last, $record, node: 1)->assertConflict();
        $this->assertSame(1, ReimbursementNotice::where('event', 'approved')->count());
    }

    public function test_rejection_resubmit_snapshots_and_version_cc_isolation(): void
    {
        $oldCc = $this->person();
        $newCc = $this->person();
        $this->flow([[$this->reviewer->id]], cc: [$oldCc->id], triggers: ['rejected']);
        $input = $this->input();
        $record = $this->submit($input);
        $this->actingAs($oldCc)->getJson($record['url'])->assertForbidden();
        $this->decision($this->reviewer, $record, 'reject')->assertUnprocessable();
        $this->decision($this->reviewer, $record, 'reject', note: '补充说明')->assertOk();
        $this->actingAs($oldCc)->getJson($record['url'])->assertOk();
        $this->flow([[$this->reviewer->id]], cc: [$newCc->id], triggers: ['submitted']);
        $input = [...$input, 'submission_key' => (string) Str::uuid(), 'reimbursement_id' => $record['reimbursement_id'], 'expected_version' => 1, 'note' => '补全说明'];
        $next = $this->submit($input);
        $this->assertSame(2, $next['number']);
        $this->assertSame(0, $next['node_index']);
        $this->assertSame([], $next['decisions']);
        $this->actingAs($oldCc)->getJson($next['url'])->assertForbidden();
        $this->actingAs($newCc)->getJson($record['url'])->assertForbidden();
        $this->getJson($next['url'])->assertOk()->assertJsonCount(1, 'record.versions');
        $this->decision($newCc, $next)->assertForbidden();
        $this->actingAs($this->owner)->getJson($record['url'])->assertJsonPath('record.note', '出差费用')->assertJsonPath('record.can_resubmit', false);
    }

    public function test_or_sign_snapshot_and_invalid_reviewer_never_skipped(): void
    {
        $other = $this->person();
        $this->flow([[$this->reviewer->id, $other->id]]);
        $record = $this->submit($this->input());
        $this->flow([[$this->admin->id]]);
        $this->decision($other, $record)->assertOk()->assertJsonPath('record.status', 'approved');
        $record = $this->submit($this->input());
        $this->admin->delete();
        $this->actingAs($this->owner)->getJson($record['url'])->assertOk()->assertJsonPath('record.blocked', true);
        $this->postJson('/reimbursements', $this->input())->assertUnprocessable();
    }

    public function test_invoice_preview_zip_chinese_collisions_and_access(): void
    {
        $input = $this->input();
        $input['items'][] = $this->input()['items'][0];
        $record = $this->submit($input);
        $file = $record['items'][0]['attachments'][0];
        $this->get($file['preview_url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $response = $this->get($record['zip_url'])->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame('01-01_中文发票.pdf', $zip->getNameIndex(0));
        $this->assertSame('02-01_中文发票.pdf', $zip->getNameIndex(1));
        $zip->close();
        unlink($path);
        $outsider = $this->person();
        $this->actingAs($outsider)->get($file['download_url'])->assertForbidden();
        $this->get($record['zip_url'])->assertForbidden();
        $this->getJson($record['url'])->assertForbidden();
        $this->actingAs($this->owner);
        Storage::disk('local')->delete(StoredAttachment::first()->object_key);
        $this->getJson($record['zip_url'])->assertUnprocessable()->assertJsonPath('message', '发票缺失、读取失败或压缩包无法完整生成，请重试或联系管理员。');
    }

    public function test_filter_upload_validation_and_workflow_revision(): void
    {
        $record = $this->submit($this->input());
        $this->getJson('/reimbursements?'.http_build_query(['type' => '办公采购']))->assertOk()->assertJsonCount(0, 'records.data');
        $this->getJson('/reimbursements?status=pending')->assertOk()->assertJsonCount(1, 'records.data')->assertJsonPath('pending_count', 1);
        $this->getJson('/reimbursements?status=approved')->assertOk()->assertJsonCount(0, 'records.data')->assertJsonPath('pending_count', 1);
        $this->getJson('/reimbursements?owner=nonexistent')->assertJsonPath('pending_count', 0);
        $this->actingAs($this->reviewer)->getJson('/reimbursements?scope=mine')->assertJsonPath('pending_count', 0);
        $this->actingAs($this->owner);
        $temp = tempnam(sys_get_temp_dir(), 'fake-invoice');
        file_put_contents($temp, '<html>bad</html>');
        $this->postJson('/reimbursements/uploads', ['file' => new UploadedFile($temp, 'fake.pdf', null, null, true)])->assertUnprocessable();
        unlink($temp);
        $this->postJson('/reimbursements/uploads', ['file' => UploadedFile::fake()->image('发票.png')])->assertCreated();
        $this->getJson('/reimbursements?to='.now()->format('Y-m-d'))->assertOk()->assertJsonCount(1, 'records.data');
        $definition = ReimbursementWorkflow::find(1)->definition;
        $this->actingAs($this->admin)->putJson('/reimbursements/workflow', ['revision' => 0, ...$definition])->assertOk();
        $this->putJson('/reimbursements/workflow', ['revision' => 0, ...$definition])->assertConflict();
        $this->putJson('/reimbursements/workflow', ['revision' => 1, ...$definition, 'nodes' => 'bad'])->assertUnprocessable();
        $this->getJson('/reimbursements?owner=nonexistent')->assertOk()->assertJsonCount(0, 'records.data');
        $this->actingAs($this->owner)->getJson($record['url'])->assertJsonPath('record.flow.nodes.0.people.0.id', $this->reviewer->id);
    }

    public function test_daily_selection_respects_cutoff_and_groups_visible_events_per_recipient(): void
    {
        config(['wechat.notify.enabled' => true]);
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(0, 59));
        $this->flow([[$this->admin->id, $this->reviewer->id]], 'all');
        $first = $this->submit($this->input());
        $second = $this->submit($this->input());
        $this->decision($this->admin, $second)->assertOk();
        $this->actingAs($this->owner)->getJson('/reimbursements/notices')->assertJsonPath('notices.total', 0);
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        $this->assertSame(0, ReimbursementNotice::whereNotNull('delivery_day')->count());
        $this->travel(1)->minutes();
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        foreach ([[$this->admin, $first, 'approval:0:2026-11-20'], [$this->reviewer, $second, 'approval:0:2026-11-20'], [$this->owner, $second, 'progress:1']] as [$user, $record, $event]) {
            $this->assertDatabaseHas('reimbursement_notices', ['user_id' => $user->id, 'version_id' => $record['id'], 'event' => $event, 'delivery_day' => '2026-11-20']);
        }
        $this->assertSame(3, ReimbursementNotice::whereNotNull('delivery_day')->count());
        $this->travel(1)->minutes();
        $this->decision($this->reviewer, $second)->assertOk();
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        $this->assertSame(3, ReimbursementNotice::whereNotNull('delivery_day')->count());
        // Historical tasks can predate the introduction of in-app approval notices.
        ReimbursementNotice::where('version_id', $first['id'])->where('event', 'approval:0')->delete();
        $this->travel(1)->days();
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        $this->assertDatabaseHas('reimbursement_notices', ['user_id' => $this->owner->id, 'event' => 'approved', 'delivery_day' => '2026-11-21']);
        foreach ([$this->admin, $this->reviewer] as $approver) {
            $this->assertDatabaseHas('reimbursement_notices', ['user_id' => $approver->id, 'version_id' => $first['id'], 'delivery_day' => '2026-11-21']);
        }
        $this->assertSame(6, ReimbursementNotice::whereNotNull('delivery_day')->count());
        $this->decision($this->admin, $first, 'reject', note: '缺凭证')->assertOk();
        $this->travel(1)->days();
        $this->artisan('reimbursements:prepare-daily-notices')->assertSuccessful();
        $this->assertSame(0, ReimbursementNotice::whereIn('user_id', [$this->admin->id, $this->reviewer->id])->where('delivery_day', '2026-11-22')->count());
    }

    public function test_wechat_delivery_deduplicates_and_preserves_business_result_on_denial(): void
    {
        config(['wechat.appid' => 'test-app', 'wechat.secret' => 'test-secret', 'wechat.notify.enabled' => true, 'wechat.notify.templates.reimbursement_result.id' => 'test-result']);
        $binding = (string) Str::uuid();
        DB::table('wechat_account_bindings')->insert(['user_id' => $this->owner->id, 'appid' => 'test-app', 'openid' => 'test-openid', 'openid_encrypted' => Crypt::encryptString('test-openid'), 'version' => $binding]);
        $record = $this->submit($this->input());
        $this->assertSame($binding, ReimbursementVersion::findOrFail($record['id'])->wechat_binding_version);
        WechatSubscriptions::grant($this->owner->id, 'reimbursement_result');
        $this->decision($this->reviewer, $record)->assertOk();
        $notice = ReimbursementNotice::where('event', 'approved')->firstOrFail();
        $notice->forceFill(['delivery_day' => now('Asia/Shanghai')->toDateString()])->save();
        Http::fake(['*/cgi-bin/token*' => Http::response(['access_token' => 'fake-token']), '*/subscribe/send*' => Http::response(['errcode' => 43101])]);
        $job = new SendReimbursementWechatNotice($notice->id);
        $this->assertSame('integrations', $job->queue);
        $job->handle(app(WechatClient::class));
        $job->handle(app(WechatClient::class));
        $this->assertSame('denied', $notice->fresh()->delivery_status);
        $this->assertSame('approved', ReimbursementVersion::find($record['id'])->status);
        Http::assertSentCount(2);
        $this->actingAs($this->owner)->getJson('/reimbursements/notices?unread=1')->assertOk()->assertJsonCount(1, 'notices.data');
        $this->getJson($record['url'])->assertOk();
        $this->getJson('/reimbursements/notices?unread=1')->assertJsonCount(0, 'notices.data');
        $this->actingAs($this->reviewer)->patchJson('/reimbursements/notices/'.$notice->id.'/read')->assertForbidden();
    }

    public function test_wechat_success_and_binding_replacement_do_not_send_to_wrong_person(): void
    {
        config(['wechat.appid' => 'test-app', 'wechat.secret' => 'test-secret', 'wechat.notify.enabled' => true, 'wechat.notify.templates.reimbursement_result.id' => 'test-result']);
        Cache::flush();
        $binding = (string) Str::uuid();
        DB::table('wechat_account_bindings')->insert(['user_id' => $this->owner->id, 'appid' => 'test-app', 'openid' => 'test-openid', 'openid_encrypted' => Crypt::encryptString('test-openid'), 'version' => $binding]);
        $record = $this->submit($this->input());
        $this->assertSame($binding, ReimbursementVersion::findOrFail($record['id'])->wechat_binding_version);
        WechatSubscriptions::grant($this->owner->id, 'reimbursement_result');
        $this->decision($this->reviewer, $record)->assertOk();
        $notice = ReimbursementNotice::where('user_id', $this->owner->id)->where('event', 'approved')->firstOrFail();
        $notice->forceFill(['delivery_day' => now('Asia/Shanghai')->toDateString()])->save();
        Http::fake(['*/cgi-bin/token*' => Http::response(['access_token' => 'fake-token']), '*/subscribe/send*' => Http::response(['errcode' => 0])]);
        (new SendReimbursementWechatNotice($notice->id))->handle(app(WechatClient::class));
        $this->assertSame('sent', $notice->fresh()->delivery_status);
        $notice->refresh()->update(['delivery_status' => 'pending']);
        DB::table('wechat_account_bindings')->where('user_id', $this->owner->id)->update(['version' => (string) Str::uuid()]);
        (new SendReimbursementWechatNotice($notice->id))->handle(app(WechatClient::class));
        $this->assertSame('unavailable', $notice->fresh()->delivery_status);
        Http::assertSentCount(2);
    }

    public function test_oa_wechat_creates_pending_approver_and_initiator_notices(): void
    {
        config(['wechat.appid' => 'test-app', 'wechat.secret' => 'test-secret', 'wechat.notify.enabled' => true, 'wechat.notify.templates.reimbursement_approval.id' => 'test-approval', 'wechat.notify.templates.reimbursement_result.id' => 'test-result']);
        $this->bindWechat($this->reviewer, 'approver-openid');
        $this->bindWechat($this->owner, 'owner-openid');
        WechatSubscriptions::grant($this->reviewer->id, 'reimbursement_approval');
        WechatSubscriptions::grant($this->owner->id, 'reimbursement_result');

        $record = $this->submit($this->input());
        $approval = ReimbursementNotice::where('user_id', $this->reviewer->id)->where('event', 'approval:0')->firstOrFail();
        $this->assertSame('not_required', $approval->delivery_status);
        $this->assertSame('待你审批：客户拜访', $approval->message);

        $this->decision($this->reviewer, $record)->assertOk();
        $result = ReimbursementNotice::where('user_id', $this->owner->id)->where('event', 'approved')->firstOrFail();
        $this->assertSame('pending', $result->delivery_status);
    }

    public function test_oa_wechat_creates_next_node_approver_notice_only_after_advance(): void
    {
        $this->flow([[$this->reviewer->id], [$this->admin->id]]);
        config(['wechat.appid' => 'test-app', 'wechat.secret' => 'test-secret', 'wechat.notify.enabled' => true, 'wechat.notify.templates.reimbursement_approval.id' => 'test-approval']);
        $this->bindWechat($this->admin, 'admin-openid');
        WechatSubscriptions::grant($this->admin->id, 'reimbursement_approval');

        $record = $this->submit($this->input());
        $this->assertDatabaseMissing('reimbursement_notices', ['user_id' => $this->admin->id, 'event' => 'approval:1']);

        $this->decision($this->reviewer, $record)->assertOk()->assertJsonPath('record.status', 'pending');
        $notice = ReimbursementNotice::where('user_id', $this->admin->id)->where('event', 'approval:1')->firstOrFail();
        $this->assertSame('not_required', $notice->delivery_status);
        $this->assertSame('待你审批：客户拜访', $notice->message);
    }

    public function test_timebook_role_stays_restricted_and_permission_install_is_additive(): void
    {
        $role = Role::create(['name' => 'timebook_operator', 'label' => '工日簿']);
        $this->owner->roles()->attach($role);
        $this->actingAs($this->owner->fresh())->getJson('/reimbursements')->assertForbidden();
        $this->getJson('/reimbursements/options')->assertForbidden();
        $business = Role::create(['name' => 'business', 'label' => '业务']);
        $existing = Permission::create(['key' => 'dashboard.view', 'module' => 'dashboard', 'action' => 'view', 'label' => '工作台']);
        $business->permissions()->attach($existing);
        $this->artisan('reimbursements:install-permissions')->assertSuccessful();
        $this->artisan('reimbursements:install-permissions')->assertSuccessful();
        $this->assertSame(['dashboard.view', 'reimbursements.submit'], $business->permissions()->orderBy('key')->pluck('key')->all());
    }

    public function test_unread_notice_pagination_preserves_filter_and_account_scope(): void
    {
        $record = $this->submit($this->input());
        foreach (range(1, 51) as $i) {
            ReimbursementNotice::factory()->create(['version_id' => $record['id'], 'user_id' => $this->owner->id, 'event' => 'cc:'.$i]);
        }
        ReimbursementNotice::factory()->create(['version_id' => $record['id'], 'user_id' => $this->owner->id, 'event' => 'read', 'read_at' => now()]);
        ReimbursementNotice::factory()->create(['version_id' => $record['id'], 'user_id' => $this->reviewer->id, 'event' => 'other']);
        $first = $this->getJson('/reimbursements/notices?unread=1')->assertOk()->assertJsonCount(50, 'notices.data')->assertJsonPath('notices.total', 51);
        $next = $first->json('notices.next_page_url');
        $this->assertStringContainsString('unread=1', $next);
        $this->getJson($next)->assertOk()->assertJsonCount(1, 'notices.data')->assertJsonPath('notices.data.0.read_at', null);
        $this->getJson('/reimbursements/notices')->assertJsonPath('notices.total', 52);
    }

    public function test_notice_retry_never_requeues_sent_denied_or_uncertain_deliveries(): void
    {
        $notice = ReimbursementNotice::factory()->create(['delivery_status' => 'failed', 'attempts' => 3]);
        $this->artisan('reimbursements:retry-notice', ['id' => $notice->id])->assertSuccessful();
        $this->assertSame('pending', $notice->fresh()->delivery_status);
        $this->assertSame(0, $notice->fresh()->attempts);
        foreach (['sent', 'unknown', 'denied'] as $state) {
            $notice->refresh()->update(['delivery_status' => $state]);
            $this->artisan('reimbursements:retry-notice', ['id' => $notice->id])->assertFailed();
            $this->assertSame($state, $notice->fresh()->delivery_status);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_large_draft_context_can_attach_to_row_500_and_both_endpoints_reject_row_501(): void
    {
        $row = ['description' => str_repeat('A', 260), 'amount' => '1.00', 'attachments' => []];
        $payload = ['title' => '大草稿', 'type' => '其他', 'note' => '业务费用', 'cc' => [], 'items' => array_fill(0, 500, $row)];
        $id = (string) Str::uuid();
        $context = json_encode(['id' => $id, 'operation' => (string) Str::uuid(), 'revision' => 0, 'item' => 499, 'payload' => $payload], JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(100000, strlen($context));
        $uploaded = $this->actingAs($this->owner)->postJson('/reimbursements/uploads', ['draft_context' => $context, 'file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\ninvoice")])->assertCreated()->json();
        $payload['items'][499]['attachments'][] = $uploaded['file']['id'];
        $revision = $uploaded['draft']['revision'];
        $submission = [...$payload, 'manual_submission' => true, 'draft_id' => $id, 'draft_revision' => $revision, 'submission_key' => (string) Str::uuid()];
        $overLimit = [...$payload, 'items' => [...$payload['items'], $row]];
        $this->putJson('/reimbursements/drafts/'.$id, ['revision' => $revision, 'payload' => $overLimit])->assertUnprocessable()->assertJsonValidationErrors('payload.items');
        $this->postJson('/reimbursements', [...$submission, 'items' => $overLimit['items']])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson('/reimbursements', $submission)->assertCreated()->assertJsonCount(500, 'record.items');
    }
}
