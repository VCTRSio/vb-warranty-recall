<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;

class RecallVehicle extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'warranty_recall_vehicles';

    protected $guarded = [];

    protected $casts = [
        'raw_decode_json' => 'array',
        'last_scanned_at' => 'datetime',
    ];
}
