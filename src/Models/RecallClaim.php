<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string|null $recall_match_id
 * @property string $vin
 * @property string|null $claim_number
 * @property string|null $manufacturer
 * @property string|null $component
 * @property string|null $description
 * @property string $status
 * @property Carbon|null $status_updated_at
 * @property string|null $status_updated_by
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $denied_at
 * @property Carbon|null $paid_at
 * @property bool $is_stalled
 * @property Carbon|null $stalled_flagged_at
 * @property string|null $amount
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by_id
 * @property string|null $delete_reason
 * @property Carbon|null $edited_at
 * @property string|null $edited_by_id
 * @property int $edit_count
 */
class RecallClaim extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'warranty_recall_claims';

    protected $casts = [
        'is_stalled' => 'boolean',
        'status_updated_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'denied_at' => 'datetime',
        'paid_at' => 'datetime',
        'stalled_flagged_at' => 'datetime',
    ];
}
