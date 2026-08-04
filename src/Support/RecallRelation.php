<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges. The core
 * App\Support\EntityRelation const set has no recall-specific value and link() does not validate
 * against it, so warranty-recall defines its own — keeping the Expand pass zero-core. Promotion
 * of these into the shared core vocabulary is a future touchpoint (once a reader plugin needs the
 * canonical string cross-plugin).
 */
final class RecallRelation
{
    /** A recall match affects an inventory-hub vehicle (source=match, target=inventory.vehicle). */
    public const AFFECTS = 'affects';

    /** A recall match's outreach targets a canonical customer (source=match, target=customer). */
    public const OUTREACH_TO = 'outreach_to';

    /** Stable source_type token for warranty-recall match edges. */
    public const MATCH_SOURCE_TYPE = 'vb-warranty-recall.match';

    /** Stable target_type tokens. */
    public const INVENTORY_VEHICLE_TARGET_TYPE = 'inventory.vehicle';

    public const CUSTOMER_TARGET_TYPE = 'customer';
}
