<?php

namespace App\Http\Controllers;

use App\Actions\InvoiceStationService;
use App\Actions\ReimbursementDraftService;
use App\Actions\ReimbursementService;
use App\Actions\ReimbursementVoucherPdfs;
use App\Http\Requests\SaveReimbursementDraftRequest;
use App\Http\Requests\SaveReimbursementWorkflowRequest;
use App\Http\Requests\SubmitReimbursementRequest;
use App\Models\ProjectNotification;
use App\Models\ReimbursementBatchFile;
use App\Models\ReimbursementDraft;
use App\Models\ReimbursementNotice;
use App\Models\ReimbursementUpload;
use App\Models\ReimbursementVersion;
use App\Models\ReimbursementVoucherPdf;
use App\Models\ReimbursementWorkflow;
use App\Models\StoredAttachment;
use App\Models\TenderNotification;
use App\Models\User;
use App\Support\BusinessFileStorage;
use App\Support\InvoicePdfRecognition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use ZipArchive;

class ReimbursementController extends Controller
{
    public function __construct(private ReimbursementService $service, private BusinessFileStorage $files, private InvoiceStationService $station) {}

    private function page(Request $request, string $component, array $data): JsonResponse|Response
    {
        return $request->expectsJson() && ! $request->header('X-Inertia') ? response()->json($data) : Inertia::render('Reimbursements/'.$component, $data);
    }

    public function index(Request $request): JsonResponse|Response
    {
        $filters = $request->validate(['scope' => ['nullable', Rule::in(['mine', 'review', 'cc', 'all'])], 'owner' => ['nullable', 'string', 'max:120'], 'type' => ['nullable', 'string', 'max:32'], 'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'withdrawn'])], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])]]);
        $canReview = $request->user()->roles()->where('name', 'admin')->exists();
        $approvalUi = $request->user()->isCashier() || $canReview;
        $web = ! $request->expectsJson() || $request->header('X-Inertia');
        $workspace = $approvalUi && ($request->query('workspace') === 'approval' || in_array($filters['scope'] ?? '', ['all', 'review'], true)) ? 'approval' : 'application';
        if ($web && $workspace === 'application' && ! in_array($filters['scope'] ?? '', ['mine', 'cc'], true)) {
            $filters['scope'] = 'mine';
        }
        $scope = $filters['scope'] ?? ($request->user()->canDo('reimbursements.manage') ? 'all' : 'mine');
        $query = $this->service->visible($request->user());
        if ($scope === 'mine') {
            $query->where('user_id', $request->user()->id);
        } elseif (in_array($scope, ['review', 'cc'], true)) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('reimbursement_access')->whereColumn('version_id', 'reimbursement_versions.id')->where('user_id', $request->user()->id)->where('kind', $scope === 'cc' ? 'cc' : 'approver'));
        } else {
            abort_unless($request->user()->canDo('reimbursements.manage'), 403);
        }
        if ($scope !== 'cc') {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('reimbursements')->whereColumn('reimbursements.id', 'reimbursement_versions.reimbursement_id')->whereColumn('latest_version', 'reimbursement_versions.number'));
        }
        foreach (['type'] as $key) {
            $query->when($filters[$key] ?? null, fn ($q, $value) => $q->where($key, $value));
        }
        $query->when($filters['owner'] ?? null, fn ($q, $name) => $q->whereIn('user_id', User::withTrashed()->where('name', 'like', '%'.$name.'%')->select('id')));
        $query->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date));
        $query->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date));
        $pendingCount = (clone $query)->where('status', 'pending')->count();
        $query->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status));
        $records = $query->latest('id')->paginate(20)->withQueryString()->through(fn ($v) => $this->service->present($request->user(), $v, withEvidenceTypes: false));

        return $this->page($request, 'Index', [
            'records' => $records, 'pending_count' => $pendingCount,
            'filters' => [...$filters, 'scope' => $scope, ...($web ? ['workspace' => $workspace] : [])],
            ...$this->capabilities($request),
            ...($web ? [
                'approval_ui' => $approvalUi, 'can_review' => $canReview,
                'notice_unread_count' => ReimbursementNotice::where('user_id', $request->user()->id)->whereNull('read_at')->count(),
            ] : []),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->canDo('reimbursements.submit'), 403);
        $data = $request->validate(['draft' => ['nullable', 'uuid'], 'version' => ['nullable', 'integer', 'prohibits:draft']]);
        $draft = null;
        $source = null;
        $drafts = app(ReimbursementDraftService::class);
        if (! empty($data['draft'])) {
            $row = ReimbursementDraft::findOrFail($data['draft']);
            $drafts->authorize($request->user(), $row);
            abort_if($row->version_id !== null, 409, '草稿已提交，请查看报销清单。');
            $drafts->checkSource($request->user(), $row->payload);
            $draft = $drafts->open($row);
            if ($draft['source_version_id']) {
                $draft['source_status'] = ReimbursementVersion::whereKey($draft['source_version_id'])->value('status');
            }
        } elseif (! empty($data['version'])) {
            $version = ReimbursementVersion::findOrFail($data['version']);
            $this->service->authorizeVersion($request->user(), $version);
            $source = $this->service->present($request->user(), $version);
            abort_unless($source['can_resubmit'], 409, '仅本人当前已驳回或已撤回的申请可修改重提。');
            if (isset($source['withdrawal_draft_id'])) {
                $draft = $drafts->present(ReimbursementDraft::findOrFail($source['withdrawal_draft_id']));
            }
        }

        return Inertia::render('Reimbursements/Form', [
            'draft' => $draft, 'source' => $source,
            'categories' => config('reimbursements.categories'),
            'voucher_labels' => config('reimbursements.voucher_labels'),
            'max_items' => config('reimbursements.max_items'),
            ...$this->options($request)->getData(true),
        ]);
    }

    public function approvals(Request $request): JsonResponse
    {
        abort_unless($request->user()->roles()->where('name', 'admin')->exists(), 403);
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'scope' => ['sometimes', Rule::in(['pending', 'completed'])],
        ]);
        $page = (int) ($data['page'] ?? 1);
        $records = ($data['scope'] ?? 'pending') === 'completed'
            ? $this->service->completedApprovals($request->user(), $page)
            : $this->service->pendingApprovals($request->user(), $page);
        $records->through(fn ($version) => $this->service->present($request->user(), $version, withEvidenceTypes: false));

        return response()->json(['records' => $records])->header('Cache-Control', 'no-store, private');
    }

    private function capabilities(Request $request): array
    {
        return ['capabilities' => ['submit' => $request->user()->canDo('reimbursements.submit'), 'manage' => $request->user()->canDo('reimbursements.manage'), 'configure' => $request->user()->canDo('reimbursements.configure')]];
    }

    public function workspace(Request $request): JsonResponse
    {
        $user = $request->user();
        $drafts = ReimbursementDraft::where('user_id', $user->id)->whereNull('version_id')
            ->where(fn ($q) => $q->whereNull('batch_id')->orWhereJsonLength('payload->items', '>', 0));
        $ai = (clone $drafts)->whereNotNull('batch_id');
        $approvalCount = 0;
        $approvalCents = 0;
        $latestApproval = null;
        if ($user->roles()->where('name', 'admin')->exists()) {
            foreach ($this->service->actionableApprovals($user) as $version) {
                $latestApproval ??= ['owner' => User::whereKey($version->user_id)->value('name'), 'title' => $version->title, 'total_cents' => $version->total_cents];
                $approvalCount++;
                $approvalCents += $version->total_cents;
            }
        }
        $pending = ReimbursementVersion::where('user_id', $user->id)->where('status', 'pending')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('reimbursements')->whereColumn('reimbursements.id', 'reimbursement_versions.reimbursement_id')->whereColumn('latest_version', 'reimbursement_versions.number'));
        $unread = ReimbursementNotice::where('user_id', $user->id)->whereNotLike('event', 'progress:%')->whereNotLike('event', 'approval:%:%')->whereNull('read_at')->count()
            + (clone $ai)->whereNull('viewed_at')->count()
            + ProjectNotification::where('user_id', $user->id)->whereNull('read_at')->count()
            + TenderNotification::where('user_id', $user->id)->whereNull('read_at')->count();

        $aiCount = $ai->count();
        $manualFiles = ReimbursementBatchFile::whereIn('draft_id', (clone $ai)->select('id'))
            ->whereIn('upload_id', ReimbursementUpload::whereIn('evidence_status', ['attention', 'failed'])->select('id'))
            ->get(['draft_id', 'upload_id'])->groupBy('draft_id');
        $manualCount = (clone $ai)->whereKey($manualFiles->keys())->get(['id', 'payload'])
            ->sum(fn (ReimbursementDraft $draft): int => count(array_intersect($draft->attachmentIds(), $manualFiles[$draft->id]->pluck('upload_id')->all())));

        return response()->json([...$this->station->workspace($user), 'drafts' => $drafts->count(), 'ai_drafts' => $aiCount, 'unread_drafts' => (clone $ai)->whereNull('viewed_at')->count(),
            'pending' => (clone $pending)->count(), 'pending_cents' => (int) $pending->sum('total_cents'),
            'latest_title' => (clone $drafts)->latest('updated_at')->first(['payload'])?->payload['title'] ?? null,
            'single_ai_id' => $aiCount === 1 ? (clone $ai)->value('id') : null,
            'has_station_drafts' => $aiCount > 0 && (clone $ai)->whereRelation('batch', 'source', 'invoice_station')->exists(),
            'latest_approval' => $latestApproval,
            'manual_originals' => $manualCount, 'unread' => $unread, 'approvals' => $approvalCount, 'approval_cents' => $approvalCents, 'batch_enabled' => (bool) config('reimbursements.batch_enabled')]);
    }

    public function options(Request $request): JsonResponse
    {
        return response()->json([
            ...$this->station->workspace($request->user()),
            'finance_cc' => $request->user()->canDo('reimbursements.submit') ? $this->service->financeCc() : [],
            'users' => User::whereDoesntHave('roles', fn ($q) => $q->where('name', 'timebook_operator'))->orderBy('name')->get(['id', 'name']),
            'types' => config('reimbursements.types'),
            'draft_notice_template' => config('wechat.notify.enabled') ? config('wechat.notify.templates.reimbursement_result.id') : null,
            'batch_enabled' => (bool) config('reimbursements.batch_enabled'),
            'wechat_template' => config('wechat.notify.templates.reimbursement_result.id'),
            ...$this->capabilities($request),
        ]);
    }

    public function show(Request $request, ReimbursementVersion $version, ReimbursementVoucherPdfs $pdfs): JsonResponse|Response
    {
        $this->service->authorizeVersion($request->user(), $version);
        ReimbursementNotice::where('version_id', $version->id)->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        $record = $this->service->present($request->user(), $version);
        $web = ! $request->expectsJson() || $request->header('X-Inertia');
        $personalVouchers = $request->boolean('vouchers') && $request->user()->id === $version->user_id;
        if (($web || $request->boolean('approval') || $personalVouchers)
            && $this->service->canViewVoucherPdfs($request->user(), $version, includeWebReaders: $web)) {
            $record['voucher_pdfs'] = $pdfs->present($version);
            $record['voucher_pdfs_url'] = route('reimbursements.voucher-pdfs.index', $version, false);

            if (! $web) {
                return response()->json(['record' => $record])->header('Cache-Control', 'private, no-store');
            }
        }
        if (str_starts_with($request->userAgent() ?? '', 'Dart/') && ! in_array($version->type, ['差旅交通', '客户招待', '办公采购', '其他'], true)) {
            $record['can_resubmit'] = false;
        }

        return $this->page($request, 'Show', ['record' => $record, ...($web ? [
            'approval_ui' => $request->user()->roles()->where('name', 'admin')->exists(),
            'approval_view' => $request->user()->isCashier(),
        ] : [])]);
    }

    public function submit(SubmitReimbursementRequest $request): JsonResponse
    {
        $version = $this->service->submit($request->user(), $request->validated(), $request->session()->get('wechat_binding.version'));

        return response()->json(['record' => $this->service->present($request->user(), $version)], 201);
    }

    public function withdraw(Request $request, ReimbursementVersion $version): JsonResponse
    {
        $this->service->authorizeVersion($request->user(), $version);
        $version = $this->service->withdraw($request->user(), $version);

        return response()->json(['record' => $this->service->present($request->user(), $version)]);
    }

    public function decide(Request $request, ReimbursementVersion $version): JsonResponse
    {
        if ($request->session()->get('miniapp_authenticated')
            || parse_url((string) $request->header('Referer'), PHP_URL_HOST) === 'servicewechat.com'
            || str_contains((string) $request->userAgent(), 'MiniProgramEnv/')) {
            abort_unless($request->user()->roles()->where('name', 'admin')->exists(), 403);
        }

        $data = $request->validate(['node_index' => ['required', 'integer', 'min:0'], 'decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['required_if:decision,reject', 'nullable', 'string', 'max:2000']]);
        $this->service->authorizeVersion($request->user(), $version);
        $version = $this->service->decide($request->user(), $version, $data);

        return response()->json(['record' => $this->service->present($request->user(), $version)]);
    }

    public function workflow(Request $request): JsonResponse|Response
    {
        abort_unless($request->user()->canDo('reimbursements.configure'), 403);

        return $this->page($request, 'Workflow', ['workflow' => ReimbursementWorkflow::findOrFail(1)->only(['revision', 'definition']), 'users' => $this->options($request)->getData(true)['users']]);
    }

    public function saveWorkflow(SaveReimbursementWorkflowRequest $request): JsonResponse
    {
        return response()->json(['workflow' => $this->service->saveWorkflow($request->user(), $request->validated())->only(['revision', 'definition'])]);
    }

    public function recognizeInvoice(Request $request, ReimbursementUpload $upload, InvoicePdfRecognition $recognizer): JsonResponse
    {
        abort_unless($request->user()->canDo('reimbursements.submit'), 403);
        abort_unless($upload->user_id === $request->user()->id, 404);
        $stored = StoredAttachment::findOrFail($upload->stored_attachment_id);
        abort_unless($stored->mime_type === 'application/pdf', 422, '当前仅支持 PDF 发票识别。');
        $key = 'invoice-recognition:v1:'.$request->user()->id.':'.$stored->sha256;
        $cached = Cache::get($key);
        if ($cached !== null) {
            return response()->json($cached)->header('Cache-Control', 'private, no-store');
        }
        $lock = Cache::lock($key.':lock', 60);
        if (! $lock->get()) {
            return response()->json(['message' => '这张发票正在识别，请稍后重试。'], 409);
        }
        $started = hrtime(true);
        $success = false;
        $trace = (string) Str::uuid();
        try {
            $result = $recognizer->recognize($stored, function (string $stage, float $duration, bool $success) use ($trace, $stored): void {
                Log::info('reimbursement.invoice_timing', ['trace' => $trace, 'stage' => $stage, 'bytes' => $stored->size, 'duration_ms' => round($duration, 1), 'success' => $success]);
            });
            $success = true;
            Cache::put($key, $result, now()->addMinutes(30));

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $error) {
            return response()->json(['message' => $error instanceof \UnexpectedValueException ? $error->getMessage().' 已上传附件不受影响。' : '发票识别未完成，请重试或手动填写；已上传附件不受影响。'], 422);
        } finally {
            Log::info('reimbursement.invoice_timing', ['trace' => $trace, 'stage' => 'recognition', 'bytes' => $stored->size, 'duration_ms' => round((hrtime(true) - $started) / 1e6, 1), 'success' => $success]);
            $lock->release();
        }
    }

    public function upload(Request $request): JsonResponse
    {
        abort_unless($request->user()->canDo('reimbursements.submit'), 403);
        if (! $request->filled('draft_context')) {
            return $this->storeUpload($request);
        }
        $request->validate(['draft_context' => ['required', 'string', 'max:1000000']]);
        $context = json_decode($request->string('draft_context'), true);
        $context = Validator::make(is_array($context) ? $context : [], [
            ...SaveReimbursementDraftRequest::draftRules(),
            'id' => ['required', 'uuid'], 'operation' => ['required', 'uuid'], 'item' => ['required', 'integer', 'min:0', 'max:'.(config('reimbursements.max_items') - 1)],
        ])->validate();
        abort_unless(isset($context['payload']['items'][$context['item']]), 422);
        $uploaded = null;
        $uploadedPath = null;
        try {
            return DB::transaction(function () use ($request, $context, &$uploaded, &$uploadedPath): JsonResponse {
                User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $drafts = app(ReimbursementDraftService::class);
                $existing = ReimbursementUpload::where('draft_operation', $context['operation'])->first();
                if ($existing) {
                    abort_unless($existing->user_id === $request->user()->id && $existing->draft_id === $context['id'], 403);
                    $draft = ReimbursementDraft::findOrFail($context['id']);
                    abort_if($draft->version_id !== null, 409, '草稿已提交。');
                    abort_unless($draft->revision === (int) $existing->draft_revision, 409, '草稿在上传后已更新，请重新打开草稿。');
                    $file = StoredAttachment::findOrFail($existing->stored_attachment_id);

                    return response()->json(['file' => ['id' => $existing->id, 'name' => $file->original_name, 'mime' => $file->mime_type, 'size' => $file->size], 'draft' => $drafts->present($draft)], 201);
                }
                $currentDraft = ReimbursementDraft::find($context['id']);
                if ($currentDraft) {
                    $drafts->authorize($request->user(), $currentDraft);
                    abort_unless($currentDraft->revision === (int) $context['revision'], 409, '草稿已更新，请重新打开后上传。');
                }
                abort_unless(ReimbursementDraft::whereKey($context['id'])->exists() || in_array($request->file('file')?->getMimeType(), ['application/pdf', 'image/jpeg', 'image/png'], true), 422, '请选择 PDF 或图片凭证。');
                $draft = $drafts->save($request->user(), $context['id'], $context, true);
                $response = $this->storeUpload($request);
                $body = $response->getData(true);
                $uploaded = ReimbursementUpload::findOrFail($body['file']['id']);
                $uploadedPath = StoredAttachment::findOrFail($uploaded->stored_attachment_id)->logical_path;
                $uploaded->forceFill(['draft_id' => $draft->id, 'draft_operation' => $context['operation']])->save();
                $payload = $context['payload'];
                $payload['items'][$context['item']]['attachments'][] = $uploaded->id;
                abort_if(count($payload['items'][$context['item']]['attachments']) > 10, 422);
                $draft = $drafts->save($request->user(), $draft->id, ['revision' => $draft->revision, 'payload' => $payload]);

                $uploaded->forceFill(['draft_revision' => $draft->revision])->save();

                return response()->json([...$body, 'draft' => $drafts->present($draft)], 201);
            });
        } catch (\Throwable $error) {
            if ($uploadedPath) {
                $this->files->deleteUploaded($uploadedPath);
            }
            throw $error;
        }
    }

    private function storeUpload(Request $request): JsonResponse
    {
        abort_unless($request->user()->canDo('reimbursements.submit'), 403);
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:102400']]);
        $started = hrtime(true);
        $trace = (string) Str::uuid();
        $timings = [];
        $bytes = $request->file('file')->getSize();
        $stored = $this->files->upload($request->file('file'), function (string $stage, float $duration, bool $success) use (&$timings, $trace, $bytes): void {
            $timings[$stage] = round($duration, 1);
            Log::info('reimbursement.invoice_timing', ['trace' => $trace, 'stage' => $stage, 'bytes' => $bytes, 'duration_ms' => $timings[$stage], 'success' => $success]);
        });
        try {
            $upload = ReimbursementUpload::create(['user_id' => $request->user()->id, 'stored_attachment_id' => $stored->id]);
        } catch (\Throwable $error) {
            $this->files->deleteUploaded($stored->logical_path);
            throw $error;
        }

        return response()->json(['file' => ['id' => $upload->id, 'name' => $stored->original_name, 'mime' => $stored->mime_type, 'size' => $stored->size], 'timing' => ['trace' => $trace, 'server_ms' => round((hrtime(true) - $started) / 1e6, 1), ...$timings]], 201);
    }

    private function attachment(ReimbursementVersion $version, string $upload): StoredAttachment
    {
        $ids = collect($version->items)->flatMap(fn ($item) => array_column($item['attachments'], 'id'))->all();
        abort_unless(in_array($upload, $ids, true), 404);
        $row = ReimbursementUpload::whereKey($upload)->where('reimbursement_id', $version->reimbursement_id)->firstOrFail();

        return StoredAttachment::findOrFail($row->stored_attachment_id);
    }

    public function file(Request $request, ReimbursementVersion $version, string $upload): HttpResponse
    {
        $this->service->authorizeVersion($request->user(), $version);
        $stored = $this->attachment($version, $upload);

        return $this->verifiedFile($request, $stored, '发票缺失或校验失败，请联系管理员恢复文件。');
    }

    public function voucherPdfs(Request $request, ReimbursementVersion $version, ReimbursementVoucherPdfs $pdfs): JsonResponse
    {
        abort_unless($this->service->canViewVoucherPdfs($request->user(), $version), 403);

        return response()->json(['version_id' => $version->id, 'voucher_pdfs' => $pdfs->present($version)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function voucherPdf(Request $request, ReimbursementVersion $version, string $pdf): HttpResponse
    {
        abort_unless($this->service->canViewVoucherPdfs($request->user(), $version), 403);
        $voucher = ReimbursementVoucherPdf::with('storedAttachment')->where('version_id', $version->id)->findOrFail($pdf);
        abort_unless($voucher->hasCompletePdf(), 404);

        return $this->verifiedFile($request, $voucher->storedAttachment, '合并件暂不可用，请展开费用查看原件。');
    }

    private function verifiedFile(Request $request, StoredAttachment $stored, string $errorMessage): HttpResponse
    {
        try {
            $this->files->verify($stored->disk, $stored->object_key, $stored->size, $stored->sha256);
        } catch (\Throwable $error) {
            report($error);
            abort(422, $errorMessage);
        }
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $stored->mime_type];

        return Storage::disk($stored->disk)->response($stored->object_key, $stored->original_name, $headers, $request->boolean('inline') ? 'inline' : 'attachment');
    }

    public function zip(Request $request, ReimbursementVersion $version): BinaryFileResponse
    {
        $this->service->authorizeVersion($request->user(), $version);
        $bytes = collect($version->items)->flatMap(fn ($item) => $item['attachments'])->unique('id')->sum('size');
        abort_if($bytes > 200 * 1024 * 1024, 422, '发票合计超过 200 MB，请逐张下载。');
        $temp = tempnam(sys_get_temp_dir(), 'reimbursement-');
        $parts = [];
        $zip = new ZipArchive;
        try {
            if ($zip->open($temp, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('无法创建发票压缩包。');
            }
            $included = [];
            foreach ($version->items as $i => $item) {
                foreach ($item['attachments'] as $j => $file) {
                    if (isset($included[$file['id']])) {
                        continue;
                    }
                    $included[$file['id']] = true;
                    $stored = $this->attachment($version, $file['id']);
                    $this->files->verify($stored->disk, $stored->object_key, $stored->size, $stored->sha256);
                    $part = tempnam(sys_get_temp_dir(), 'invoice-');
                    $parts[] = $part;
                    $source = Storage::disk($stored->disk)->readStream($stored->object_key);
                    $target = fopen($part, 'wb');
                    try {
                        if (! is_resource($source) || stream_copy_to_stream($source, $target) !== (int) $stored->size) {
                            throw new \RuntimeException('发票读取不完整，请重试。');
                        }
                    } finally {
                        if (is_resource($source)) {
                            fclose($source);
                        }
                        fclose($target);
                    }
                    if (! hash_equals($stored->sha256, hash_file('sha256', $part))) {
                        throw new \RuntimeException('发票校验失败。');
                    }
                    $name = sprintf('%02d-%02d_', $i + 1, $j + 1).preg_replace('/[\\\\\/\x00-\x1f]/u', '_', $stored->original_name);
                    if (! $zip->addFile($part, $name)) {
                        throw new \RuntimeException('发票打包失败。');
                    }
                }
            }
            if (! $zip->close()) {
                throw new \RuntimeException('发票压缩包写入失败。');
            }

            return response()->download($temp, 'BX-'.$version->reimbursement_id.'-V'.$version->number.'-发票.zip', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
        } catch (\Throwable $error) {
            if ($zip->status === ZipArchive::ER_OK) {
                try {
                    $zip->close();
                } catch (\Throwable) {
                }
            }
            @unlink($temp);
            report($error);
            abort(422, '发票缺失、读取失败或压缩包无法完整生成，请重试或联系管理员。');
        } finally {
            foreach ($parts as $part) {
                @unlink($part);
            }
        }
    }

    public function notices(Request $request): JsonResponse|Response
    {
        $query = ReimbursementNotice::where('user_id', $request->user()->id)->whereNotLike('event', 'progress:%')->whereNotLike('event', 'approval:%:%');
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }
        $notices = $query->latest('id')->paginate(50)->withQueryString()->through(fn ($notice) => [...$notice->only(['id', 'version_id', 'event', 'message', 'read_at', 'created_at']), 'url' => route('reimbursements.show', $notice->version_id, false)]);

        $drafts = ReimbursementDraft::where('user_id', $request->user()->id)->whereNotNull('batch_id')->whereJsonLength('payload->items', '>', 0);
        if ($request->boolean('unread')) {
            $drafts->whereNull('viewed_at')->whereNull('version_id');
        }
        $aiDraftNotices = $drafts->latest('created_at')->orderByDesc('id')->paginate(20, ['*'], 'ai_page')->withQueryString()->through(fn ($draft) => [
            'id' => $draft->id,
            'version_id' => $draft->version_id,
            'title' => $draft->payload['title'] ?? '报销草稿',
            'read_at' => $draft->viewed_at ?? ($draft->version_id ? $draft->updated_at : null),
            'created_at' => $draft->created_at,
        ]);

        return $this->page($request, 'Notices', ['notices' => $notices, 'aiDraftNotices' => $aiDraftNotices]);
    }

    public function readNotice(Request $request, ReimbursementNotice $notice): JsonResponse
    {
        abort_unless($notice->user_id === $request->user()->id, 403);
        $notice->update(['read_at' => $notice->read_at ?? now()]);

        return response()->json(['ok' => true]);
    }
}
