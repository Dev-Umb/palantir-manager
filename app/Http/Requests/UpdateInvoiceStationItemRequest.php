<?php

namespace App\Http\Requests;

use App\Actions\InvoiceStationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceStationItemRequest extends FormRequest
{
    public function authorize(InvoiceStationService $station): bool
    {
        $station->authorize($this->user());

        return true;
    }

    public function rules(): array
    {
        $fields = [
            'category' => ['required', Rule::in(config('reimbursements.categories'))],
            'amount' => ['required', 'numeric', 'gt:0', 'regex:/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,2})?$/D'],
            'occurred_on' => ['nullable', 'date_format:Y-m-d'],
            'voucher_label' => ['nullable', Rule::in(config('reimbursements.voucher_labels'))],
            'summary' => ['required', 'string', 'max:200'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
        ];
        $rules = ['revision' => ['required', 'integer', 'min:0']];
        if (! $this->has('items')) {
            return $rules + $fields;
        }
        $rules['items'] = ['required', 'array', 'list', 'min:1', 'max:100'];
        $rules['items.*'] = ['required', 'array:id,'.implode(',', array_keys($fields))];
        $rules['items.*.id'] = ['nullable', 'string', 'max:100'];
        foreach ($fields as $field => $checks) {
            $rules['items.*.'.$field] = $checks;
        }

        return $rules;
    }
}
