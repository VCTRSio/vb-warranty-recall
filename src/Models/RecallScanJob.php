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
 * @property string $status
 * @property int $total_vins
 * @property int $scanned_vins
 * @property int $matches_found
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property string|null $error_message
 * @property string|null $triggered_by
 * @property string $trigger_source
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class RecallScanJob extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'warranty_recall_scan_jobs';

    protected $guarded = [];

    protected $casts = [
        'total_vins' => 'integer',
        'scanned_vins' => 'integer',
        'matches_found' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
