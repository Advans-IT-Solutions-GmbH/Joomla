<?php
require __DIR__ . '/bootstrap.php';

$plugin = $db->setQuery("SELECT extension_id, enabled, client_id FROM #__extensions"
    . " WHERE type='plugin' AND folder='system' AND element='acymarchive'")->loadObject();
acymarchiveAssert($plugin !== null && (int) $plugin->extension_id > 0, 'Native installer registers the plugin');
acymarchiveAssert((int) $plugin->enabled === 0 && (int) $plugin->client_id === 0, 'Installation leaves the site plugin disabled');
$base = JPATH_PLUGINS . '/system/acymarchive/';
foreach (['services/provider.php', 'src/Extension/AcymArchive.php', 'src/Support/ArchiveTranslation.php', 'src/Field/HelppageField.php',
    'LICENSE.txt', 'THIRD-PARTY-NOTICES.txt', 'advansinstaller/SystemCheck.php', 'script.php'] as $file) {
    acymarchiveAssert(is_file($base . $file), "Native installer installs $file");
}
foreach (['de-DE', 'en-GB', 'fr-FR'] as $tag) {
    acymarchiveAssert(is_file($base . "language/$tag/plg_system_acymarchive.ini") && is_file($base . "language/$tag/plg_system_acymarchive.sys.ini"),
        "Native installer installs $tag");
}
$tables = $db->getTableList();
acymarchiveAssert(!in_array($db->getPrefix() . 'acym_mail', $tables, true) && !in_array($db->getPrefix() . 'acym_campaign', $tables, true),
    'Installation creates no AcyMailing table');
acymarchiveAssert((int) $db->setQuery("SELECT COUNT(*) FROM #__update_sites WHERE location LIKE '%plg_system_acymarchive/updates/update.xml'")->loadResult() === 1,
    'Installation registers the update server of the plugin');
