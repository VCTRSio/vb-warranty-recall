<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

use App\Support\EntityRelation;
use App\Support\EntityType;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges. Both halves
 * now ALIAS the core registries:
 *
 *  - relation VERBS  → App\Support\EntityRelation
 *  - entity TYPES    → App\Support\EntityType (the canonical type registry)
 *
 * Every aliased value is byte-identical to the string already stored in
 * entity_references, so aliasing is a no-op on disk — source cleanliness only.
 * Neither registry is a gate: link() validates against neither.
 *
 * AFFECTS and OUTREACH_TO were promoted into core on 2026-08-06 FROM this plugin's
 * own vocabulary — core's EntityRelation docblocks name `vb-warranty-recall.match`
 * as their origin. Adopting them here is the promotion finally taking effect.
 *
 * CORRECTION (v1.1.3): earlier releases justified redeclaring these literals by
 * asserting core had no registry for them. That was wrong on both counts —
 * App\Support\EntityType existed the whole time and simply had no adopters, and
 * App\Support\EntityRelation had already been given these very verbs. The prior code
 * was correct and no stored data was ever affected; only the justification was wrong,
 * and the constants are now aliased as they should have been.
 *
 * MATCH_SOURCE_TYPE stays a literal by design: plugin-owned source types are
 * namespaced to this plugin and have no core registry entry, because EntityType
 * catalogs the shared cross-plugin nouns rather than each plugin's own row types.
 */
final class RecallRelation
{
    /** A recall match affects an inventory-hub vehicle (source=match, target=inventory.vehicle). */
    public const AFFECTS = EntityRelation::AFFECTS;

    /** A recall match's outreach targets a canonical customer (source=match, target=customer). */
    public const OUTREACH_TO = EntityRelation::OUTREACH_TO;

    /** Stable source_type token for warranty-recall match edges. */
    public const MATCH_SOURCE_TYPE = 'vb-warranty-recall.match';

    /** Stable target_type tokens — aliased to the core registry. */
    public const INVENTORY_VEHICLE_TARGET_TYPE = EntityType::INVENTORY_VEHICLE;

    public const CUSTOMER_TARGET_TYPE = EntityType::CUSTOMER;
}
