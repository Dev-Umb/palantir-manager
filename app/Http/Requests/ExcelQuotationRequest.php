<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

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
                'answers' => ['required_without:content', 'prohibits:content', 'array', 'min:1', 'max:5'],
                'answers.*' => ['string', 'max:80'],
                'card_id' => ['required_with:answers', 'uuid'],
                'inputs' => ['sometimes', 'prohibits:content', 'array', 'max:5'],
                'inputs.*' => ['array'],
                'inputs.*.*' => ['nullable', 'string', 'max:2000'],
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

    /** @param array{id:string,questions:array} $card */
    public function confirmationContent(array $card): string
    {
        $answers = $this->validated('answers');
        $inputs = $this->validated('inputs', []);
        $questions = array_column($card['questions'], null, 'key');
        if (array_diff_key($answers, $questions) || array_diff_key($inputs, $questions)) {
            throw ValidationException::withMessages(['answers' => '提交的问题不属于当前确认卡。']);
        }

        $labels = [];
        foreach ($questions as $key => $question) {
            $option = collect($question['options'])->firstWhere('value', '===', $answers[$key] ?? null);
            if (! $option) {
                throw ValidationException::withMessages(["answers.$key" => '请完整选择所有问题。']);
            }
            $fields = array_column($option['fields'] ?? [], null, 'key');
            $values = $inputs[$key] ?? [];
            if (array_diff_key($values, $fields)) {
                throw ValidationException::withMessages(["inputs.$key" => '请只填写当前选项中的字段。']);
            }
            if (! $fields || in_array($option['value'], ['web', 'included'], true)) {
                $labels[] = $option['label'];
            } elseif ($option['value'] === 'custom_fx') {
                $labels[] = '填全部核心列';
            }
            $filled = 0;
            foreach ($fields as $name => $field) {
                $value = $values[$name] ?? '';
                if ($value === '') {
                    if ($field['required']) {
                        throw ValidationException::withMessages(["inputs.$key.$name" => '请填写'.$field['label'].'。']);
                    }

                    continue;
                }
                if ($field['input_type'] === 'digit' && (! preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D', $value) || (float) $value <= 0)) {
                    throw ValidationException::withMessages(["inputs.$key.$name" => $field['label'].'须为正数，整数最多 12 位，小数最多 8 位。']);
                }
                $labels[] = trim($field['label'].' '.$value.' '.$field['unit']);
                $filled++;
            }
            if ($key === 'remaining' && $option['value'] === 'custom_prices') {
                if (! $filled) {
                    throw ValidationException::withMessages(['inputs.remaining' => '请至少填写一项单价。']);
                }
                if ($filled < count($fields)) {
                    $labels[] = '其余未报价行留空';
                }
            }
        }

        return implode('，', $labels);
    }
}
