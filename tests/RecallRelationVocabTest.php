<?php

declare(strict_types=1);

/**
 * Pins the warranty-recall edge vocabulary.
 *
 * Two independent things are asserted on purpose:
 *
 *  1. The literal on-disk strings. entity_references rows already contain these
 *     exact values, so they are a data contract — if aliasing core ever changed
 *     one, that is a silent data-compatibility break and this test fails.
 *  2. The aliasing itself, so the constants cannot silently drift back to
 *     hand-rolled literals.
 *
 * Together they prove the v1.1.3 alias is byte-identical on disk.
 */

use App\Support\EntityRelation;
use App\Support\EntityType;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;

require_once __DIR__.'/wr_bootstrap.php';

it('pins the on-disk entity-type strings the plugin writes', function () {
    expect(RecallRelation::MATCH_SOURCE_TYPE)->toBe('vb-warranty-recall.match')
        ->and(RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE)->toBe('inventory.vehicle')
        ->and(RecallRelation::CUSTOMER_TARGET_TYPE)->toBe('customer');
});

it('aliases the core EntityType registry for its target types', function () {
    expect(RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE)->toBe(EntityType::INVENTORY_VEHICLE)
        ->and(RecallRelation::CUSTOMER_TARGET_TYPE)->toBe(EntityType::CUSTOMER)
        ->and(EntityType::isValid(RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE))->toBeTrue()
        ->and(EntityType::isValid(RecallRelation::CUSTOMER_TARGET_TYPE))->toBeTrue();
});

it('keeps the plugin-owned source type out of the core registry', function () {
    // Source types are namespaced to this plugin; EntityType catalogs only the
    // shared cross-plugin nouns, so this one is correctly absent.
    expect(EntityType::isValid(RecallRelation::MATCH_SOURCE_TYPE))->toBeFalse();
});

it('pins the on-disk relation verbs it writes', function () {
    expect(RecallRelation::AFFECTS)->toBe('affects')
        ->and(RecallRelation::OUTREACH_TO)->toBe('outreach_to');
});

it('aliases the core EntityRelation vocabulary for its verbs', function () {
    expect(RecallRelation::AFFECTS)->toBe(EntityRelation::AFFECTS)
        ->and(RecallRelation::OUTREACH_TO)->toBe(EntityRelation::OUTREACH_TO);
});

it('uses relation verbs core recognises as valid', function () {
    expect(EntityRelation::isValid(RecallRelation::AFFECTS))->toBeTrue()
        ->and(EntityRelation::isValid(RecallRelation::OUTREACH_TO))->toBeTrue();
});
