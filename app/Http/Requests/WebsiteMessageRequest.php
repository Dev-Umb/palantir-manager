<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebsiteMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('visitor_hash');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'request_id' => ['required', 'uuid'],
            'message' => ['required', 'string', 'max:4000', 'not_regex:/\x00/'],
            'website' => ['prohibited'],
        ];
        if ($this->routeIs('website.visitor.start')) {
            $rules += [
                'channel' => ['required', Rule::in(['rfq', 'chat'])],
                'language' => ['required', Rule::in(['en', 'zh-CN'])],
                'source' => ['required', 'string', 'max:160', 'regex:~^/(?:zh/)?(?:[a-z0-9-]+\.html)?\z~'],
                'name' => ['nullable', 'required_if:channel,rfq', 'string', 'max:120', 'not_regex:/[\x00-\x1f]/'],
                'email' => ['nullable', 'required_if:channel,rfq', 'string', 'email:rfc', 'max:180', 'not_regex:/[\x00-\x1f]/'],
                'company' => ['nullable', 'string', 'max:120'],
                'product' => ['nullable', 'required_if:channel,rfq', 'string', 'max:120'],
                'project' => ['nullable', 'string', 'max:160'],
                'destination' => ['nullable', 'string', 'max:120'],
            ];
        } else {
            $rules['message'][] = 'max:2000';
        }

        return $rules;
    }

    public function validationData(): array
    {
        return $this->json()->all();
    }
}
