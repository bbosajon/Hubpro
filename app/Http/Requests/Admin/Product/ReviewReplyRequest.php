<?php

namespace App\Http\Requests\Admin\Product;

use App\Http\Requests\BaseRequest;

class ReviewReplyRequest extends BaseRequest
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
            'review_id' => ['required', 'integer', 'min:1'],
            'reply_text' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'review_id.required' => translate('Please select a review to reply to.'),
            'review_id.integer' => translate('Please select a review to reply to.'),
            'review_id.min' => translate('Choose a valid review'),
            'reply_text.required' => translate('Write a reply to the review'),
            'reply_text.string' => translate('Write the reply as plain text'),
        ];
    }
}
