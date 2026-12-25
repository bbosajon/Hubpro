<?php

namespace App\Http\Requests\Admin\Setting\Storage;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            's3_key' => 'required|string|max:500',
            's3_secret' => 'required|string|max:500',
            's3_region' => 'required|string|max:100',
            's3_bucket' => 'required|string|max:255',
            's3_endpoint' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            's3_key.required' => translate('Enter the access key to test the connection'),
            's3_key.string' => translate('The access key must be text'),
            's3_key.max' => translate('The access key may not be longer than 500 characters'),
            's3_secret.required' => translate('Enter the secret key to test the connection'),
            's3_secret.string' => translate('The secret key must be text'),
            's3_secret.max' => translate('The secret key may not be longer than 500 characters'),
            's3_region.required' => translate('Enter the region to test the connection'),
            's3_region.string' => translate('The region must be text'),
            's3_region.max' => translate('The region may not be longer than 100 characters'),
            's3_bucket.required' => translate('Enter the bucket name to test the connection'),
            's3_bucket.string' => translate('The bucket name must be text'),
            's3_bucket.max' => translate('The bucket name may not be longer than 255 characters'),
            's3_endpoint.string' => translate('The endpoint must be text'),
            's3_endpoint.max' => translate('The endpoint may not be longer than 500 characters'),
        ];
    }
}
