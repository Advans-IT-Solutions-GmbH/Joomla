<?php
require __DIR__ . '/bootstrap.php';

$package = getenv('INDEXNOW_PACKAGE') ?: '/tmp/extension.zip';
indexnowAssert(is_file($package), 'The exact installable package is available for the reinstall');

$cli = static function (array $arguments): array {
    $command = array_merge([PHP_BINARY, JPATH_BASE . '/cli/joomla.php'], $arguments, ['--no-interaction']);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, JPATH_BASE,
        array_merge(getenv(), ['HTTP_HOST' => 'localhost']));
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    if ($code !== 0) {
        echo substr((string) $output, -2000), "\n";
    }

    return [$code, (string) $output];
};
$plugin = static fn (): ?object => $db->setQuery("SELECT extension_id, enabled FROM #__extensions"
    . " WHERE type='plugin' AND folder='system' AND element='indexnow'")->loadObject();
$updateSites = static fn (): int => (int) $db->setQuery("SELECT COUNT(*) FROM #__update_sites"
    . " WHERE location LIKE '%plg_system_indexnow/updates/update.xml'")->loadResult();

$installed = $plugin();
indexnowAssert($installed !== null, 'The plugin is installed before the uninstall case');

[$code] = $cli(['extension:remove', (string) $installed->extension_id]);
indexnowAssert($code === 0, 'The native uninstall command succeeds');
indexnowAssert($plugin() === null, 'The native uninstall removes the extension registration');
indexnowAssert(!is_dir(JPATH_PLUGINS . '/system/indexnow'), 'The native uninstall removes the plugin folder');
indexnowAssert($updateSites() === 0, 'The native uninstall removes the update server');

[$code] = $cli(['extension:install', '--path=' . $package]);
indexnowAssert($code === 0, 'A reinstall after the uninstall succeeds');
$reinstalled = $plugin();
indexnowAssert($reinstalled !== null && (int) $reinstalled->enabled === 0, 'The reinstall registers the plugin again and leaves it disabled');
