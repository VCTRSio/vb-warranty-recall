<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;

class RecallTimelineEvent extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'warranty_recall_timeline';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected $casts = [
        'occurred_at' => 'datetime',
    ];
}
