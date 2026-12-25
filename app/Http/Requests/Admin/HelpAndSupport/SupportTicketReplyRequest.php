<?php

namespace App\Http\Requests\Admin\HelpAndSupport;

use App\Http\Requests\BaseRequest;
use App\Rules\DisallowedExtension;
use App\Services\New\SupportTicket\SupportTicketConvService;

class SupportTicketReplyRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'replay' => ['nullable', 'string', 'max:'.SupportTicketConvService::ADMIN_MESSAGE_MAX_LENGTH],
            'media.*' => getRulesStringForImageValidation(
                rules: ['nullable'],
                skipMimes: ['.svg'],
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true,
            ),
            'file.*' => [
                'nullable',
                'file',
                getFileUploadFormats(type: 'file', asRule: true),
                'max:'.getFileUploadMaxSize(type: 'file', unit: 'kb'),
                new DisallowedExtension,
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'replay.string' => translate('Type something'),
            'replay.max' => translate('You cannot send text longer than :count characters', ['count' => SupportTicketConvService::ADMIN_MESSAGE_MAX_LENGTH]),
            'media.*.mimes' => translate('Image format must be').' '.getFileUploadFormats(skip: ['.svg'], asBladeMessage: true),
            'media.*.max' => translate('Image size exceeds maximum size').' '.getFileUploadMaxSize().'MB',
            'file.*.file' => translate('The attachment must be a valid file'),
            'file.*.mimes' => translate('File format must be').' '.getFileUploadFormats(type: 'file', asBladeMessage: true),
            'file.*.max' => translate('File size exceeds maximum size').' '.getFileUploadMaxSize(type: 'file').'MB',
        ];
    }
}
