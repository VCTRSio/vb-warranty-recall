<?php

declare(strict_types=1);

/**
 * THE proof: the shipping vb-warranty-recall plugin, packaged and SIGNED with the real VCTRS
 * first-party key, installs into the app, boots its server code, serves an enveloped JSON route
 * over HTTP, and creates its full 7-table schema.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code plugins that never
 * boot in a web request → routes 404). The plugin tree is mounted read-only at env WR_SRC; the
 * keypair comes from env WR_PRIV / WR_PUB — never hardcoded, never committed.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/wr_bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-warranty-recall'));
});

it('installs the signed vb-warranty-recall, boots it, serves an enveloped route, and creates its 7-table schema', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('WR_PRIV'))->not->toBeFalse();
    expect(is_dir(wrSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = wrBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    wrInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-warranty-recall')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-warranty-recall'))->toBeTrue();

    // Migrations ran: all seven warranty_recall tables exist.
    foreach ([
        'warranty_recall_campaigns',
        'warranty_recall_claims',
        'warranty_recall_matches',
        'warranty_recall_scan_jobs',
        'warranty_recall_settings',
        'warranty_recall_timeline',
        'warranty_recall_vehicles',
    ] as $t) {
        expect(Schema::hasTable($t))->toBeTrue();
    }

    // A session-authed enveloped read route resolves (200 + {status:success}), proving
    // src/routes.php loaded — NOT the 404 the vb-native spike caught.
    $this->actingAs($user)
        ->getJson('/api/v1/recall/overview')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.stats.claims.total', 0);
});
