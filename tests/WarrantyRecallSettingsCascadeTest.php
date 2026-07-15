<?php

declare(strict_types=1);

use App\Plugins\PluginSettings;
use App\Support\TenantContext;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * PluginSettings cascade for the extracted plugin: an override merges over the installed manifest's
 * admin-setting defaults, resolved under the installed slug `vb-warranty-recall` (Gotcha #3 — a stale
 * `warranty-recall` here would resolve NULL defaults). install+boot so PluginManager::manifest(slug)
 * returns the runtime manifest and its defaults participate in the cascade.
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

it('resolve reflects a setOverride and falls back to the manifest default for un-overridden keys', function () {
    app()->instance(TenantContext::class, new TenantContext('u', 'rooftop', PLUGIN_TEST_TENANT, ''));

    app(PluginSettings::class)->setOverride('vb-warranty-recall', 'rooftop', PLUGIN_TEST_TENANT, [
        'stalledClaimDays' => 20,
        'autoCreateOutreachTasks' => false,
    ]);

    app()->forgetInstance(PluginSettings::class);
    app()->instance(TenantContext::class, new TenantContext('u', 'rooftop', PLUGIN_TEST_TENANT, ''));

    $s = app(PluginSettings::class)->resolve('vb-warranty-recall');

    expect($s['stalledClaimDays'])->toBe(20)
        ->and($s['autoCreateOutreachTasks'])->toBeFalse()
        // un-overridden → manifest default
        ->and($s['highSeverityKeywords'])->toBe('fire,crash,death,injury,airbag,fuel,brake');
});
