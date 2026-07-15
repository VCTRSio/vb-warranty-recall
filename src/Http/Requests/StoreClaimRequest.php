<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreClaimRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vin' => 'required|string|min:11|max:17',
            'recall_match_id' => 'nullable|uuid',
            'claim_number' => 'nullable|string|max:100',
            'manufacturer' => 'nullable|string|max:100',
            'component' => 'nullable|string|max:200',
            'description' => 'nullable|string|max:2000',
            'amount' => 'nullable|string|max:50',
        ];
    }
}
