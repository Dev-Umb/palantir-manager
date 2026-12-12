<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ExcelQuotationRequest extends FormRequest
{
    public function rules(): array
    {
        $version = ['required', 'integer', 'min:1'];
        $amount = ['sometimes', 'numeric', 'gt:0', 'regex:/^\d{1,12}(\.\d{1,8})?$/D'];

        return match ($this->route()->getActionMethod()) {
            'template' => ['original_name' => ['sometimes', 'string', 'max:255'], 'file' => ['required', 'file', 'extensions:xlsx,xls', 'max:'.intdiv(config('quotation.excel_assistant.max_file_bytes'), 1024)]],
            'message' => [
                'file' => ['prohibited'], 'images' => ['prohibited'], 'attachments' => ['prohibited'],
                'client_request_id' => ['required', 'uuid'],
                'content' => ['required_without:answers', 'string', 'max:12000'],
                'answers' => ['required_without:content', 'array', 'min:1', 'max:5'],
                'answers.*' => ['string', 'max:80'],
                'card_id' => ['required_with:answers', 'uuid'],
            ],
            'adjust' => [
                'plan_version' => $version,
                'sheet' => ['required_with:unit_price_cny,qty', 'string', 'max:31'],
                'row' => ['required_with:unit_price_cny,qty', 'integer', 'min:1'],
                'unit_price_cny' => $amount, 'qty' => $amount, 'fx_rate' => $amount,
                'target_columns' => ['sometimes', 'in:core,cny'],
            ],
            'generate' => ['plan_version' => $version],
        };
    }
}
