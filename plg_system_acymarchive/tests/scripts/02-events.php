<?php
/**
 * The installed plugin against a synthetic stand-in for AcyMailing: the AcyMailing tables the plugin reads (mails, campaigns and the archive, which must stay empty),
 * an enabled com_acym extension row, a front entry that answers like AcyMailing's archive view (a guest sees a
 * mail only if the mail itself has a visible, active and sent campaign, else 404) and the few AcyMailing
 * functions and classes the takeover uses. AcyMailing itself is not part of the fixture.
 *
 * Part 1 calls onAfterRoute directly and checks which requests are handed to com_ajax. Part 2 requests real
 * pages over HTTP as a guest, with the plugin enabled and disabled. Everything created here is removed at the end.
 */
require __DIR__ . '/bootstrap.php';

use Advans\Plugin\System\AcymArchive\Extension\AcymArchive;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\User\User;
use Joomla\Event\Event;

$prefix = $db->getPrefix();
$stubFiles = [
    JPATH_ADMINISTRATOR . '/components/com_acym/Core/init.php',
    JPATH_SITE . '/components/com_acym/acym.php',
];
$componentId = 0;
$pluginState = (int) $db->setQuery("SELECT enabled FROM #__extensions WHERE type='plugin' AND folder='system' AND element='acymarchive'")->loadResult();
$forgetComponents = static function (): void {
    (new ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, []);
};
$setPlugin = static function (int $enabled) use ($db): void {
    $db->setQuery("UPDATE #__extensions SET enabled = $enabled WHERE type='plugin' AND folder='system' AND element='acymarchive'")->execute();
};

$init = <<<'PHP'
<?php
namespace {
    defined('_JEXEC') or die;

    if (!defined('DS')) {
        define('DS', DIRECTORY_SEPARATOR);
    }
    define('ACYM_CSS', '/media/com_acym/css/');
    define('ACYM_MEDIA', JPATH_ROOT . '/media/com_acym/');

    function acym_stub_db() { return \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class); }
    function acym_loadLanguage(?string $lang = null): void {}
    function acym_config(bool $reload = false) { return new class { public function get($name, $default = null) { return $name === 'archive_index' ? 1 : $default; } }; }
    function acym_addMetadata(string $meta, string $data, string $name = 'name'): void {}
    function acym_translation(string $key): string { return $key === 'ACYM_VISITOR' ? 'Stub visitor' : $key; }
    function acym_raiseError(int $code, string $message): void { http_response_code($code); echo 'Error ' . $code . ': ' . $message; exit; }
    function acym_frontendLink(string $link) { return 'index.php?option=com_acym&ctrl=' . $link; }
    function acym_setPageTitle(string $title): void { \Joomla\CMS\Factory::getApplication()->getDocument()->setTitle($title); }
    function acym_trigger(string $method, array $args = []) {
        if ($method === 'replaceUserInformation') {
            $args[0]->body = str_replace('{subscriber:name}', $args[1]->name, $args[0]->body);
        }
        return [];
    }
    function acym_addStyle(bool $raw, string $style): void {}
    function acym_getEmailCssFixes(): string { return ''; }
    function acym_includeHeaders(): void {}
    // AcyMailing reads the raw request copy first and updates it together with the input.
    function acym_getVar(string $type, string $name, $default = null) {
        $input = \Joomla\CMS\Factory::getApplication()->getInput();
        return $input->__get('REQUEST')->get($name, $input->get($name, $default, $type), $type);
    }
    function acym_setVar(string $name, $value): void {
        $input = \Joomla\CMS\Factory::getApplication()->getInput();
        $input->__get('REQUEST')->set($name, $value);
        $input->set($name, $value);
    }
}
namespace AcyMailing\Classes {
    class MailArchiveClass { public function getOneByMailId(int $mailId): ?object { return null; } }
}
namespace AcyMailing\Helpers {
    class MailerHelper {
        public bool $isTest = false;
        public function load(int $mailId, ?object $user = null): ?object {
            $db = acym_stub_db();
            $mail = $db->setQuery('SELECT id, subject, body FROM #__acym_mail WHERE id = ' . (int) $mailId)->loadObject();
            if ($mail && !$this->isTest) {
                // Like AcyMailing: a normal load stores an archived copy.
                $db->setQuery('INSERT INTO #__acym_mail_archive (mail_id) VALUES (' . (int) $mailId . ')')->execute();
            }
            return $mail ?: null;
        }
    }
    class EditorHelper { public function getSettingsStyle(array $settings): string { return ''; } }
}
namespace AcyMailing\FrontControllers {
    class ArchiveController {
        public function display(array $data = []): void {
            $layout = acym_getVar('cmd', 'layout', 'listing');
            echo '<div id="archive_view" data-layout="' . $layout . '"><h1 class="contentheading">'
                . htmlspecialchars($data['mail']->subject) . '</h1>' . $data['mail']->body . '</div>';
        }
    }
}
PHP;

$front = <<<'PHP'
<?php
defined('_JEXEC') or die;
// Stand-in for AcyMailing's archive view: a guest sees a mail only if the mail itself has a public campaign.
$id = \Joomla\CMS\Factory::getApplication()->getInput()->getInt('id', 0);
$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
$subject = $db->setQuery('SELECT m.subject FROM #__acym_mail m INNER JOIN #__acym_campaign c ON c.mail_id = m.id'
    . ' WHERE m.id = ' . (int) $id . ' AND c.visible = 1 AND c.active = 1 AND c.sent = 1')->loadResult();
if (!$subject) {
    http_response_code(404);
    echo 'Error 404: ACYM_EMAIL_NOT_FOUND';
    exit;
}
echo '<div id="archive_view"><h1 class="contentheading">' . htmlspecialchars($subject) . '</h1>Stub original</div>';
PHP;

try {
    acymarchiveAssert(!in_array($prefix . 'acym_mail', $db->getTableList(), true), 'The fixture has no AcyMailing before the test');

    // Without AcyMailing nothing is handed over and nothing fails.
    $app->loadIdentity(new User());
    $plugin = new AcymArchive(['name' => 'acymarchive', 'type' => 'system', 'params' => '{}']);
    $plugin->setApplication($app);
    $plugin->setDatabase($db);
    $input = $app->getInput();
    $request = static function (array $vars) use ($input, $plugin): string {
        foreach (['option', 'ctrl', 'view', 'task', 'layout', 'defaulttask', 'id', 'userid', 'format', 'plugin', 'group'] as $name) {
            $input->set($name, null);
        }
        foreach ($vars as $name => $value) {
            $input->set($name, $value);
        }
        $plugin->onAfterRoute(new Event('onAfterRoute', []));

        return (string) $input->getCmd('option');
    };
    $archive = ['option' => 'com_acym', 'ctrl' => 'archive', 'task' => 'view'];
    acymarchiveAssert($request($archive + ['id' => '11']) === 'com_acym', 'Without AcyMailing the request stays with com_acym');

    // Synthetic AcyMailing tables and rows.
    $db->setQuery('CREATE TABLE #__acym_mail (id INT NOT NULL PRIMARY KEY, parent_id INT NULL, language VARCHAR(10) NOT NULL DEFAULT \'\', type VARCHAR(30) NOT NULL DEFAULT \'standard\','
        . ' subject VARCHAR(255) NOT NULL DEFAULT \'\', body TEXT NULL)')->execute();
    $db->setQuery('CREATE TABLE #__acym_mail_archive (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, mail_id INT NOT NULL)')->execute();
    $db->setQuery('CREATE TABLE #__acym_campaign (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, mail_id INT NOT NULL,'
        . ' visible TINYINT NOT NULL DEFAULT 1, active TINYINT NOT NULL DEFAULT 1, sent TINYINT NOT NULL DEFAULT 0,'
        . ' sending_params TEXT NULL)')->execute();
    $mails = [
        [10, null, 'de-DE', 'Synthetic original'],
        [11, 10, 'en-GB', 'Synthetic translation EN'],
        [12, 10, 'fr-FR', 'Synthetic translation FR'],
        [20, null, 'de-DE', 'Synthetic draft'],
        [21, 20, 'en-GB', 'Translation of a draft'],
        [30, null, 'de-DE', 'Synthetic notification'],
        [31, 30, 'en-GB', 'Translation of a notification'],
        [40, null, 'de-DE', 'Synthetic original two'],
        [41, 40, 'en-GB', 'Translation with its own hidden campaign'],
        [50, 999, 'en-GB', 'Translation without parent row'],
        [60, null, 'de-DE', 'Original with two campaigns'],
        [61, 60, 'en-GB', 'Translation of a partly unsent original'],
        [70, null, 'de-DE', 'Original three'],
        [71, 70, '', 'Child without language'],
        [80, null, 'de-DE', 'Original with an A/B test'],
        [81, 80, 'de-DE', 'A/B test version'],
        [90, null, 'de-DE', 'Original with an A/B test, language changed later'],
        [91, 90, 'en-GB', 'A/B test version in another language'],
    ];
    foreach ($mails as [$id, $parent, $language, $subject]) {
        $db->setQuery('INSERT INTO #__acym_mail (id, parent_id, language, subject, body) VALUES ('
            . (int) $id . ', ' . ($parent === null ? 'NULL' : (int) $parent) . ', ' . $db->quote($language) . ', '
            . $db->quote($subject) . ', ' . $db->quote('<p>Hello {subscriber:name}, body of ' . $id . '</p>') . ')')->execute();
    }
    foreach ([[10, 1, 1, 1], [20, 1, 0, 0], [40, 1, 1, 1], [41, 0, 1, 1], [999, 1, 1, 1], [60, 1, 1, 1], [60, 1, 1, 0], [70, 1, 1, 1], [80, 1, 1, 1], [90, 1, 1, 1]]
        as [$mailId, $visible, $active, $sent]) {
        $db->setQuery("INSERT INTO #__acym_campaign (mail_id, visible, active, sent) VALUES ($mailId, $visible, $active, $sent)")->execute();
    }
    $db->setQuery('UPDATE #__acym_campaign SET sending_params = ' . $db->quote('{"abtest":{"B":91}}') . ' WHERE mail_id = 90')->execute();

    acymarchiveAssert($request($archive + ['id' => '11']) === 'com_acym', 'Without an enabled com_acym extension the request stays with com_acym');

    // Enabled com_acym and the stand-in files.
    $component = (object) [
        'name' => 'com_acym', 'type' => 'component', 'element' => 'com_acym', 'folder' => '', 'client_id' => 1, 'enabled' => 1,
        'access' => 1, 'protected' => 0, 'locked' => 0, 'manifest_cache' => '{}', 'params' => '{}', 'custom_data' => '',
        'ordering' => 0, 'state' => 0,
    ];
    $db->insertObject('#__extensions', $component, 'extension_id');
    $componentId = (int) $db->insertid();
    $forgetComponents();
    foreach ([$stubFiles[0] => $init, $stubFiles[1] => $front] as $file => $code) {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, $code);
    }
    acymarchiveAssert(ComponentHelper::isEnabled('com_acym'), 'The stand-in com_acym is enabled');

    // Part 1: which requests are handed over.
    acymarchiveAssert($request($archive + ['id' => '11']) === 'com_ajax', 'A guest asking for an English translation of a published campaign is handed over');
    acymarchiveAssert($input->getCmd('plugin') === 'acymarchive' && $input->getCmd('group') === 'system' && $input->getWord('format') === 'html',
        'The handover names this plugin, the system group and the HTML format');
    acymarchiveAssert($request($archive + ['id' => '12-synthetic-alias']) === 'com_ajax', 'The French translation with a SEF alias is handed over');
    acymarchiveAssert($request(['option' => 'com_acym', 'view' => 'archive', 'layout' => 'view', 'id' => '11']) === 'com_ajax',
        'view and layout instead of ctrl and task are resolved like AcyMailing');
    acymarchiveAssert($request(['option' => 'com_acym', 'ctrl' => 'archive', 'id' => '11']) === 'com_ajax', 'No task means the default task view');

    $left = [
        'the original itself (AcyMailing shows it)'      => $archive + ['id' => '10'],
        'a translation of a draft'                       => $archive + ['id' => '21'],
        'a translation of a mail without campaign'       => $archive + ['id' => '31'],
        'an A/B test version in another language'        => $archive + ['id' => '91'],
        'a controller array next to view'                => ['option' => 'com_acym', 'ctrl' => ['x'], 'view' => 'archive', 'task' => 'view', 'id' => '11'],
        'a task array next to layout'                    => ['option' => 'com_acym', 'ctrl' => 'archive', 'task' => ['x'], 'layout' => 'view', 'id' => '11'],
        'a translation with its own hidden campaign'     => $archive + ['id' => '41'],
        'a translation whose parent row is missing'      => $archive + ['id' => '50'],
        'a translation of a partly unsent original'      => $archive + ['id' => '61'],
        'a child without language'                       => $archive + ['id' => '71'],
        'an A/B test version in the parent language'     => $archive + ['id' => '81'],
        'a mail that does not exist'                     => $archive + ['id' => '99999'],
        'no id'                                          => $archive,
        'a negative id'                                  => $archive + ['id' => '-11'],
        'an id that is not a number'                     => $archive + ['id' => 'abc'],
        'an SQL fragment as id'                          => $archive + ['id' => "0 OR 1=1"],
        'a subscriber key'                               => $archive + ['id' => '11', 'userid' => '1-abc'],
        'the listing'                                    => ['option' => 'com_acym', 'ctrl' => 'archive', 'task' => 'listing', 'id' => '11'],
        'an upper-case controller'                       => ['option' => 'com_acym', 'ctrl' => 'ARCHIVE', 'task' => 'view', 'id' => '11'],
        'an upper-case task'                             => ['option' => 'com_acym', 'ctrl' => 'archive', 'task' => 'VIEW', 'id' => '11'],
        'another AcyMailing controller'                  => ['option' => 'com_acym', 'ctrl' => 'frontusers', 'task' => 'view', 'id' => '11'],
        'a raw document'                                 => $archive + ['id' => '11', 'format' => 'raw'],
        'a JSON document'                                => $archive + ['id' => '11', 'format' => 'json'],
        'another component'                              => ['option' => 'com_content', 'ctrl' => 'archive', 'task' => 'view', 'id' => '11'],
    ];
    foreach ($left as $label => $vars) {
        acymarchiveAssert($request($vars) !== 'com_ajax', "Left to AcyMailing: $label");
    }

    $member = new User();
    $member->id = 4242;
    $member->guest = 0;
    $app->loadIdentity($member);
    acymarchiveAssert($request($archive + ['id' => '11']) === 'com_acym', 'A logged-in user is left to AcyMailing');
    $app->loadIdentity(new User());

    // The handler renders only what onAfterRoute handed over in the same request.
    $ajax = static function () use ($plugin): array {
        $event = new AjaxEvent('onAjaxAcymarchive', ['subject' => \Joomla\CMS\Factory::getApplication()]);
        $plugin->onAjaxAcymarchive($event);

        return (array) $event->getArgument('result', []);
    };
    $request(['option' => 'com_ajax', 'plugin' => 'acymarchive', 'group' => 'system', 'format' => 'html', 'id' => '11']);
    acymarchiveAssert($ajax() === [], 'A direct com_ajax call renders nothing');
    $request($archive + ['id' => '21']);
    acymarchiveAssert($ajax() === [], 'A refused request leaves nothing for the handler');

    // Part 2: real pages over HTTP as a guest.
    $get = static function (string $query): array {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30, 'header' => "Host: localhost\r\n"]]);
        $body = (string) @file_get_contents('http://localhost/index.php?' . $query, false, $context);
        $headers = $http_response_header ?? [];
        preg_match('~^HTTP/\S+\s+(\d{3})~', (string) ($headers[0] ?? ''), $match);

        return [(int) ($match[1] ?? 0), $body, implode("\n", $headers)];
    };
    $view = static fn (int $id, string $extra = ''): string => 'option=com_acym&ctrl=archive&task=view&id=' . $id . '&tmpl=component' . $extra;

    $setPlugin(0);
    [$status, $body] = $get($view(11));
    acymarchiveAssert($status === 404 && str_contains($body, 'ACYM_EMAIL_NOT_FOUND'), 'Baseline: with the plugin disabled a translation answers 404');

    $setPlugin(1);
    [$status, $body, $headers] = $get($view(11));
    acymarchiveAssert($status === 200 && str_contains($body, 'Synthetic translation EN') && !str_contains($body, 'Synthetic original'),
        'With the plugin enabled the English translation answers 200 with its own subject');
    acymarchiveAssert(str_contains($body, 'Hello Stub visitor, body of 11'), 'AcyMailing\'s replacements run for a visitor');
    acymarchiveAssert(str_contains($body, 'data-layout="view"'), 'AcyMailing\'s view layout is selected');
    acymarchiveAssert(stripos($headers, 'X-Robots-Tag: all') !== false && !preg_match('/^X-Robots-Tag:.*noindex/im', $headers),
        'An indexable archive keeps the translation indexable (no noindex header left)');
    [$status, $body] = $get($view(11, '&layout=listing'));
    acymarchiveAssert($status === 200 && str_contains($body, 'data-layout="view"'), 'A raw layout parameter does not change the view layout of AcyMailing');
    [$status, $body] = $get($view(11, '&module=login&template=cassiopeia'));
    acymarchiveAssert($status === 200 && str_contains($body, 'Synthetic translation EN'), 'Extra module and template variables do not divert the handover');
    [$status, $body] = $get($view(12));
    acymarchiveAssert($status === 200 && str_contains($body, 'Synthetic translation FR'), 'The French translation answers 200 with its own subject');
    [$status, $body] = $get('option=com_acym&ctrl=archive&task=view&id=11');
    acymarchiveAssert($status === 200 && str_contains($body, 'Synthetic translation EN'), 'The translation opens inside the full template too');
    [$status, $body] = $get($view(11, '&is_popup=1'));
    acymarchiveAssert($status === 200 && str_contains($body, 'Synthetic translation EN') && stripos($body, '<html') === false,
        'A popup request answers with the bare view, as AcyMailing does');
    [$status, $body] = $get($view(10));
    acymarchiveAssert($status === 200 && str_contains($body, 'Stub original'), 'The original is still served by AcyMailing');

    foreach ([21 => 'a draft', 31 => 'a mail without campaign', 41 => 'its own hidden campaign', 50 => 'a missing parent row',
        61 => 'a partly unsent original', 71 => 'no language', 99999 => 'a mail that does not exist'] as $id => $label) {
        [$status, $body] = $get($view($id));
        acymarchiveAssert($status === 404 && !str_contains($body, 'body of'), "Still 404: translation id with $label");
    }
    foreach ([
        'a subscriber key'      => $view(11, '&userid=1-abc'),
        'a raw document'        => $view(11, '&format=raw'),
        'the listing task'      => 'option=com_acym&ctrl=archive&task=listing&id=11&tmpl=component',
        'an id array'           => 'option=com_acym&ctrl=archive&task=view&id[]=11&tmpl=component',
        'a controller array'    => 'option=com_acym&ctrl[]=archive&task=view&id=11&tmpl=component',
        'an upper-case controller' => 'option=com_acym&ctrl=ARCHIVE&task=view&id=11&tmpl=component',
        'an id with a payload'  => 'option=com_acym&ctrl=archive&task=view&id=' . rawurlencode('0 OR 1=1') . '&tmpl=component',
    ] as $label => $query) {
        [, $body] = $get($query);
        acymarchiveAssert(!str_contains($body, 'Synthetic translation EN'), "Manipulated request not rendered by the plugin: $label");
    }
    acymarchiveAssert((int) $db->setQuery('SELECT COUNT(*) FROM #__acym_mail_archive')->loadResult() === 0, 'Guest views write no archived copy');
    [$status, $body] = $get('option=com_ajax&plugin=acymarchive&group=system&format=html&id=11');
    acymarchiveAssert(!str_contains($body, 'Synthetic translation EN'), 'A direct com_ajax request shows no translation');
} finally {
    $setPlugin($pluginState);
    foreach ($stubFiles as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach ([JPATH_ADMINISTRATOR . '/components/com_acym/Core', JPATH_ADMINISTRATOR . '/components/com_acym', JPATH_SITE . '/components/com_acym'] as $dir) {
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
    if ($componentId > 0) {
        $db->setQuery('DELETE FROM #__extensions WHERE extension_id = ' . $componentId)->execute();
    }
    $db->setQuery('DROP TABLE IF EXISTS #__acym_mail')->execute();
    $db->setQuery('DROP TABLE IF EXISTS #__acym_campaign')->execute();
    $db->setQuery('DROP TABLE IF EXISTS #__acym_mail_archive')->execute();
    $forgetComponents();
}
acymarchiveAssert(!in_array($prefix . 'acym_mail', $db->getTableList(), true), 'The synthetic AcyMailing tables are removed again');
