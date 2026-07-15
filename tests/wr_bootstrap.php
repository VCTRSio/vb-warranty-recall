<?php

declare(strict_types=1);

/**
 * Shared bootstrap for the vb-warranty-recall test suite.
 *
 * The plugin is mounted read-only at env WR_SRC (default /wr-src) inside the app container; only
 * the plugin's tests/ dir is synced into the worktree. So the plugin's own classes are NOT on
 * Composer's autoload map. This file:
 *
 *   - registers a PSR-4 autoloader mapping Vctrs\Plugins\VbWarrantyRecall\ → WR_SRC/src
 *     (for unit / job tests that reference plugin classes without installing it);
 *   - provides wrRunMigrations() to create the plugin tables directly (unit tests);
 *   - provides wrBindTenant() to bind a TenantContext;
 *   - provides wrInstallSignedAndBoot() — the proven signed-install → refresh → explicit-migrate →
 *     bootProviders sequence used by feature tests.
 *
 * Every function is guarded so requiring this file from multiple test files is safe.
 */

use App\Plugins\ArtifactSigning;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginManager;
use App\Plugins\PluginMigrator;
use App\Support\TenantContext;

if (! function_exists('wrSrc')) {
    function wrSrc(): string
    {
        return getenv('WR_SRC') ?: '/wr-src';
    }
}

// ── PSR-4 autoloader for the mounted plugin src (idempotent) ────────────────────
if (! defined('WR_AUTOLOAD_REGISTERED')) {
    define('WR_AUTOLOAD_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Vctrs\\Plugins\\VbWarrantyRecall\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $rel = substr($class, strlen($prefix));
        $file = wrSrc().'/src/'.str_replace('\\', '/', $rel).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

if (! function_exists('wrRunMigrations')) {
    /**
     * Run the plugin's migration files directly (idempotent — each migration short-circuits when
     * its table already exists). Used by unit/job tests that exercise plugin services against real
     * tables without a full install.
     */
    function wrRunMigrations(): void
    {
        $dir = wrSrc().'/database/migrations';
        foreach (glob($dir.'/*.php') ?: [] as $path) {
            $migration = require $path; // returns the anonymous Migration instance
            $migration->up();
        }
    }
}

if (! function_exists('wrBindTenant')) {
    /**
     * Bind (and return) a TenantContext for the given user in PLUGIN_TEST_TENANT.
     */
    function wrBindTenant(string $userId, string $tenantId = PLUGIN_TEST_TENANT, string $type = 'rooftop'): TenantContext
    {
        // Empty traceId (matching the in-plugin test convention): the AuditObserver then mints a
        // fresh uuid per write, so multiple writes to the same resource in one test don't collide
        // on the audit_events unique key (trace_id, action, resource_type, resource_id).
        $ctx = new TenantContext($userId, $type, $tenantId, '');
        app()->instance(TenantContext::class, $ctx);

        return $ctx;
    }
}

if (! function_exists('wrZip')) {
    /**
     * Recursively zip the mounted plugin source (manifest + src/ + database/ + dist/) and return
     * the temp ZIP path. Mirrors the shipping artifact the installer expects. The path filter must
     * agree with scripts/build-zip.sh's staged set (Gotcha #6).
     */
    function wrZip(?string $srcDir = null): string
    {
        $srcDir = rtrim($srcDir ?? wrSrc(), '/');
        $zipPath = tempnam(sys_get_temp_dir(), 'wr-zip-').'.zip';

        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $file) {
            $rel = ltrim(str_replace($srcDir, '', $file->getPathname()), '/');
            if (! preg_match('#^(manifest\.json|src/|database/|dist/)#', $rel)) {
                continue; // ship only what install + runtime need
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
            } else {
                $zip->addFile($file->getPathname(), $rel);
            }
        }
        $zip->close();

        return $zipPath;
    }
}

if (! function_exists('wrInstallSignedAndBoot')) {
    /**
     * Install the plugin from a freshly-signed ZIP (real VCTRS key from env), then boot it so its
     * routes/widgets/tables are live.
     *
     * CORE GAP (documented, not patched): PluginInstaller::installFromZip() runs plugin migrations
     * BEFORE PluginManager::refresh(), and PluginManager is a boot-discovered singleton, so the
     * uploaded plugin's migrations are silently skipped at install time. We therefore refresh() the
     * manager (so it rediscovers the freshly-installed dir), run the plugin migrations explicitly via
     * PluginMigrator, then bootProviders() to execute the plugin's register() (routes).
     */
    function wrInstallSignedAndBoot(TenantContext $ctx): void
    {
        $priv = getenv('WR_PRIV');
        $pub = getenv('WR_PUB');

        config()->set('plugins.registry_pubkey', $pub);
        config()->set('plugins.require_signature', true);

        // Each install extracts the plugin to storage/app/plugins/<slug> — a NON-transactional
        // on-disk write that survives the test's DB rollback. Remove any leftover dir and force a
        // rescan so every test installs clean.
        \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/plugins/vb-warranty-recall'));
        app(PluginManager::class)->refresh();

        $zip = wrZip();
        $sig = ArtifactSigning::signBytes((string) file_get_contents($zip), (string) $priv);

        try {
            app(PluginInstaller::class)->installFromZip($zip, $ctx, $sig, null);
        } finally {
            @unlink($zip);
        }

        $mgr = app(PluginManager::class);
        $mgr->refresh();
        app(PluginMigrator::class)->migrate('vb-warranty-recall');
        $mgr->bootProviders();
    }
}
