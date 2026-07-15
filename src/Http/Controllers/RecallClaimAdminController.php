<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;

class RecallClaimAdminController extends AdminController
{
    protected function model(): string
    {
        return RecallClaim::class;
    }

    protected function rules(): array
    {
        // Reconciled to core admin-router.ts::claimPatchSchema (L21-29):
        // claimNumber / description / status / amount / notes.
        return [
            'claim_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'status' => ['sometimes', 'in:submitted,pending,approved,denied,reopened,paid'],
            'amount' => ['sometimes', 'nullable', 'string', 'max:50'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ];
    }

    protected function permission(): string
    {
        return 'recall.admin.manage.rooftop';
    }

    protected function procedurePrefix(): string
    {
        return 'vb-warranty-recall';
    }
}
