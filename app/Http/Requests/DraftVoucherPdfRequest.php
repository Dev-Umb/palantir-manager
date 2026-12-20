<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DraftVoucherPdfRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->id === $this->route('draft')->user_id && ! $this->user()->isCashier();
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1'], 'retry_failed' => ['sometimes', 'boolean']];
    }
}
