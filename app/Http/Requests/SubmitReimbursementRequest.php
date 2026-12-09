<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitReimbursementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canDo('reimbursements.submit') === true && ! $this->user()->isTimebookOperator();
    }

    public function rules(): array
    {
        $manual = $this->boolean('manual_submission');
        $textRequirement = $manual ? 'nullable' : 'required';

        return [
            'manual_submission' => ['sometimes', 'boolean'],
            'draft_id' => ['nullable', 'uuid'],
            'draft_revision' => ['required_with:draft_id', 'integer', 'min:1'],
            'submission_key' => ['required', 'uuid'],
            'reimbursement_id' => ['nullable', 'integer'],
            'expected_version' => ['required_with:reimbursement_id', 'integer', 'min:1'],
            'batch_review_confirmed' => ['sometimes', 'boolean'],
            'title' => [$textRequirement, 'string', 'max:120'],
            'type' => ['required', Rule::in(config('reimbursements.types'))],
            'note' => ['required', 'string', 'max:4000'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.config('reimbursements.max_items')],
            'items.*' => ['required', 'array'],
            'items.*.category' => ['nullable', Rule::in(config('reimbursements.categories'))],
            'items.*.voucher_label' => ['nullable', Rule::in(config('reimbursements.voucher_labels'))],
            'items.*.kind' => ['nullable', Rule::in(['invoice', 'receipt', 'payment'])],
            'items.*.payment_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.invoice_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.description' => [$textRequirement, 'string', 'max:500'],
            'items.*.amount' => [$textRequirement, 'regex:/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,2})?$/'],
            'items.*.evidence_source' => ['nullable', 'array:upload_id,candidate_id'],
            'items.*.evidence_source.upload_id' => ['required_with:items.*.evidence_source', 'uuid'],
            'items.*.evidence_source.candidate_id' => ['required_with:items.*.evidence_source', 'string', 'regex:/^[0-9]{1,2}-[0-9]{1,3}$/'],
            'items.*.attachments' => [$manual ? 'present' : 'required', 'array', 'max:10'],
            'items.*.attachments.*' => ['required', 'uuid'],
            'cc' => ['present', 'array', 'max:50'],
            'cc.*' => ['integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'wechat_subscribed' => ['sometimes', 'boolean'],
        ];
    }
}
