<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BusinessObject;
use App\Models\ObjectRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProjectCustomerInlineSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('xyc:sync-metadata')->assertSuccessful();
    }

    public function test_projects_accept_omitted_or_blank_customer_details_even_with_legacy_required_metadata(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $project = $this->object('project');
        $fields = collect($project->fields)->keyBy('key');
        $this->assertFalse($fields['customer_id']['required'] ?? false);
        $this->assertTrue($fields['name']['required']);
        $project->update(['fields' => collect($project->fields)->map(
            fn (array $field): array => $field['key'] === 'customer_id' ? [...$field, 'required' => true] : $field,
        )->all()]);

        $this->actingAs($owner)->get('/objects/project')->assertInertia(fn ($page) => $page
            ->where('currentObject.fields', fn ($fields): bool => (collect($fields)->firstWhere('key', 'customer_id')['required'] ?? null) === false));
        $this->postJson('/objects/project', ['payload' => ['name' => '待补客户']])
            ->assertCreated()->assertJsonPath('record.customer', null)->assertJsonPath('record.contacts', []);
        $this->postJson('/objects/project', ['payload' => [
            'name' => '空白资料项目',
            'customer_id' => '',
            'customer_profile' => [
                'customer_id' => '', 'name' => ' ', 'address' => '', 'level' => '', 'customer_nature' => '',
                'contacts' => [['id' => '', 'name' => '', 'phone' => '']], 'overwrite_confirmed' => '0',
            ],
        ]])->assertCreated()->assertJsonPath('record.customer', null)->assertJsonPath('record.contacts', []);

        $this->assertSame(2, $project->records()->count());
        $this->assertSame(0, $this->object('customer')->records()->count());
        $this->assertSame(0, $this->object('customer_contact')->records()->count());
    }

    public function test_omitting_customer_preserves_links_and_explicit_clear_only_unlinks_the_edited_project(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($owner);
        $contact = $this->contact($customer, $owner, '客户联系人', null);
        $project = $this->project($owner, $customer, [$contact->id]);
        $other = $this->project($owner, $customer, [$contact->id]);
        $url = '/records/'.$project->id;

        $this->actingAs($owner)->putJson($url, ['payload' => ['name' => '保留客户']])
            ->assertOk()->assertJsonPath('record.payload.customer_id', $customer->id)
            ->assertJsonPath('record.payload.customer_contact_ids', [$contact->id]);
        $this->putJson($url, ['payload' => ['name' => '单独选择联系人', 'customer_contact_ids' => [$contact->id]]])
            ->assertOk()->assertJsonPath('record.payload.customer_contact_ids', [$contact->id]);
        $this->post($url, [
            '_method' => 'put',
            'payload' => ['name' => '清空客户', 'customer_id' => ''],
        ])->assertSessionHasNoErrors()->assertRedirect('/objects/project');

        $saved = $project->fresh()->payload;
        $this->assertNull($saved['customer_id']);
        $this->assertSame([], $saved['customer_contact_ids']);
        $this->assertArrayNotHasKey('customer_id', $saved['_snapshots'] ?? []);
        $this->assertArrayNotHasKey('customer_contact_ids', $saved['_snapshots'] ?? []);
        $this->assertSame($customer->payload, $customer->fresh()->payload);
        $this->assertSame($contact->payload, $contact->fresh()->payload);
        $this->assertSame($other->payload, $other->fresh()->payload);

        $this->putJson($url, ['payload' => [
            'name' => '重新选择客户', 'customer_id' => $customer->id, 'customer_contact_ids' => [$contact->id],
        ]])->assertOk()->assertJsonPath('record.payload.customer_id', $customer->id)
            ->assertJsonPath('record.payload.customer_contact_ids', [$contact->id]);
    }

    public function test_explicit_clear_removes_residual_contacts_even_when_the_project_customer_was_already_missing(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $finance = $this->userWithRole('finance', '财务甲');
        $customer = $this->customer($owner);
        $oldContact = $this->contact($customer, $owner, '遗留联系人', null);
        $newContact = $this->contact($customer, $owner, '新增联系人', null);
        $missing = $this->project($owner, null, [$oldContact->id]);
        $payload = $missing->payload;
        unset($payload['customer_id']);
        $missing->update(['payload' => $payload]);

        foreach ([$missing, $this->project($owner, null, [$oldContact->id])] as $project) {
            $url = '/records/'.$project->id;
            $this->actingAs($finance)->putJson($url, [
                'payload' => ['paid_amount' => 10, 'customer_id' => ''],
            ])->assertOk()->assertJsonPath('record.payload.customer_contact_ids', [$oldContact->id]);

            $this->actingAs($owner)->putJson($url, ['payload' => [
                'name' => '不应保存', 'customer_id' => null, 'customer_contact_ids' => [$newContact->id],
            ]])->assertUnprocessable()->assertJsonValidationErrors('payload.customer_contact_ids');
            $this->assertSame([$oldContact->id], $project->fresh()->payload['customer_contact_ids']);

            $this->post($url, [
                '_method' => 'put', 'payload' => ['name' => '解除遗留关联', 'customer_id' => ''],
            ])->assertSessionHasNoErrors()->assertRedirect('/objects/project');
            $this->assertSame([], $project->fresh()->payload['customer_contact_ids']);
        }

        $this->assertSame($oldContact->payload, $oldContact->fresh()->payload);
        $this->assertSame($newContact->payload, $newContact->fresh()->payload);
    }

    public function test_optional_project_customer_does_not_allow_partial_profiles_or_orphan_contacts(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $contact = $this->contact($this->customer($owner), $owner, '已有联系人', null);
        $this->actingAs($owner)->postJson('/objects/customer', ['payload' => ['name' => '']])
            ->assertUnprocessable()->assertJsonValidationErrors('payload.name');
        $this->postJson('/objects/project', ['payload' => [
            'name' => '缺少客户', 'customer_contact_ids' => [$contact->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('payload.customer_contact_ids');
        $incompleteProfiles = [
            ['address' => '武汉市'],
            ['level' => 'A'],
            ['customer_nature' => '私企'],
            ['contacts' => [['name' => '联系人甲']]],
        ];
        foreach ($incompleteProfiles as $profile) {
            $this->postJson('/objects/project', ['payload' => [
                'name' => '缺少客户名称', 'customer_profile' => $profile,
            ]])->assertUnprocessable()->assertJsonValidationErrors(['payload.customer_profile.name' => '请填写客户名称。']);
        }

        $contact->update(['payload' => [...$contact->payload, 'customer_id' => null]]);
        $this->actingAs($this->userWithRole('admin', '管理员'))->postJson('/objects/project', ['payload' => [
            'name' => '无归属联系人', 'business_owner_user_id' => (string) $owner->id, 'customer_contact_ids' => [$contact->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('payload.customer_contact_ids');
        $this->assertSame(0, $this->object('project')->records()->count());
        $this->assertSame(1, $this->object('customer')->records()->count());
        $this->assertSame(1, $this->object('customer_contact')->records()->count());
    }

    public function test_business_user_creates_project_customer_and_contacts_atomically(): void
    {
        $business = $this->userWithRole('business', '业务员甲');

        $response = $this->actingAs($business)->postJson('/objects/'.$this->object('project')->id, [
            'payload' => [
                'name' => '内联客户项目',
                'remark' => '项目备注必须保留',
                'customer_profile' => $this->profile(contacts: [
                    ['id' => null, 'name' => '联系人甲', 'phone' => '13800000001'],
                ]),
            ],
        ])->assertCreated()
            ->assertJsonPath('record.customer.name', '内联客户')
            ->assertJsonPath('record.customer.address', '武汉市江岸区')
            ->assertJsonPath('record.payload.customer_level', 'A')
            ->assertJsonPath('record.payload.customer_nature', '国央企');

        $project = ObjectRecord::query()->findOrFail($response->json('record.id'));
        $customer = ObjectRecord::query()->findOrFail($project->payload['customer_id']);
        $contact = ObjectRecord::query()->findOrFail($project->payload['customer_contact_ids'][0]);

        $this->assertSame('项目备注必须保留', $project->payload['remark']);
        $this->assertArrayNotHasKey('customer_profile', $project->payload);
        $this->assertSame('A', $customer->payload['level']);
        $this->assertSame('国央企', $customer->payload['customer_nature']);
        $this->assertSame($customer->id, $contact->payload['customer_id']);
        $this->assertSame('13800000001', $contact->payload['phone']);
    }

    public function test_preview_reports_conflicts_and_unconfirmed_save_rolls_back_every_write(): void
    {
        $business = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($business, level: 'B', nature: '私企');
        $projectCount = $this->object('project')->records()->count();
        $contactCount = $this->object('customer_contact')->records()->count();

        $this->actingAs($business)->postJson('/project-customer-profile/preview', $this->profile())
            ->assertOk()
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonFragment([
                'field' => 'level',
                'label' => '客户等级',
                'current' => 'B',
                'submitted' => 'A',
            ])
            ->assertJsonFragment([
                'field' => 'customer_nature',
                'label' => '客户性质',
                'current' => '私企',
                'submitted' => '国央企',
            ]);

        $this->actingAs($business)->postJson('/objects/'.$this->object('project')->id, [
            'payload' => [
                'name' => '冲突项目不得保存',
                'customer_profile' => $this->profile(contacts: [
                    ['id' => null, 'name' => '不得落库', 'phone' => '13900000000'],
                ]),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('payload.customer_profile');

        $this->assertSame($projectCount, $this->object('project')->records()->count());
        $this->assertSame($contactCount, $this->object('customer_contact')->records()->count());
        $this->assertSame('B', $customer->fresh()->payload['level']);
    }

    public function test_confirmed_save_reuses_unique_customer_and_contact_and_overwrites_shared_fields(): void
    {
        $business = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($business, level: 'B', nature: '私企');
        $contact = $this->contact($customer, $business, '联系人甲', '13800000001');

        $response = $this->actingAs($business)->postJson('/objects/'.$this->object('project')->id, [
            'payload' => [
                'name' => '复用客户项目',
                'customer_profile' => $this->profile(overwrite: true, contacts: [
                    ['id' => null, 'name' => '联系人甲', 'phone' => '13800000001'],
                ]),
            ],
        ])->assertCreated();

        $project = ObjectRecord::query()->findOrFail($response->json('record.id'));
        $this->assertSame($customer->id, $project->payload['customer_id']);
        $this->assertSame([$contact->id], $project->payload['customer_contact_ids']);
        $this->assertSame('A', $customer->fresh()->payload['level']);
        $this->assertSame('国央企', $customer->fresh()->payload['customer_nature']);
        $this->assertSame('客户备注必须保留', $customer->fresh()->payload['remark']);
        $this->assertSame(1, $this->object('customer')->records()->where('title', '内联客户')->count());
        $this->assertSame(1, $this->object('customer_contact')->records()->where('title', '联系人甲')->count());
    }

    public function test_switching_customer_keeps_the_selected_contact_id_without_rewriting_duplicate_or_blank_phone_records(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $oldCustomer = $this->customer($owner);
        $oldContact = $this->contact($oldCustomer, $owner, '原联系人', '13800000006');
        $project = $this->project($owner, $oldCustomer, [$oldContact->id]);
        $customer = $this->customer($owner, address: '武汉市武昌区');
        $duplicate = $this->contact($customer, $owner, '同名联系人', null);
        $this->travel(1)->seconds();
        $selected = $this->contact($customer, $owner, '同名联系人', null);
        $this->travel(1)->seconds();
        $disabled = $this->contact($customer, $owner, '已停用联系人', null);
        $disabled->update(['payload' => [...$disabled->payload, 'status' => '停用']]);

        $this->actingAs($owner)->getJson('/relation-options?'.http_build_query([
            'source_object' => 'project',
            'field' => 'customer_contact_ids',
            'editing_record' => $project->id,
            'context' => ['customer_id' => $customer->id],
        ]))->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', $selected->id)
            ->assertJsonPath('items.0.meta.customer_id', $customer->id)
            ->assertJsonPath('items.0.meta.name', '同名联系人')
            ->assertJsonPath('items.1.id', $duplicate->id);

        $this->actingAs($owner)->post('/records/'.$project->id, [
            '_method' => 'put',
            'payload' => [
                ...$project->payload,
                'customer_id' => $customer->id,
                'customer_contact_ids' => [$selected->id],
                'customer_profile' => $this->profile($customer->id, $customer->payload['address'], contacts: [
                    ['id' => $selected->id, 'name' => '同名联系人', 'phone' => ''],
                ]),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect('/objects/project');

        $saved = $project->fresh()->payload;
        $this->assertSame($customer->id, $saved['customer_id']);
        $this->assertSame([$selected->id], $saved['customer_contact_ids']);
        $this->assertSame($selected->id, $saved['_snapshots']['customer_contact_ids'][0]['id']);
        $this->assertSame($oldContact->payload, $oldContact->fresh()->payload);
        $this->assertSame($duplicate->payload, $duplicate->fresh()->payload);
        $this->assertSame($selected->payload, $selected->fresh()->payload);
        $this->assertSame(4, $this->object('customer_contact')->records()->count());
        $this->assertFalse(AuditLog::where('action', 'project.customer_contact.update')->exists());
    }

    public function test_switching_customer_rejects_a_contact_from_the_old_customer_even_when_identity_matches(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $oldCustomer = $this->customer($owner);
        $oldContact = $this->contact($oldCustomer, $owner, '联系人甲', '13800000007');
        $project = $this->project($owner, $oldCustomer, [$oldContact->id]);
        $customer = $this->customer($owner, address: '武汉市武昌区');
        $this->contact($customer, $owner, '联系人甲', '13800000007');

        $this->actingAs($owner)->putJson('/records/'.$project->id, [
            'payload' => [
                ...$project->payload,
                'customer_id' => $customer->id,
                'customer_profile' => $this->profile($customer->id, $customer->payload['address'], contacts: [
                    ['id' => $oldContact->id, 'name' => '联系人甲', 'phone' => '13800000007'],
                ]),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'payload.customer_profile.contacts' => '所选联系人不属于当前客户。',
        ]);

        $this->assertSame($project->payload, $project->fresh()->payload);
        $this->assertSame($oldContact->payload, $oldContact->fresh()->payload);
    }

    public function test_unedited_default_keeps_the_selected_id_and_concurrent_contact_changes(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $project = $this->project($owner, null);
        $customer = $this->customer($owner);
        $contact = $this->contact($customer, $owner, '原姓名', '13800000000');
        $profile = $this->profile($customer->id, contacts: [
            ['id' => $contact->id, 'name' => '原姓名', 'phone' => '13800000000', 'link_only' => '1'],
        ]);
        $this->actingAs($owner)->postJson('/project-customer-profile/preview', $profile)->assertOk();
        $contact->update(['title' => '新姓名', 'payload' => [...$contact->payload, 'name' => '新姓名', 'phone' => '13800000001']]);

        foreach ([false, true] as $duplicate) {
            if ($duplicate) {
                $this->contact($customer, $owner, '原姓名', '13800000000');
            }

            $this->post('/records/'.$project->id, [
                '_method' => 'put',
                'payload' => ['name' => '补录客户', 'customer_profile' => $profile],
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->assertSame([$contact->id], $project->fresh()->payload['customer_contact_ids']);
            $this->assertSame('新姓名', $contact->fresh()->title);
            $this->assertSame('13800000001', $contact->fresh()->payload['phone']);
        }
        $this->assertFalse(AuditLog::where('action', 'project.customer_contact.update')->exists());
    }

    public function test_link_only_cannot_create_or_borrow_a_contact(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $project = $this->project($owner, null);
        $customer = $this->customer($owner);
        $other = $this->contact($this->customer($owner, '其他地址'), $owner, '其他联系人', null);
        foreach ([null, $other->id] as $id) {
            $this->actingAs($owner)->putJson('/records/'.$project->id, [
                'payload' => ['name' => '补录客户', 'customer_profile' => $this->profile($customer->id, contacts: [
                    ['id' => $id, 'name' => '其他联系人', 'link_only' => true],
                ])],
            ])->assertUnprocessable()->assertJsonValidationErrors('payload.customer_profile.contacts');
        }
        $this->assertSame($project->payload, $project->fresh()->payload);
        $this->assertSame(1, $this->object('customer_contact')->records()->count());
    }

    public function test_manually_editing_a_selected_contact_still_updates_its_phone(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($owner);
        $contact = $this->contact($customer, $owner, '联系人甲', null);
        $project = $this->project($owner, $customer, [$contact->id]);

        $this->actingAs($owner)->putJson('/records/'.$project->id, [
            'payload' => [
                ...$project->payload,
                'customer_profile' => $this->profile($customer->id, contacts: [
                    ['id' => $contact->id, 'name' => '联系人甲', 'phone' => '13800000008'],
                ]),
            ],
        ])->assertOk();

        $this->assertSame([$contact->id], $project->fresh()->payload['customer_contact_ids']);
        $this->assertSame('13800000008', $contact->fresh()->payload['phone']);
    }

    public function test_removing_contact_from_project_only_unlinks_it_from_that_project(): void
    {
        $business = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($business);
        $contact = $this->contact($customer, $business, '保留联系人', '13800000002');
        $project = $this->project($business, $customer, [$contact->id]);

        $this->actingAs($business)->putJson('/records/'.$project->id, [
            'payload' => [
                ...$project->payload,
                'customer_profile' => $this->profile(customerId: $customer->id, contacts: []),
            ],
        ])->assertOk()
            ->assertJsonPath('record.payload.customer_contact_ids', []);

        $this->assertSame([], $project->fresh()->payload['customer_contact_ids']);
        $this->assertModelExists($contact->fresh());
        $this->assertSame($customer->id, $contact->fresh()->payload['customer_id']);
    }

    public function test_same_customer_name_with_different_address_creates_a_separate_customer(): void
    {
        $business = $this->userWithRole('business', '业务员甲');
        $this->customer($business, address: '武汉市江岸区');

        $response = $this->actingAs($business)->postJson('/objects/'.$this->object('project')->id, [
            'payload' => [
                'name' => '同名不同地址项目',
                'customer_profile' => $this->profile(address: '武汉市武昌区'),
            ],
        ])->assertCreated();

        $project = ObjectRecord::query()->findOrFail($response->json('record.id'));
        $this->assertSame(2, $this->object('customer')->records()->where('title', '内联客户')->count());
        $this->assertSame('武汉市武昌区', ObjectRecord::query()->findOrFail($project->payload['customer_id'])->payload['address']);
    }

    public function test_finance_keeps_existing_project_write_scope_but_cannot_submit_customer_profile(): void
    {
        $business = $this->userWithRole('business', '业务员甲');
        $finance = $this->userWithRole('finance', '财务甲');
        $customer = $this->customer($business);
        $project = $this->project($business, $customer);

        $this->actingAs($finance)->putJson('/records/'.$project->id, [
            'payload' => [...$project->payload, 'paid_amount' => 1200.25],
        ])->assertOk();
        $this->assertSame(1200.25, $project->fresh()->payload['paid_amount']);

        $this->actingAs($finance)->putJson('/records/'.$project->id, [
            'payload' => [...$project->fresh()->payload, 'customer_profile' => $this->profile(customerId: $customer->id)],
        ])->assertForbidden();
        $this->assertSame($customer->id, $project->fresh()->payload['customer_id']);
    }

    public function test_finance_form_saves_amounts_without_reassigning_a_legacy_contact(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $finance = $this->userWithRole('finance', '财务甲');
        $customer = $this->customer($owner);
        $other = $this->customer($owner, address: '武汉市武昌区');
        $contact = $this->contact($other, $owner, '历史联系人', '13800000003');
        $project = $this->project($owner, $customer, [$contact->id]);

        $this->actingAs($finance)->post('/records/'.$project->id, [
            '_method' => 'put',
            'payload' => [...$project->payload, 'occurred_amount' => '1200.50', 'signed_weight' => '24.75'],
        ])->assertSessionHasNoErrors()->assertRedirect('/objects/project');

        $saved = $project->fresh()->payload;
        $this->assertSame(1200.5, $saved['occurred_amount']);
        $this->assertSame(24.75, $saved['signed_weight']);
        $this->assertSame($customer->id, $saved['customer_id']);
        $this->assertSame([$contact->id], $saved['customer_contact_ids']);
        $this->assertSame($project->payload['_snapshots'], $saved['_snapshots']);
        $this->assertSame($other->id, $contact->fresh()->payload['customer_id']);

        $audit = AuditLog::where('subject_id', $project->id)->where('action', 'object.update')->sole();
        $this->assertSame($finance->id, $audit->user_id);
        $this->assertSame(1200.5, $audit->payload['changes']['occurred_amount']['after']);
        $this->assertArrayNotHasKey('customer_id', $audit->payload['changes']);
        $this->assertArrayNotHasKey('customer_contact_ids', $audit->payload['changes']);
    }

    public function test_finance_intake_can_create_and_edit_projects_without_a_customer(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $finance = $this->userWithRole('finance', '财务甲');
        $finance->roles()->attach(Role::where('name', 'finance_intake')->firstOrFail());
        $project = $this->project($owner, null);

        $this->actingAs($finance)->post('/records/'.$project->id, [
            '_method' => 'put',
            'payload' => [...$project->payload, 'first_shipment_date' => '2026-09-23', 'unpaid_amount' => '0'],
        ])->assertSessionHasNoErrors()->assertRedirect('/objects/project');

        $saved = $project->fresh()->payload;
        $this->assertSame('2026-09-23', $saved['first_shipment_date']);
        $this->assertSame(0, $saved['unpaid_amount']);
        $this->assertNull($saved['customer_id']);
        $this->assertSame(0, $this->object('customer')->records()->count());
        $this->postJson('/objects/'.$this->object('project')->id, [
            'payload' => $project->payload,
        ])->assertCreated()->assertJsonPath('record.customer', null);
        $this->postJson('/objects/project', ['payload' => ['name' => '缺少负责人']])
            ->assertUnprocessable()->assertJsonValidationErrors('payload.business_owner_user_id');
        $this->putJson('/records/'.$project->id, [
            'payload' => ['paid_amount' => 100, 'customer_profile' => []],
        ])->assertForbidden();
    }

    public function test_finance_partial_updates_ignore_protected_fields_and_still_validate_amounts_and_dates(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $finance = $this->userWithRole('finance', '财务甲');
        $customer = $this->customer($owner);
        $contact = $this->contact($customer, $owner, '联系人甲', '13800000004');
        $project = $this->project($owner, null);
        $project->update(['payload' => [...$project->payload, 'weight' => '1.234', 'contract_amount' => '42.567']]);
        $url = '/records/'.$project->id;

        $this->actingAs($finance)->putJson($url, [
            'payload' => ['first_shipment_date' => '2026-09-23', 'paid_amount' => 55.25],
        ])->assertOk();
        $this->putJson($url, [
            'payload' => [
                'paid_amount' => 75.25,
                'name' => '越权修改',
                'business_owner_user_id' => (string) $finance->id,
                'customer_id' => $customer->id,
                'customer_contact_ids' => [$contact->id],
            ],
        ])->assertOk();
        $saved = $project->fresh()->payload;
        $this->assertSame('2026-09-23', $saved['first_shipment_date']);
        $this->assertSame(75.25, $saved['paid_amount']);
        $this->assertSame('1.234', $saved['weight']);
        $this->assertSame('42.567', $saved['contract_amount']);
        $this->assertSame($project->title, $saved['name']);
        $this->assertSame((string) $owner->id, $saved['business_owner_user_id']);
        $this->assertNull($saved['customer_id']);
        $this->assertSame([], $saved['customer_contact_ids']);

        $this->putJson($url, ['payload' => ['paid_amount' => '非法金额']])
            ->assertUnprocessable()->assertJsonValidationErrors('payload.paid_amount');
        $this->putJson($url, ['payload' => ['paid_amount' => 99, 'last_shipment_date' => '2026-09-22']])
            ->assertUnprocessable()->assertJsonValidationErrors('payload.last_shipment_date');
        $this->assertSame($saved, $project->fresh()->payload);
    }

    public function test_missing_inline_customer_name_has_a_chinese_message_at_preview_and_save(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $project = $this->project($owner, $this->customer($owner));
        $profile = [...$this->profile(), 'name' => ' '];

        $this->actingAs($owner)->postJson('/project-customer-profile/preview', $profile)
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => '请填写客户名称。']);
        $this->putJson('/records/'.$project->id, [
            'payload' => [...$project->payload, 'customer_profile' => $profile],
        ])->assertUnprocessable()->assertJsonValidationErrors(['payload.customer_profile.name' => '请填写客户名称。']);
        $this->assertSame($project->payload, $project->fresh()->payload);
    }

    public function test_business_and_admin_still_require_project_names_and_reject_mismatched_contacts(): void
    {
        $owner = $this->userWithRole('business', '业务员甲');
        $customer = $this->customer($owner);
        $other = $this->customer($owner, address: '武汉市武昌区');
        $contact = $this->contact($other, $owner, '其他客户的联系人', '13800000005');
        $project = $this->project($owner, $customer);
        $url = '/records/'.$project->id;

        foreach ([$owner, $this->userWithRole('admin', '管理员')] as $editor) {
            $this->actingAs($editor)->putJson($url, [
                'payload' => [...$project->payload, 'customer_id' => '', 'name' => ''],
            ])->assertUnprocessable()->assertJsonValidationErrors([
                'payload.name' => '请填写项目名称。',
            ]);
            $this->putJson($url, [
                'payload' => [...$project->payload, 'customer_contact_ids' => [$contact->id]],
            ])->assertUnprocessable()->assertJsonValidationErrors([
                'payload.customer_contact_ids' => '客户联系人必须属于当前选择的客户。',
            ]);
        }
        $this->assertSame($project->payload, $project->fresh()->payload);
    }

    /** @return array<string, mixed> */
    private function profile(
        ?string $customerId = null,
        string $address = '武汉市江岸区',
        bool $overwrite = false,
        array $contacts = [],
    ): array {
        return [
            'customer_id' => $customerId,
            'name' => '内联客户',
            'address' => $address,
            'level' => 'A',
            'customer_nature' => '国央企',
            'overwrite_confirmed' => $overwrite,
            'contacts' => $contacts,
        ];
    }

    private function customer(
        User $creator,
        string $address = '武汉市江岸区',
        string $level = 'A',
        string $nature = '国央企',
    ): ObjectRecord {
        return ObjectRecord::query()->create([
            'business_object_id' => $this->object('customer')->id,
            'code' => 'CUST-'.str()->uuid(),
            'title' => '内联客户',
            'created_by' => $creator->id,
            'payload' => [
                'name' => '内联客户',
                'address' => $address,
                'level' => $level,
                'customer_nature' => $nature,
                'remark' => '客户备注必须保留',
            ],
        ]);
    }

    private function contact(ObjectRecord $customer, User $creator, string $name, ?string $phone): ObjectRecord
    {
        return ObjectRecord::query()->create([
            'business_object_id' => $this->object('customer_contact')->id,
            'code' => 'CONTACT-'.str()->uuid(),
            'title' => $name,
            'created_by' => $creator->id,
            'payload' => ['name' => $name, 'phone' => $phone, 'customer_id' => $customer->id],
        ]);
    }

    private function project(User $owner, ?ObjectRecord $customer, array $contactIds = []): ObjectRecord
    {
        return ObjectRecord::query()->create([
            'business_object_id' => $this->object('project')->id,
            'code' => 'XYC-'.str()->uuid(),
            'title' => '联系人解绑项目',
            'created_by' => $owner->id,
            'payload' => [
                'name' => '联系人解绑项目',
                'customer_id' => $customer?->id,
                'customer_contact_ids' => $contactIds,
                'business_owner_user_id' => (string) $owner->id,
            ],
        ]);
    }

    private function object(string $key): BusinessObject
    {
        return BusinessObject::query()->where('key', $key)->firstOrFail();
    }

    private function userWithRole(string $role, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => $role.'-'.str()->uuid().'@example.com',
            'password' => Hash::make('password123'),
        ]);
        $user->roles()->attach(Role::query()->where('name', $role)->firstOrFail());

        return $user;
    }
}
