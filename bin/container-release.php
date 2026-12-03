<?php

declare(strict_types=1);

use SeoControlCenter\Core\Backup\DatabaseBackup;
use SeoControlCenter\Core\Database\Migrations\Migrator;
use SeoControlCenter\Core\Update\MaintenanceMode;
use SeoControlCenter\Core\Update\UpdateLock;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$versionData = json_decode((string) file_get_contents($root . '/version.json'), true, flags: JSON_THROW_ON_ERROR);
$version = $versionData['version'] ?? null;
if (!is_string($version) || $version === '') {
    throw new RuntimeException('The container image has no valid SEO Control Center version.');
}
$bootstrap = require $root . '/bootstrap/app.php';
$container = $bootstrap($root);
$maintenance = new MaintenanceMode($root);

UpdateLock::run($root, static function () use ($root, $version, $container, $maintenance): void {
    $stateFile = $root . '/storage/updates/state.json';
    $releaseReason = 'Applying container release ' . $version;
    $state = is_file($stateFile)
        ? json_decode((string) file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR)
        : [];
    $recoveringZip = false;
    if ($maintenance->isEnabled()) {
        $flag = json_decode((string) file_get_contents($root . '/storage/maintenance.json'), true, flags: JSON_THROW_ON_ERROR);
        $failedVersion = $state['version'] ?? '';
        $recoveringZip = is_string($failedVersion)
            && $failedVersion !== ''
            && version_compare($failedVersion, $version, '<=')
            && ($flag['reason'] ?? '') === 'Update recovery required for ' . $failedVersion
            && ($state['status'] ?? '') === 'failed'
            && ($state['step'] ?? '') === 'copy'
            && ($state['applying'] ?? false) === true;
        $zipRecoveryRecorded = ($state['version'] ?? '') === $version
            && ($state['status'] ?? '') === 'completed'
            && ($state['step'] ?? '') === 'container-release'
            && ($flag['reason'] ?? '') === 'Update recovery required for ' . ($state['zip_version'] ?? '');
        if (!$recoveringZip && !$zipRecoveryRecorded && ($flag['reason'] ?? '') !== $releaseReason) {
            throw new RuntimeException('An unrelated maintenance operation is active. The container release stopped.');
        }
        if ($recoveringZip) {
            $backup = $container->make(DatabaseBackup::class)->find((string) ($state['backup'] ?? ''));
            if ($backup === null || $backup->size === 0) {
                throw new RuntimeException('The failed ZIP update is missing its pre-update database backup.');
            }
            printf("Protected pre-update backup found: %s\n", $backup->name);
        }
    }

    $migrator = $container->make(Migrator::class);
    if ($migrator->pending() !== [] || $maintenance->isEnabled()) {
        if (!$maintenance->isEnabled()) {
            $maintenance->enable($releaseReason);
        }
        $migrator->migrate(static function (string $name): void {
            printf("Applied migration: %s\n", $name);
        });
        if ($migrator->pending() !== []) {
            throw new RuntimeException('Database migrations are still pending.');
        }
    }

    if ($recoveringZip) {
        // Keep the original backup, recovery details and error in the update record.
        $state['status'] = 'completed';
        $state['step'] = 'container-release';
        $state['applying'] = false;
        $state['recovered_error'] = $state['error'] ?? null;
        $state['error'] = null;
        $state['zip_version'] = $state['version'];
        $state['version'] = $version;
        $state['at'] = gmdate('Y-m-d H:i:s');
        $temporary = $stateFile . '.container-release';
        if (file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !rename($temporary, $stateFile)) {
            throw new RuntimeException('Cannot record the ZIP recovery. Maintenance mode remains on.');
        }
    }
    $maintenance->disable();
    printf("SEO Control Center %s database is ready.\n", $version);
});
