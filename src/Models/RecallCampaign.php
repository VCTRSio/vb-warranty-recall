<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;

class RecallCampaign extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'warranty_recall_campaigns';

    protected $guarded = [];

    protected $casts = [
        'affected_vehicle_count' => 'integer',
        'open_match_count' => 'integer',
        'is_active' => 'boolean',
        'first_detected_at' => 'datetime',
    ];
}
