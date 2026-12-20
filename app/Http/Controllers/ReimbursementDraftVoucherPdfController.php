<?php

namespace App\Http\Controllers;

use App\Actions\ReimbursementDraftVoucherPdfs;
use App\Http\Requests\DraftVoucherPdfRequest;
use App\Models\ReimbursementDraft;
use App\Support\BusinessFileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ReimbursementDraftVoucherPdfController extends Controller
{
    public function __construct(private ReimbursementDraftVoucherPdfs $pdfs) {}

    public function prepare(DraftVoucherPdfRequest $request, ReimbursementDraft $draft): JsonResponse
    {
        $revision = $request->integer('revision');
        $pdfs = $this->pdfs->prepare($request->user(), $draft->id, $revision, $request->boolean('retry_failed'));

        return response()->json(['revision' => $revision, 'voucher_pdfs' => $pdfs], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function file(DraftVoucherPdfRequest $request, ReimbursementDraft $draft, string $pdf, BusinessFileStorage $storage): Response
    {
        $file = $this->pdfs->file($request->user(), $draft, $request->integer('revision'), $pdf);
        try {
            $storage->verify('local', $file->key(), $file->size, $file->sha256);
        } catch (Throwable $error) {
            report($error);
            $file->discard();
            abort(422, '草稿合并件已失效，请刷新后重试。');
        }

        return Storage::disk('local')->response($file->key(), $file->filename(), [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], $request->boolean('inline') ? 'inline' : 'attachment');
    }
}
