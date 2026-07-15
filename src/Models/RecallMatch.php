<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string|null $vehicle_id
 * @property string $vin
 * @property string|null $make
 * @property string|null $model
 * @property string|null $model_year
 * @property string $campaign_number
 * @property string|null $manufacturer
 * @property string|null $component
 * @property string|null $summary
 * @property string|null $consequence
 * @property string|null $remedy
 * @property string|null $report_received_date
 * @property int|null $potential_units_affected
 * @property string $severity
 * @property string $status
 * @property Carbon|null $status_updated_at
 * @property string|null $status_updated_by
 * @property string|null $customer_id
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $outreach_task_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class RecallMatch extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'warranty_recall_matches';

    protected $guarded = [];

    protected $casts = [
        'potential_units_affected' => 'integer',
        'status_updated_at' => 'datetime',
    ];
}
