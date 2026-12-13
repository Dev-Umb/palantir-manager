<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\BusinessObject;
use App\Models\ObjectRecord;
use App\Models\StoredAttachment;
use App\Models\User;
use App\Support\BusinessFileStorage;
use App\Support\ObjectRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncProjectContracts
{
    private const ATTACHMENT_KEYS = [
        'processing_letter_attachments',
        'contract_attachments',
        'statement_attachments',
        'other_attachments',
    ];

    private const EDITABLE_KEYS = [
        'status',
        'ctype',
        'amount',
        'signed_date',
        'contract_chase_record',
        'contract_qty',
        'remark',
    ];

    /** @var array<int, string> */
    private array $storedPaths = [];

    public function __construct(
        private CreateObjectRecord $writer,
        private ObjectRelations $relations,
        private SyncProjectContractAmount $contractAmount,
        private SyncProjectFinance $projectFinance,
        private SyncProjectNotifications $projectNotifications,
    ) {}

    /**
     * @return array{
     *     contracts: array<int, array<string, mixed>>,
     *     deleted_contract_ids: array<int, string>,
     *     contract_status: string
     * }
     */
    public function validate(Request $request, ?ObjectRecord $project = null): array
    {
        $input = $request->all();
        $input['contracts'] = $input['contracts'] ?? [];
        $input['deleted_contract_ids'] = $input['deleted_contract_ids'] ?? [];

        $validated = Validator::make($input, [
            'contracts' => ['present', 'array', 'max:50'],
            'contracts.*' => ['array:id,status,ctype,amount,signed_date,contract_chase_record,contract_qty,remark,processing_letter_attachments,contract_attachments,statement_attachments,other_attachments,removed_attachments'],
            'contracts.*.removed_attachments' => ['sometimes', 'array:processing_letter_attachments,contract_attachments,statement_attachments,other_attachments'],
            'contracts.*.removed_attachments.*' => ['array', 'max:20'],
            'contracts.*.removed_attachments.*.*' => ['string', 'regex:/\A[a-f0-9]{64}\z/D', 'distinct'],
            'contracts.*.id' => ['nullable', 'uuid', 'distinct'],
            'contracts.*.status' => ['required', Rule::in(['未签署', '已有加工函', '已签署'])],
            'contracts.*.ctype' => ['nullable', Rule::in(['销售合同', '加工合同', '补充协议'])],
            'contracts.*.amount' => ['nullable', 'numeric'],
            'contracts.*.signed_date' => ['nullable', 'date'],
            'contracts.*.contract_chase_record' => ['nullable', 'string'],
            'contracts.*.contract_qty' => ['nullable', 'numeric'],
            'contracts.*.remark' => ['nullable', 'string'],
            'contracts.*.processing_letter_attachments' => ['nullable', 'array', 'max:20'],
            'contracts.*.processing_letter_attachments.*' => [File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(20 * 1024)],
            'contracts.*.contract_attachments' => ['nullable', 'array', 'max:20'],
            'contracts.*.contract_attachments.*' => [File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(100 * 1024)],
            'contracts.*.other_attachments' => ['nullable', 'array', 'max:20'],
            'contracts.*.other_attachments.*' => [File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(20 * 1024)],
            'contracts.*.statement_attachments' => ['nullable', 'array', 'max:20'],
            'contracts.*.statement_attachments.*' => [File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(20 * 1024)],
            'deleted_contract_ids' => ['present', 'array', 'max:50'],
            'deleted_contract_ids.*' => ['uuid', 'distinct'],
        ], [
            'contracts.present' => '合同明细必须明确提交。',
            'contracts.max' => '单个项目最多一次维护 50 份合同。',
            'contracts.*.amount.required' => '每份合同都必须填写合同金额。',
            'contracts.*.amount.numeric' => '合同金额必须是有效数字。',
            'contracts.*.contract_attachments.*.max' => '每份合同附件不能超过 100 MB。',
        ])->validate();

        $contracts = collect($validated['contracts'])
            ->map(function (array $contract): array {
                $normalized = Arr::only($contract, ['id', 'removed_attachments', ...self::EDITABLE_KEYS, ...self::ATTACHMENT_KEYS]);
                $normalized['status'] = $normalized['status'] ?? '未签署';
                $normalized['amount'] = ($normalized['amount'] ?? null) === '' ? null : ($normalized['amount'] ?? null);
                foreach (self::ATTACHMENT_KEYS as $key) {
                    $normalized[$key] = array_values($normalized[$key] ?? []);
                }

                return $normalized;
            })
            ->values()
            ->all();
        $deletedIds = array_values($validated['deleted_contract_ids']);
        $submittedIds = collect($contracts)->pluck('id')->filter()->values();

        if ($submittedIds->intersect($deletedIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'deleted_contract_ids' => '同一份合同不能同时保存和删除。',
            ]);
        }

        $existing = $project ? $this->contractsForProject($project)->get()->keyBy('id') : collect();
        $unknownIds = $submittedIds->concat($deletedIds)->unique()->diff($existing->keys());
        if ($unknownIds->isNotEmpty()) {
            throw ValidationException::withMessages([
                'contracts' => '合同记录不存在或不属于当前项目。',
            ]);
        }

        $projectedStatuses = $existing
            ->reject(fn (ObjectRecord $contract): bool => in_array($contract->id, $deletedIds, true))
            ->mapWithKeys(fn (ObjectRecord $contract): array => [
                $contract->id => (string) ($contract->payload['status'] ?? '未签署'),
            ]);

        foreach ($contracts as $index => $contract) {
            $existingContract = isset($contract['id']) ? $existing->get($contract['id']) : null;
            $this->guardEvidence($contract, $this->retainedAttachments($contract, $existingContract?->payload ?? [], $index), $index);
            $projectedStatuses->put($contract['id'] ?? "new-{$index}", $contract['status']);
        }

        return [
            'contracts' => $contracts,
            'deleted_contract_ids' => $deletedIds,
            'contract_status' => $this->aggregateStatus($projectedStatuses->values()->all()),
        ];
    }

    /**
     * @param array{
     *     contracts: array<int, array<string, mixed>>,
     *     deleted_contract_ids: array<int, string>,
     *     contract_status: string
     * } $batch
     */
    public function handle(ObjectRecord $project, array $batch, User $user): void
    {
        $this->storedPaths = [];

        try {
            DB::transaction(function () use ($project, $batch, $user): void {
                $project = ObjectRecord::query()
                    ->whereKey($project->id)
                    ->whereRelation('businessObject', 'key', 'project')
                    ->lockForUpdate()
                    ->firstOrFail();
                $contractObject = BusinessObject::query()->where('key', 'contract')->lockForUpdate()->firstOrFail();
                $existing = $contractObject->records()
                    ->where('payload->project_id', $project->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $submittedIds = collect($batch['contracts'])->pluck('id')->filter();
                $unknownIds = $submittedIds
                    ->concat($batch['deleted_contract_ids'])
                    ->unique()
                    ->diff($existing->keys());
                if ($unknownIds->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'contracts' => '合同记录已发生变化，请刷新项目后重试。',
                    ]);
                }

                foreach ($batch['contracts'] as $index => $contract) {
                    $existingContract = isset($contract['id']) ? $existing->get($contract['id']) : null;
                    if (filled($existingContract?->payload['customer_id'] ?? null)) {
                        $this->projectFinance->guardCustomerMatchesProject($project, $existingContract->payload['customer_id']);
                    }
                    $retained = $this->retainedAttachments($contract, $existingContract?->payload ?? [], $index);
                    $this->guardEvidence($contract, $retained, $index);
                    $payload = $this->payload($project, $contract, $retained);
                    $this->guardEvidence($payload, [], $index);

                    if (! $existingContract) {
                        $this->writer->handle(
                            $contractObject,
                            $payload,
                            $user,
                            action: 'object.create.project_contract',
                            refreshProject: false,
                        );

                        continue;
                    }

                    $payload = $this->writer->normalizePayload(
                        $contractObject,
                        $payload,
                        $existingContract->payload ?? [],
                        $user,
                    );
                    $this->relations->validatePayloadRelations(
                        $contractObject,
                        $payload,
                        $user,
                        $existingContract->payload ?? [],
                    );
                    $this->projectFinance->guardCustomerMatchesProject($project, $payload['customer_id'] ?? null);
                    $this->updateContract($existingContract, $payload, $user);
                }

                foreach ($batch['deleted_contract_ids'] as $deletedId) {
                    $contract = $existing->get($deletedId);
                    if (! $contract) {
                        continue;
                    }
                    $this->relations->assertNotReferenced($contract);
                    $oldPayload = $contract->payload ?? [];
                    $contract->delete();
                    AuditLog::create([
                        'user_id' => $user->id,
                        'action' => 'object.delete.project_contract',
                        'subject_type' => 'contract',
                        'subject_id' => $contract->id,
                        'payload' => [
                            'code' => $contract->code,
                            'deleted_payload' => $oldPayload,
                        ],
                    ]);
                }

                $this->contractAmount->handle($project->id);
                $this->projectNotifications->handleProjects([$project->id]);
            });
        } catch (Throwable $exception) {
            foreach ($this->storedPaths as $path) {
                app(BusinessFileStorage::class)->deleteUploaded($path);
            }
            $this->storedPaths = [];

            throw $exception;
        }
    }

    public function appendStoredAttachment(
        ObjectRecord $project,
        ObjectRecord $contract,
        string $field,
        StoredAttachment $attachment,
        User $user,
        string $source = 'feishu',
    ): void {
        abort_unless(in_array($source, ['feishu', 'ai'], true), 422);
        if (! in_array($field, ['processing_letter_attachments', 'contract_attachments'], true)) {
            throw ValidationException::withMessages(['attachment_type' => '附件类型无效。']);
        }

        DB::transaction(function () use ($project, $contract, $field, $attachment, $user, $source): void {
            $project = ObjectRecord::query()
                ->whereKey($project->id)
                ->whereRelation('businessObject', 'key', 'project')
                ->lockForUpdate()
                ->firstOrFail();
            $contract = ObjectRecord::query()
                ->whereKey($contract->id)
                ->whereRelation('businessObject', 'key', 'contract')
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless((string) ($contract->payload['project_id'] ?? '') === $project->id, 422);

            $oldPayload = $contract->payload ?? [];
            $paths = collect($oldPayload[$field] ?? [])
                ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
                ->values();
            if ($paths->contains($attachment->logical_path)) {
                return;
            }
            if ($paths->count() >= 20) {
                throw ValidationException::withMessages([$field => '每类附件最多保留 20 个文件。']);
            }

            $payload = $oldPayload;
            $payload[$field] = $paths->push($attachment->logical_path)->all();
            $currentStatus = (string) ($payload['status'] ?? '未签署');
            $payload['status'] = $field === 'contract_attachments'
                ? '已签署'
                : ($currentStatus === '未签署' ? '已有加工函' : $currentStatus);
            $contract->update(['payload' => $payload]);
            $attachment->update(['status' => StoredAttachment::STATUS_ATTACHED]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => "object.update.project_contract.{$source}_attachment",
                'subject_type' => 'contract',
                'subject_id' => $contract->id,
                'payload' => [
                    'code' => $contract->code,
                    'attachment_id' => $attachment->id,
                    'attachment_field' => $field,
                    'changes' => $this->payloadChanges($oldPayload, $payload),
                ],
            ]);

            $this->contractAmount->handle($project->id);
            $this->projectNotifications->handleProjects([$project->id]);
        });
    }

    /** @return array<string, mixed> */
    private function payload(ObjectRecord $project, array $submitted, array $existingPayload): array
    {
        $payload = [...$existingPayload, ...Arr::only($submitted, self::EDITABLE_KEYS)];
        $payload['project_id'] = $project->id;
        $payload['project_no'] = (string) (($project->payload['project_no'] ?? '') ?: $project->code);
        $payload['customer_id'] = $project->payload['customer_id'] ?? null;

        foreach (self::ATTACHMENT_KEYS as $key) {
            $existingFiles = collect($existingPayload[$key] ?? [])
                ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
                ->values();
            $newPaths = collect($submitted[$key] ?? [])
                ->filter(fn (mixed $file): bool => $file instanceof UploadedFile)
                ->map(function (UploadedFile $file): string {
                    $path = app(BusinessFileStorage::class)->upload($file)->logical_path;
                    $this->storedPaths[] = $path;

                    return $path;
                });
            $payload[$key] = $existingFiles->concat($newPaths)->values()->all();
        }

        return $this->projectFinance->fillContractProjectDefaults($payload, $existingPayload, $project);
    }

    /** @return array<string, mixed> */
    private function retainedAttachments(array $submitted, array $existingPayload, int $index): array
    {
        foreach (self::ATTACHMENT_KEYS as $key) {
            $removed = $submitted['removed_attachments'][$key] ?? [];
            if ($removed === []) {
                continue;
            }
            $files = collect($existingPayload[$key] ?? []);
            $tokens = $files->map(fn (string $path): string => hash('sha256', $path));
            if (collect($removed)->diff($tokens)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    "contracts.{$index}.removed_attachments.{$key}" => '附件已发生变化或不属于当前合同，请刷新后重新核对。',
                ]);
            }
            $existingPayload[$key] = $files
                ->reject(fn (string $path): bool => in_array(hash('sha256', $path), $removed, true))
                ->values()->all();
        }

        return $existingPayload;
    }

    private function guardEvidence(array $submitted, array $existingPayload, int $index): void
    {
        $counts = [];
        foreach (self::ATTACHMENT_KEYS as $key) {
            $counts[$key] = count($existingPayload[$key] ?? []) + count($submitted[$key] ?? []);
            if ($counts[$key] > 20) {
                throw ValidationException::withMessages([
                    "contracts.{$index}.{$key}" => '每类附件最多保留 20 个文件。',
                ]);
            }
        }

        $hasEvidence = $counts['contract_attachments'] > 0
            || $counts['processing_letter_attachments'] > 0
            || $counts['other_attachments'] > 0;

        if (! is_numeric($submitted['amount'] ?? null) && ! $hasEvidence) {
            throw ValidationException::withMessages(["contracts.{$index}.amount" => '金额未确认时，请先上传合同、加工函或报价单等其他附件。']);
        }

        if (($submitted['status'] ?? '未签署') === '已有加工函'
            && $counts['processing_letter_attachments'] === 0) {
            throw ValidationException::withMessages([
                "contracts.{$index}.processing_letter_attachments" => '合同状态为已有加工函时，必须上传加工函附件。',
            ]);
        }
        if (($submitted['status'] ?? '未签署') === '已签署'
            && $counts['contract_attachments'] === 0) {
            throw ValidationException::withMessages([
                "contracts.{$index}.contract_attachments" => '合同状态为已签署时，必须上传合同附件。',
            ]);
        }
    }

    /** @param array<int, string> $statuses */
    private function aggregateStatus(array $statuses): string
    {
        $total = count($statuses);
        $signed = collect($statuses)->where('已签署')->count();
        $hasProcessingLetter = collect($statuses)->contains(
            fn (string $status): bool => in_array($status, ['已有加工函', '已签署'], true),
        );

        return match (true) {
            $total > 0 && $signed === $total => '已签署',
            $signed > 0 => '部分签署',
            $hasProcessingLetter => '已有加工函',
            default => '未签署',
        };
    }

    /** 在项目更新事务内，使用已加锁的项目检查合同归属。 */
    public function syncCustomerOnProjectChange(ObjectRecord $project, ?string $customerId, User $user): void
    {
        $previousId = $project->payload['customer_id'] ?? null;
        if (($previousId ?: null) === ($customerId ?: null)) {
            return;
        }

        $contracts = $this->contractsForProject($project)->orderBy('id')->lockForUpdate()->get();
        foreach ($contracts as $contract) {
            $contractCustomerId = $contract->payload['customer_id'] ?? null;
            if (($contractCustomerId ?: null) === ($customerId ?: null)) {
                continue;
            }
            if (blank($previousId) && filled($customerId) && blank($contractCustomerId)) {
                $this->updateContract($contract, [...$contract->payload, 'customer_id' => $customerId], $user);

                continue;
            }

            throw ValidationException::withMessages([
                'payload.customer_id' => blank($customerId)
                    ? '关联合同已有客户，不能清空项目客户。'
                    : '项目已有合同，客户必须保持一致。',
            ]);
        }
    }

    /** @param array<string, mixed> $payload */
    private function updateContract(ObjectRecord $contract, array $payload, User $user): void
    {
        $oldPayload = $contract->payload ?? [];
        if ($oldPayload === $payload) {
            return;
        }
        $contract->update(['payload' => $payload]);
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'object.update.project_contract',
            'subject_type' => 'contract',
            'subject_id' => $contract->id,
            'payload' => [
                'code' => $contract->code,
                'changes' => $this->payloadChanges($oldPayload, $payload),
            ],
        ]);
    }

    /** @return Builder<ObjectRecord> */
    private function contractsForProject(ObjectRecord $project): Builder
    {
        return ObjectRecord::query()
            ->whereRelation('businessObject', 'key', 'contract')
            ->where('payload->project_id', $project->id);
    }

    /** @return array<string, array{before: mixed, after: mixed}> */
    private function payloadChanges(array $before, array $after): array
    {
        return collect([...array_keys($before), ...array_keys($after)])
            ->unique()
            ->sort()
            ->mapWithKeys(function (string $key) use ($before, $after): array {
                $beforeValue = $before[$key] ?? null;
                $afterValue = $after[$key] ?? null;

                return $beforeValue === $afterValue ? [] : [$key => [
                    'before' => $beforeValue,
                    'after' => $afterValue,
                ]];
            })
            ->all();
    }
}
