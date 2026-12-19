<?php

namespace App\Http\Controllers;

use App\Actions\ReimbursementBatchService;
use App\Models\ReimbursementBatch;
use App\Models\ReimbursementBatchFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ReimbursementBatchController extends Controller
{
    public function __construct(private ReimbursementBatchService $service) {}

    private function access(Request $request, ?ReimbursementBatch $batch = null): void
    {
        abort_unless(config('reimbursements.batch_enabled'), 503, '批量报销暂未开放。');
        abort_unless($request->user()->canDo('reimbursements.submit') && ! $request->user()->isTimebookOperator(), 403);
        if ($batch) {
            $this->service->authorize($request->user(), $batch);
        }
    }

    private function ownedFile(ReimbursementBatch $batch, string $file): ReimbursementBatchFile
    {
        return ReimbursementBatchFile::where('batch_id', $batch->id)->findOrFail($file);
    }

    public function index(Request $request): JsonResponse
    {
        $this->access($request);

        return response()->json(['records' => ReimbursementBatch::where('user_id', $request->user()->id)->where('source', 'upload')->latest()->paginate(20)->through(fn ($b) => $this->service->present($b, false))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->access($request);
        $data = $request->validate(['id' => ['required', 'uuid'], ...($request->has('files') ? $this->groupRules(config('reimbursements.max_batch_files')) : [])]);
        $batch = ReimbursementBatch::firstOrCreate(['id' => $data['id']], ['user_id' => $request->user()->id]);
        $this->service->authorize($request->user(), $batch);

        if (isset($data['files']) && $batch->status === 'uploading') {
            $this->service->reserveMany($batch, $data['files']);
        }

        return response()->json(['batch' => $this->service->present($batch)], 201);
    }

    public function show(Request $request, ReimbursementBatch $batch): JsonResponse
    {
        $this->access($request, $batch);

        return response()->json(['batch' => $this->service->present($batch)]);
    }

    public function reserve(Request $request, ReimbursementBatch $batch): JsonResponse
    {
        $this->access($request, $batch);
        $file = $this->service->reserve($batch, $request->validate($this->fileRules()));

        return response()->json($this->signedUpload($file))->header('Cache-Control', 'no-store');
    }

    public function bulkReserve(Request $request, ReimbursementBatch $batch): JsonResponse
    {
        $this->access($request, $batch);
        $data = $request->validate($this->groupRules(50));
        $files = $this->service->reserveMany($batch, $data['files']);

        return response()->json(['files' => array_map($this->signedUpload(...), $files)])->header('Cache-Control', 'no-store');
    }

    private function groupRules(int $max): array
    {
        $rules = ['files' => ['required', 'array', 'list', 'min:1', 'max:'.$max], 'files.*' => ['required', 'array:id,name,size,mime']];
        foreach ($this->fileRules() as $key => $rule) {
            $rules['files.*.'.$key] = $rule;
        }
        $rules['files.*.id'][] = 'distinct';

        return $rules;
    }

    private function fileRules(): array
    {
        return ['id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:200', 'regex:/\.(pdf|jpe?g|png)$/i'], 'size' => ['required', 'integer', 'min:1', 'max:104857600'], 'mime' => ['required', Rule::in(['application/pdf', 'image/jpeg', 'image/png'])]];
    }

    private function signedUpload(ReimbursementBatchFile $file): array
    {
        if ($file->status !== 'uploading') {
            return ['file_id' => $file->id, 'confirmed' => true];
        }
        $signed = Storage::disk($file->disk)->temporaryUploadUrl($file->object_key.'.upload', now()->addMinutes(10), ['ContentType' => $file->mime, 'ContentLength' => $file->size]);
        $headers = [];
        foreach ($signed['headers'] as $key => $value) {
            if (! in_array(strtolower($key), ['host', 'content-length'], true)) {
                $headers[$key] = is_array($value) ? implode(',', $value) : $value;
            }
        }

        return ['file_id' => $file->id, 'confirmed' => false, 'url' => $signed['url'], 'headers' => $headers];
    }

    public function confirm(Request $request, ReimbursementBatch $batch, string $file): JsonResponse
    {
        $this->access($request, $batch);
        $this->service->confirm($this->ownedFile($batch, $file));

        return response()->json(['ok' => true]);
    }

    public function bulkConfirm(Request $request, ReimbursementBatch $batch): JsonResponse
    {
        $this->access($request, $batch);
        $data = $request->validate(['files' => ['required', 'array', 'list', 'min:1', 'max:30'], 'files.*' => ['required', 'uuid', 'distinct']]);
        $files = $this->service->files($batch)->whereKey($data['files'])->get()->keyBy('id');
        abort_unless($files->count() === count($data['files']), 404);
        $results = [];
        foreach ($files as $file) {
            try {
                $this->service->confirm($file);
                $results[] = ['file_id' => $file->id, 'confirmed' => true];
            } catch (HttpExceptionInterface $error) {
                $results[] = ['file_id' => $file->id, 'confirmed' => false, 'message' => $error->getMessage()];
            }
        }

        return response()->json(['files' => $results]);
    }

    public function start(Request $request, ReimbursementBatch $batch): JsonResponse
    {
        $this->access($request, $batch);
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.config('reimbursements.max_batch_files')],
            'files.*' => ['uuid', 'distinct'], 'draft_notice' => ['sometimes', 'boolean'],
        ]);
        $this->service->start($batch, $data['files'], $request->boolean('draft_notice'));

        return response()->json(['batch' => $this->service->present($batch->refresh())]);
    }
}
