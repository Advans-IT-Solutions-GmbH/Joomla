<?php
/**
 * @package     AcyMailing Archive Translations System Plugin
 * @subpackage  Extension
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\AcymArchive\Extension;

use Advans\Plugin\System\AcymArchive\Support\ArchiveTranslation;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Lets a guest open the online view of a translated AcyMailing newsletter from the archive.
 *
 * AcyMailing stores a translation as its own mail row with a parent mail and a language. The archive lists the
 * translation, but ArchiveController::view() lets a guest see a mail only if that mail itself has a visible,
 * active and sent campaign. Only the parent mail has a campaign, so the translation answers 404.
 *
 * AcyMailing offers no seam between that check and its rendering: the check is a private method, its add-on
 * events (acym_trigger) reach only AcyMailing add-ons, and the mail loader picks the language of a subscriber,
 * never of a guest. The plugin therefore takes over exactly this one request and nothing else:
 *
 * 1. onAfterRoute (lowest priority, after every other system plugin has seen the request): a guest without a
 *    subscriber key asks AcyMailing for the online view of a translation (another language than its parent,
 *    same type); the translation has no campaign of its own; every campaign of its parent mail is visible,
 *    active and sent and holds no A/B test (ArchiveTranslation::allows()).
 *    Only then the request is handed to com_ajax with this plugin as its handler. Joomla checks the access
 *    of the menu item after onAfterRoute, as before. Every other request is left untouched.
 * 2. onAjaxAcymarchive: renders the translation the way ArchiveController::view() 11.1 does after its check,
 *    with AcyMailing's own classes, add-on events and layout. Without a request handed over in step 1 the
 *    handler does nothing, so a direct com_ajax call shows nothing.
 *
 * The plugin reads only: no AcyMailing data is written (the mail is loaded as a test load, which stores no
 * archived copy), nothing is sent.
 */
final class AcymArchive extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    /** Log category (administrator/logs/plg_system_acymarchive.php). */
    private const LOG = 'plg_system_acymarchive';

    /** AcyMailing's bootstrap, relative to the administrator folder. */
    private const ACYM_INIT = '/components/com_acym/Core/init.php';

    /** The translation handed over to the com_ajax handler in this request, 0 when none. */
    private int $mailId = 0;

    private bool $logReady = false;

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterRoute'      => ['onAfterRoute', Priority::MIN],
            'onAjaxAcymarchive' => 'onAjaxAcymarchive',
        ];
    }

    /** Hands a guest's online view of a publicly archived translation to the com_ajax handler. */
    public function onAfterRoute(Event $event): void
    {
        $this->mailId = 0;
        $app          = $this->getApplication();

        if ($app === null || !$app->isClient('site')) {
            return;
        }

        $identity = $app->getIdentity();
        $input    = $app->getInput();

        // A routing variable sent as an array is not a request AcyMailing serves; leave it alone entirely.
        foreach (['option', 'ctrl', 'view', 'task', 'layout', 'defaulttask', 'format'] as $name) {
            $raw = $input->get($name, null, 'raw');

            if ($raw !== null && !is_scalar($raw)) {
                return;
            }
        }
        $mailId   = ArchiveTranslation::requestedMailId([
            'option'      => $input->getCmd('option', null),
            'ctrl'        => $this->cmd('ctrl'),
            'view'        => $this->cmd('view'),
            'task'        => $this->cmd('task'),
            'layout'      => $this->cmd('layout'),
            'defaulttask' => $this->cmd('defaulttask'),
            // Raw like AcyMailing reads them: the id through the int rule in positiveInt(), the key as given.
            'id'          => $input->get('id', null, 'raw'),
            'userid'      => $input->get('userid', null, 'raw'),
            'format'      => $input->getWord('format', null),
        ], $identity !== null && (bool) $identity->guest);

        if ($mailId === 0 || !$this->acymailingAvailable()) {
            return;
        }

        try {
            $allowed = ArchiveTranslation::allows(
                $this->mailRow($mailId),
                \count($this->campaigns($mailId)),
                $this->parentCampaigns($mailId)
            );
        } catch (\Throwable $e) {
            // Any guest can repeat the request, so the log is written only while site debugging is on.
            if (\defined('JDEBUG') && JDEBUG) {
                $this->log('lookup failed: ' . \get_class($e), Log::WARNING);
            }

            return;
        }

        if (!$allowed) {
            return;
        }

        $this->mailId = $mailId;
        $input->set('option', 'com_ajax');
        $input->set('plugin', 'acymarchive');
        $input->set('group', 'system');
        $input->set('format', 'html');

        // com_ajax would serve a module or template before a plugin; this request is for the plugin only.
        $input->set('module', null);
        $input->set('template', null);
    }

    /** Renders the translation handed over by onAfterRoute in this request. */
    public function onAjaxAcymarchive(Event $event): void
    {
        $mailId       = $this->mailId;
        $this->mailId = 0;

        if ($mailId === 0) {
            return;
        }

        try {
            $html = $this->render($mailId);
        } catch (\Throwable $e) {
            // Never show AcyMailing's or the database's error text to a guest: answer 404.
            // Class and code only: the message may hold database text. Only with site debugging on, because a
            // guest can repeat a failing request and must not be able to grow the log.
            if (\defined('JDEBUG') && JDEBUG) {
                $this->log('Rendering mail ' . $mailId . ' failed: ' . \get_class($e) . ' (' . $e->getCode() . ')', Log::WARNING);
            }

            throw new \RuntimeException($this->getApplication()->getLanguage()->_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        if (method_exists($event, 'addResult')) {
            $event->addResult($html);

            return;
        }

        $result   = (array) $event->getArgument('result', []);
        $result[] = $html;
        $event->setArgument('result', $result);
    }

    /**
     * ArchiveController::view() of AcyMailing 11.1 after its visibility check, for a guest without a subscriber
     * key (the only visitor onAfterRoute hands over): the archived copy, else the mail itself, AcyMailing's add-on
     * replacements for a visitor, its e-mail styles and its own "view" layout. The stored subject and body stay as
     * AcyMailing stores them.
     */
    private function render(int $mailId): string
    {
        $app = $this->getApplication();

        if (!(include_once JPATH_ADMINISTRATOR . self::ACYM_INIT)) {
            throw new \RuntimeException('AcyMailing is not available.', 404);
        }

        foreach ([
            'AcyMailing\\Classes\\MailArchiveClass',
            'AcyMailing\\Helpers\\MailerHelper',
            'AcyMailing\\Helpers\\EditorHelper',
            'AcyMailing\\FrontControllers\\ArchiveController',
        ] as $class) {
            if (!class_exists($class)) {
                throw new \RuntimeException('AcyMailing is not available.', 404);
            }
        }

        // Without the test switch load() would store an archived copy; then the plugin does not render at all.
        if (!property_exists('AcyMailing\\Helpers\\MailerHelper', 'isTest') || !\function_exists('acym_setVar')) {
            throw new \RuntimeException('AcyMailing is not available.', 404);
        }

        acym_loadLanguage();

        if ((int) acym_config()->get('archive_index', 0) === 0) {
            acym_addMetadata('robots', 'noindex,nofollow');
        } else {
            // com_ajax marks every answer as not indexable; the archive allows indexing, as for the parent mail.
            $app->setHeader('X-Robots-Tag', 'all', true);
        }

        acym_addMetadata('UTF-8', '', 'charset');

        $mail = (new \AcyMailing\Classes\MailArchiveClass())->getOneByMailId($mailId);

        if (empty($mail)) {
            // A test load: the same mail, but MailerHelper does not store an archived copy of it, so a guest's view
            // writes nothing (load() of a normal run saves the mail into #__acym_mail_archive).
            $mailer         = new \AcyMailing\Helpers\MailerHelper();
            $mailer->isTest = true;
            $mail           = $mailer->load($mailId);
        }

        if (empty($mail)) {
            acym_raiseError(404, acym_translation('ACYM_EMAIL_NOT_FOUND'));

            return '';
        }

        acym_addMetadata('og:url', acym_frontendLink('archive&task=view&id=' . $mailId));
        acym_addMetadata('og:title', $mail->subject);
        acym_setPageTitle($mail->subject);

        $receiver       = new \stdClass();
        $receiver->name = acym_translation('ACYM_VISITOR');

        acym_trigger('replaceUserInformation', [&$mail, &$receiver, false]);

        if (preg_match('@href="{unsubscribe:(.*)}"@', $mail->body, $match) === 1) {
            $mail->body = str_replace($match[0], 'href="' . $match[1] . '"', $mail->body);
        }

        if (strpos($mail->body, 'acym__wysid__template') !== false) {
            acym_addStyle(false, ACYM_CSS . 'libraries/foundation_email.min.css?v='
                . (int) @filemtime(ACYM_MEDIA . 'css' . DS . 'libraries' . DS . 'foundation_email.min.css'));
        }

        acym_addStyle(true, acym_getEmailCssFixes());

        if (!empty($mail->stylesheet)) {
            acym_addStyle(true, $mail->stylesheet);
        }

        $settings = json_decode($mail->settings ?? '[]', true);

        if (!empty($settings)) {
            $settings = (new \AcyMailing\Helpers\EditorHelper())->getSettingsStyle($settings);

            if (!empty($settings)) {
                acym_addStyle(true, $settings);
            }
        }

        $mail->body = preg_replace('#background\-image: url\(&quot;([^)]*)&quot;\)#Uis', 'background-image: url($1)', $mail->body);

        // AcyMailing's front entry sets these before it calls the controller; its view reads the layout. acym_setVar()
        // updates the raw request copy too, which acym_getVar() reads first.
        acym_setVar('ctrl', 'archive');
        acym_setVar('task', 'view');
        acym_setVar('layout', 'view');
        $input = $app->getInput();

        acym_includeHeaders();

        $controller = new \AcyMailing\FrontControllers\ArchiveController();
        $level      = ob_get_level();
        ob_start();

        try {
            $controller->display(['mail' => $mail, 'receiver' => $receiver]);
        } finally {
            $html = '';

            while (ob_get_level() > $level) {
                $html = ob_get_clean() . $html;
            }
        }

        if ($input->getInt('is_popup', 0) !== 0) {
            // AcyMailing answers a popup with the bare view and ends the request.
            echo $html;
            $app->close();
        }

        return $html;
    }

    /** AcyMailing is installed and enabled. */
    private function acymailingAvailable(): bool
    {
        return ComponentHelper::isEnabled('com_acym')
            && is_file(JPATH_ADMINISTRATOR . self::ACYM_INIT)
            && is_file(JPATH_SITE . '/components/com_acym/acym.php');
    }

    /** The mail row and whether its parent row exists. */
    private function mailRow(int $mailId): ?array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select([
                $db->quoteName('m.id'),
                $db->quoteName('m.parent_id'),
                $db->quoteName('m.language'),
                $db->quoteName('p.language', 'parent_language'),
                $db->quoteName('m.type'),
                $db->quoteName('p.type', 'parent_type'),
                'CASE WHEN ' . $db->quoteName('p.id') . ' IS NULL THEN 0 ELSE 1 END AS ' . $db->quoteName('parent_found'),
            ])
            ->from($db->quoteName('#__acym_mail', 'm'))
            ->join('LEFT', $db->quoteName('#__acym_mail', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('m.parent_id'))
            ->where($db->quoteName('m.id') . ' = :id')
            ->bind(':id', $mailId, ParameterType::INTEGER)
            ->setLimit(1);

        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    /** The campaigns that send this mail itself. */
    private function campaigns(int $mailId): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['visible', 'active', 'sent']))
            ->from($db->quoteName('#__acym_campaign'))
            ->where($db->quoteName('mail_id') . ' = :id')
            ->bind(':id', $mailId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadAssocList() ?: [];
    }

    /** The campaigns of the parent mail of this mail. */
    private function parentCampaigns(int $mailId): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['c.visible', 'c.active', 'c.sent', 'c.sending_params']))
            ->from($db->quoteName('#__acym_mail', 'm'))
            ->join('INNER', $db->quoteName('#__acym_campaign', 'c'), $db->quoteName('c.mail_id') . ' = ' . $db->quoteName('m.parent_id'))
            ->where($db->quoteName('m.id') . ' = :id')
            ->bind(':id', $mailId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadAssocList() ?: [];
    }

    /** A request variable filtered like AcyMailing's "cmd", null when it is not set. */
    private function cmd(string $name): ?string
    {
        $value = $this->getApplication()->getInput()->get($name, null, 'cmd');

        return is_scalar($value) ? (string) $value : null;
    }

    private function log(string $message, int $priority): void
    {
        if (!$this->logReady) {
            Log::addLogger(['text_file' => self::LOG . '.php'], Log::ALL, [self::LOG]);
            $this->logReady = true;
        }

        Log::add($message, $priority, self::LOG);
    }
}
