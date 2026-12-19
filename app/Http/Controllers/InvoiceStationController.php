<?php

namespace App\Http\Controllers;

use App\Actions\InvoiceStationService;
use App\Actions\ReimbursementDraftService;
use App\Http\Requests\UpdateInvoiceStationItemRequest;
use App\Models\InvoiceStationItem;
use App\Models\StoredAttachment;
use App\Support\InvoiceStationDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceStationController extends Controller
{
    public function __construct(private InvoiceStationService $station, private InvoiceStationDetails $details) {}

    public function index(Request $request): JsonResponse
    {
        $this->station->authorize($request->user());
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['available', 'in_progress', 'reimbursed'])],
            'category' => ['nullable', Rule::in([...config('reimbursements.categories'), '多类费用'])],
            'month' => ['nullable', 'date_format:Y-m'], 'q' => ['nullable', 'string', 'max:200'],
            'recognition' => ['nullable', Rule::in(['queued', 'processing', ...InvoiceStationItem::FINISHED])],
            'sort' => ['nullable', Rule::in(['occurred_desc', 'uploaded_desc', 'amount_desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->station->listing($request->user(), $filters))->header('Cache-Control', 'private, no-store');
    }

    public function reserve(Request $request): JsonResponse
    {
        $this->station->authorize($request->user());
        $data = $request->validate([
            'files' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'files.*' => ['required', 'array:id,name,size,mime'],
            'files.*.id' => ['required', 'uuid', 'distinct:ignore_case'],
            'files.*.name' => ['required', 'string', 'max:200', 'regex:/\.(pdf|jpe?g|png)$/iD'],
            'files.*.size' => ['required', 'integer', 'min:1', 'max:104857600'],
            'files.*.mime' => ['required', Rule::in(['application/pdf', 'image/jpeg', 'image/png'])],
        ]);

        return response()->json(['files' => $this->station->reserveMany($request->user(), $data['files'])])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request): JsonResponse
    {
        $this->station->authorize($request->user());
        $data = $request->validate([
            'files' => ['required', 'array', 'list', 'min:1', 'max:30'], 'files.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]);

        return response()->json(['files' => $this->station->confirm($request->user(), $data['files'])]);
    }

    public function preview(Request $request, string $item): StreamedResponse
    {
        $this->station->authorize($request->user());
        $row = InvoiceStationItem::where('user_id', $request->user()->id)->whereNotNull('stored_attachment_id')->findOrFail($item);
        $file = StoredAttachment::where('disk', $row->disk)->where('object_key', $row->object_key)
            ->where('mime_type', $row->mime)->findOrFail($row->stored_attachment_id);

        return Storage::disk($file->disk)->response($file->object_key, basename($file->original_name), [
            'Content-Type' => $file->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(UpdateInvoiceStationItemRequest $request, string $item): JsonResponse
    {
        $updated = $this->station->update($request->user(), $item, $request->validated());

        return response()->json(['item' => $this->details->present($updated)]);
    }

    public function retry(Request $request, string $item): JsonResponse
    {
        $this->station->authorize($request->user());

        return response()->json(['item' => $this->details->present($this->station->retry($request->user(), $item))]);
    }

    public function destroy(Request $request, string $item): JsonResponse
    {
        $this->station->authorize($request->user());
        $this->station->delete($request->user(), $item);

        return response()->json(['deleted' => true]);
    }

    public function createDraft(Request $request, ReimbursementDraftService $drafts): JsonResponse
    {
        $this->station->authorize($request->user());
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'list', 'min:1', 'max:'.config('reimbursements.max_batch_files')],
            'item_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ], ['item_ids.max' => '每单最多选择 :max 份发票。']);
        $draft = $this->station->createDraft($request->user(), $data['item_ids']);

        return response()->json(['draft_id' => $draft->id, 'draft' => $drafts->present($draft),
            'url' => route('reimbursements.drafts.show', $draft->id, false)], 201);
    }
}
