<?php

namespace App\Http\Requests\Vendor\Review;

use App\Http\Requests\BaseRequest;
use Illuminate\Validation\Rule;

class ReplyRequest extends BaseRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reply_text'))) {
            $this->merge(['reply_text' => strip_tags($this->input('reply_text'))]);
        }
    }

    public function rules(): array
    {
        return [
            'reply_text' => ['required', 'string'],
            'review_id' => [Rule::requiredIf(fn (): bool => $this->route('id') === null), 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'review_id.required' => translate('Please select a review to reply to.'),
            'review_id.integer' => translate('Please select a review to reply to.'),
            'reply_text.required' => translate('Write a reply to the review'),
            'reply_text.string' => translate('Write the reply as plain text'),
            'review_id.min' => translate('Choose a valid review'),
        ];
    }
}
