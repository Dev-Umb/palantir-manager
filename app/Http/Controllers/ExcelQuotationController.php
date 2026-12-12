<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExcelQuotationRequest;
use App\Jobs\RunExcelQuotationTurn;
use App\Models\ExcelQuotationFile;
use App\Models\ExcelQuotationSession;
use App\Support\BusinessFileStorage;
use App\Support\ExcelQuotationEngine;
use App\Support\ExcelQuotationPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ExcelQuotationController extends Controller
{
    public function __construct(
        private BusinessFileStorage $storage,
        private ExcelQuotationEngine $engine,
        private ExcelQuotationPlanner $planner,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(ExcelQuotationSession::where('user_id', $request->user()->id)
            ->latest('updated_at')->orderByDesc('id')->paginate(20, ['id', 'title', 'status', 'updated_at']));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(ExcelQuotationSession::create(['user_id' => $request->user()->id])->refresh(), 201);
    }

    public function show(ExcelQuotationSession $session): JsonResponse
    {
        $session->load(['messages', 'files']);
        try {
            $card = $this->planner->activeCard($session);
        } catch (ValidationException $error) {
            $session->active_run_error = $error->getMessage();
            $session->parameter_ledger = [...$session->parameter_ledger, 'clarification_card' => null];

            return response()->json($session);
        }
        if ($card && $card !== $session->parameter_ledger['clarification_card']) {
            $session->parameter_ledger = [...$session->parameter_ledger, 'clarification_card' => $card];
            foreach ($session->messages as $message) {
                if ($message->cards && in_array($card['id'], array_column($message->cards, 'id'), true)) {
                    $message->cards = array_map(fn (array $item): array => ($item['id'] ?? null) === $card['id'] ? $card : $item, $message->cards);
                }
            }
        }

        return response()->json($session);
    }

    public function template(ExcelQuotationRequest $request, ExcelQuotationSession $session): JsonResponse
    {
        $file = $request->file('file');
        $bytes = $file->get();
        $extension = strtolower($file->getClientOriginalExtension());
        $name = preg_replace('/[[:cntrl:]\/\\\\]/u', '_', $request->validated('original_name') ?: $file->getClientOriginalName());
        $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 150).'.'.$extension;
        $blueprint = $this->engine->inspect($bytes, $extension);
        if (! collect($blueprint['sheets'])->contains(fn (array $sheet): bool => ! empty($sheet['item_rows']) && ! empty($sheet['targets']))) {
            throw ValidationException::withMessages(['file' => '未识别到可填写的报价明细，请检查名称、单位、数量及金额表头。']);
        }
        $this->withFile($session, $name, $bytes, [], function (ExcelQuotationSession $current, ExcelQuotationFile $file) use ($blueprint): void {
            $current->update(['title' => $file->original_name, 'template_file_id' => $file->id, 'workbook_blueprint' => $blueprint, 'status' => 'clarifying']);
            $current->messages()->create(['role' => 'user', 'cards' => [$file->card()]]);
            $sheets = collect($blueprint['sheets']);
            $highlights = $sheets->flatMap(fn (array $sheet) => collect($sheet['headers'])->filter(fn (array $h): bool => $h['fill_rgb'] !== null)
                ->map(fn (array $h): string => $h['column'].' '.Str::afterLast($h['label'], ' / ')));
            $current->messages()->create(['role' => 'assistant', 'cards' => [[
                'type' => 'template_blueprint', 'sheets' => $sheets->count(), 'columns' => $sheets->max('max_col'),
                'item_count' => $sheets->sum(fn (array $s): int => count($s['item_rows'])),
                'merged_count' => $sheets->sum(fn (array $s): int => count($s['merged_ranges'])),
                'highlights' => $highlights->values()->all(), 'anomalies' => $sheets->pluck('anomalies')->flatten()->all(),
            ]]]);
        });

        return $this->show($session->refresh());
    }

    public function message(ExcelQuotationRequest $request, ExcelQuotationSession $session): JsonResponse
    {
        $input = $request->validated();
        $message = DB::transaction(function () use ($session, $input, $request) {
            $current = ExcelQuotationSession::lockForUpdate()->findOrFail($session->id);
            $existing = $current->messages()->where('client_request_id', $input['client_request_id'])->first();
            $answers = isset($input['answers']) ? ['choices' => $input['answers'], 'inputs' => $input['inputs'] ?? []] : null;
            if ($existing) {
                $previous = $existing->answers;
                if ($previous && ! isset($previous['choices'])) {
                    $previous = ['choices' => $previous, 'inputs' => []];
                }
                abort_if(Arr::sortRecursive($previous ?? []) !== Arr::sortRecursive($answers ?? [])
                    || (! $answers && $existing->content !== $input['content']), 409, '请求编号已被使用。');

                return $existing;
            }
            abort_if($current->busy() || ! $current->template_file_id, 409, '请上传模板并等待当前任务完成。');
            if ($answers) {
                $card = $this->planner->activeCard($current);
                abort_unless($card && $card['id'] === $input['card_id'], 409, '问题已更新，请重新选择。');
                $input['content'] = $request->confirmationContent($card);
            }
            $message = $current->messages()->create(['role' => 'user', 'content' => $input['content'], 'answers' => $answers,
                'client_request_id' => $input['client_request_id'], 'status' => 'queued']);
            $current->update(['active_run_status' => 'queued', 'active_run_error' => null, 'status' => 'clarifying', 'fill_plan' => null]);
            RunExcelQuotationTurn::dispatch($message->id)->afterCommit();

            return $message;
        });

        return response()->json($message, 202);
    }

    public function adjust(ExcelQuotationRequest $request, ExcelQuotationSession $session): JsonResponse
    {
        DB::transaction(function () use ($session, $request): void {
            $current = ExcelQuotationSession::lockForUpdate()->findOrFail($session->id);
            $this->checkVersion($current, $request->integer('plan_version'));
            [$plan,$ledger] = $this->planner->adjust($current, $request->validated());
            $current->publishPlan($plan, $ledger);
        });

        return $this->show($session->refresh());
    }

    public function generate(ExcelQuotationRequest $request, ExcelQuotationSession $session): JsonResponse
    {
        $this->checkVersion($session, $request->integer('plan_version'));
        $template = $session->files()->where('user_id', $session->user_id)->findOrFail($session->template_file_id);
        $original = Storage::disk($template->stored_disk)->get($template->stored_path);
        abort_unless(is_string($original) && hash_equals($template->sha256, hash('sha256', $original)), 409, '模板校验失败。');
        $result = $this->engine->fill($original, pathinfo($template->original_name, PATHINFO_EXTENSION), $session->workbook_blueprint, $session->fill_plan);
        $bytes = $result['bytes'];
        unset($result['bytes']);
        $meta = [...$result, 'plan_version' => $session->plan_version, 'totals' => $session->fill_plan['totals'], 'total_yuan' => $session->fill_plan['total_yuan']];
        $this->withFile($session, $session->title, $bytes, $meta, function (ExcelQuotationSession $current, ExcelQuotationFile $file): void {
            $current->update(['latest_output_file_id' => $file->id, 'status' => 'generated']);
            $current->messages()->create(['role' => 'assistant', 'cards' => [$file->card()]]);
        });

        return $this->show($session->refresh());
    }

    public function download(ExcelQuotationSession $session, ExcelQuotationFile $file): StreamedResponse
    {
        abort_unless($file->session_id === $session->id && $file->user_id === $session->user_id, 404);

        return Storage::disk($file->stored_disk)->download($file->stored_path, $file->original_name,
            ['Content-Type' => $file->mime_type, 'X-Content-Type-Options' => 'nosniff']);
    }

    private function checkVersion(ExcelQuotationSession $session, int $version): void
    {
        abort_if($session->busy() || ! $session->fill_plan || $version !== $session->plan_version, 409, '核对表已更新，请按最新版本操作。');
    }

    private function withFile(ExcelQuotationSession $session, string $name, string $bytes, array $meta, callable $save): void
    {
        $extension = $meta ? 'xlsx' : pathinfo($name, PATHINFO_EXTENSION);
        $kind = $meta ? 'output' : 'template';
        $key = 'excel-quotations/'.$session->id.'/'.$kind.'-'.Str::uuid().'.'.$extension;
        $mime = $extension === 'xls' ? 'application/vnd.ms-excel' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $hash = hash('sha256', $bytes);
        $size = strlen($bytes);
        try {
            $this->storage->writeVerified($key, $stream, $size, $hash, $mime);
            DB::transaction(function () use ($session, $meta, $kind, $name, $key, $mime, $size, $hash, $save): void {
                $current = ExcelQuotationSession::lockForUpdate()->findOrFail($session->id);
                $revision = 0;
                if ($meta) {
                    $this->checkVersion($current, $meta['plan_version']);
                    $revision = $current->files()->reorder()->max('revision') + 1;
                    $name = pathinfo($name, PATHINFO_FILENAME).'_已填报价_v'.$revision.'.xlsx';
                } else {
                    abort_if($current->template_file_id, 409, '如需更换模板，请新建报价。');
                }
                $file = $current->files()->create(['user_id' => $current->user_id, 'kind' => $kind, 'revision' => $revision, 'original_name' => $name,
                    'stored_disk' => $this->storage->diskName(), 'stored_path' => $key, 'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => $hash, 'meta' => $meta]);
                $save($current, $file);
            });
        } catch (Throwable $error) {
            $this->storage->deleteUploaded($key);
            throw $error;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
