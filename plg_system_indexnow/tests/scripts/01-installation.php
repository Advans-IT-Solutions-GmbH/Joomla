<?php
require __DIR__ . '/bootstrap.php';

$plugin = $db->setQuery("SELECT extension_id, enabled, client_id, params FROM #__extensions"
    . " WHERE type='plugin' AND folder='system' AND element='indexnow'")->loadObject();
indexnowAssert($plugin !== null && (int) $plugin->extension_id > 0, 'Native installer registers the plugin');
indexnowAssert((int) $plugin->enabled === 0 && (int) $plugin->client_id === 0, 'Installation leaves the site plugin disabled');
$params = new \Joomla\Registry\Registry((string) $plugin->params);
indexnowAssert((string) $params->get('endpoint', '') === 'https://api.indexnow.org/indexnow', 'Installation presets the shared IndexNow endpoint');
foreach (['host', 'key'] as $name) {
    indexnowAssert((string) $params->get($name, '') === '', "Installation ships no $name");
}
$base = JPATH_PLUGINS . '/system/indexnow/';
foreach (['services/provider.php', 'src/Extension/IndexNow.php', 'src/Support/IndexNow.php', 'src/Field/HelppageField.php',
    'LICENSE.txt', 'advansinstaller/SystemCheck.php', 'script.php'] as $file) {
    indexnowAssert(is_file($base . $file), "Native installer installs $file");
}
foreach (['de-DE', 'en-GB', 'fr-FR'] as $tag) {
    indexnowAssert(is_file($base . "language/$tag/plg_system_indexnow.ini") && is_file($base . "language/$tag/plg_system_indexnow.sys.ini"),
        "Native installer installs $tag");
}
indexnowAssert(preg_grep('~/[0-9a-f]{32}\.txt$~', glob(JPATH_ROOT . '/*.txt') ?: []) === [], 'Installation writes no key file');
indexnowAssert((int) $db->setQuery("SELECT COUNT(*) FROM #__update_sites WHERE location LIKE '%plg_system_indexnow/updates/update.xml'")->loadResult() === 1,
    'Installation registers the update server of the plugin');
