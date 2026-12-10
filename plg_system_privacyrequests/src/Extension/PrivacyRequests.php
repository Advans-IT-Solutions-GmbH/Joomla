<?php
/**
 * @package     Privacy Requests
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\PrivacyRequests\Extension;

use Advans\Plugin\System\PrivacyRequests\Service\Admission;
use Advans\Plugin\System\PrivacyRequests\Service\GuestRequests;
use Advans\Plugin\System\PrivacyRequests\Service\OperationLock;
use Joomla\CMS\Captcha\Captcha;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Privacy\Administrator\Removal\Status;
use Joomla\Component\Privacy\Administrator\Table\RequestTable;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Utilities\IpHelper;

defined('_JEXEC') or die;

final class PrivacyRequests extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    protected $autoloadLanguage = true;
    private int $removing = 0;
    private int $completing = 0;
    private ?OperationLock $operationLock = null;
    private array $initialMessages = [];
    public const ROUTE = 'index.php?option=com_ajax&plugin=privacyrequests&group=system&format=html';

    public static function getSubscribedEvents(): array
    {
        return [
            'onAjaxPrivacyrequests' => 'onAjaxPrivacyrequests',
            'onContentBeforeSave' => 'onContentBeforeSave',
            'onPrivacyCanRemoveData' => 'onPrivacyCanRemoveData',
            'onAfterRoute' => 'onAfterRoute',
            'onBeforeRespond' => 'onBeforeRespond',
            'application.before_respond' => 'onBeforeRespond',
            'onAfterRender' => 'onAfterRender',
            'onBeforeCompileHead' => 'onBeforeCompileHead',
        ];
    }

    public function onAjaxPrivacyrequests(EventInterface $event): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $app->setHeader('Cache-Control', 'no-store, private', true);
        $app->setHeader('Referrer-Policy', 'no-referrer', true);
        $app->getDocument()->setTitle(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_TITLE'));
        $input = $app->getInput();
        if ($input->getCmd('task') === 'capabilities' && strtoupper($input->getMethod()) === 'GET') {
            if ($input->getCmd('format') !== 'json') {
                throw new \RuntimeException(Text::_('JERROR_LAYOUT_REQUESTED_RESOURCE_WAS_NOT_FOUND'), 406);
            }
            $url = rtrim(Uri::root(), '/') . '/' . self::ROUTE;
            $event->addResult([
                'capability' => 'core-privacy-guest-remove',
                'schema' => 1,
                'enabled' => true,
                'requiresAccount' => false,
                'requestUrl' => $url,
                'confirmationUrl' => $url,
                'core' => 'com_privacy',
                'returnRedirects' => false,
            ]);

            return;
        }
        $email = '';
        $token = $input->get->getString('confirm_token', '');
        $message = '';
        if (strtoupper($input->getMethod()) === 'POST') {
            $email = trim($input->post->getString('email', ''));
            $token = trim($input->post->getString('confirm_token', ''));
            if ((string) $input->post->get(Session::getFormToken(), '', 'alnum') === '') {
                $message = Text::_('JINVALID_TOKEN_NOTICE');
            } elseif (!$this->captchaPassed()) {
                // Checked before admission: an unsolved captcha neither counts against the limits
                // nor sends a mail, and the page does not reveal whether the address is valid.
                $message = Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CAPTCHA_FAILED');
            } elseif (!GuestRequests::validAddress($email)) {
                $message = Text::_('PLG_SYSTEM_PRIVACYREQUESTS_INVALID_EMAIL');
            } else {
                $operation = $input->post->getCmd('operation', '') === 'confirm' ? 'confirm' : 'request';
                try {
                    // This is a site-wide availability decision, before admission or
                    // address-dependent shortcuts, not an account/request oracle.
                    if ($operation === 'request' && !(bool) $app->get('mailonline', 1)) {
                        throw new \RuntimeException('Outgoing privacy confirmation mail is disabled.');
                    }
                    $admission = new Admission($this->getDatabase(), (string) $app->get('secret', ''));
                    $admitted = $admission->reserve($operation, $email, (string) IpHelper::getIp());
                    $service = new GuestRequests($this->getDatabase(), $app, $admission);
                    if ($operation === 'request') {
                        if ($admitted) {
                            $service->request($email);
                        }
                        // Existing, new, confirmed and rate-limited addresses receive the same answer.
                        $message = Text::_('PLG_SYSTEM_PRIVACYREQUESTS_RECEIVED');
                    } else {
                        // A refused attempt does the same password work, without a usable token.
                        $result = $service->confirm($email, $admitted ? $token : bin2hex(random_bytes(24)));
                        $message = match ($result) {
                            'confirmed' => Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONFIRMED'),
                            'expired' => Text::_('PLG_SYSTEM_PRIVACYREQUESTS_EXPIRED'),
                            default => Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONFIRM_FAILED'),
                        };
                    }
                } catch (\Throwable $e) {
                    // The public response must never include addresses, SQL, tokens or exception details.
                    Log::add('Privacy request operation failed (' . get_class($e) . ').', Log::ERROR, 'plg_system_privacyrequests');
                    $message = Text::_('PLG_SYSTEM_PRIVACYREQUESTS_UNAVAILABLE');
                }
            }
        }
        $event->addResult($this->form($email, $token, $message));
    }

    /**
     * A collation match is not proof of account ownership. This runs before any
     * removal callbacks, independently of plugin ordering or later pseudonymisation.
     */
    public function onPrivacyCanRemoveData(EventInterface $event): void
    {
        $user = $event->getArgument('user');
        $request = $event->getArgument('subject');
        if ($user !== null && Admission::address((string) $user->email) !== Admission::address((string) $request->email)) {
            $status = new Status();
            $status->canRemove = false;
            $status->reason = Text::_('PLG_SYSTEM_PRIVACYREQUESTS_ACCOUNT_MISMATCH');
            $event->addResult($status);
        }
    }

    public function onContentBeforeSave(EventInterface $event): void
    {
        $table = $event->getArgument('subject');
        if (!$table instanceof RequestTable || !(int) $table->id) {
            return;
        }
        $db = $this->getDatabase();
        if ((int) $table->status === 1 && !GuestRequests::$confirming) {
            $managed = (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__privacy_guest_subjects')
                . ' WHERE request_id = ' . (int) $table->id)->loadResult();
            $data = $event->getArgument('data', []);
            if ($managed && array_key_exists('status', $data)) {
                $table->setError(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_USE_CONFIRMATION'));
                $event->addResult(false);
            }
        }
        if ($table->request_type !== 'remove' || (int) $table->status !== 2) {
            return;
        }
        $outcome = $db->setQuery('SELECT reviewed_result FROM ' . $db->quoteName('#__privacy_guest_outcomes')
            . ' WHERE request_id = ' . (int) $table->id)->loadResult();
        $form = $this->getApplication()->getInput()->post->get('jform', [], 'array');
        if ($this->operationLock === null || $this->completing !== (int) $table->id
            || (int) $outcome !== 1 || ($form['privacy_scope_reviewed'] ?? '') !== '1') {
            $table->setError(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_COMPLETION_BLOCKED'));
            $event->addResult(false);
        }
    }

    public function onAfterRender(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();
        if (!$app->isClient('administrator') || $input->getCmd('option') !== 'com_privacy'
            || $input->getCmd('view') !== 'request' || !$app->getIdentity()->authorise('core.admin', 'com_privacy')) {
            return;
        }
        $db = $this->getDatabase();
        $row = $db->setQuery('SELECT status, request_type FROM ' . $db->quoteName('#__privacy_requests')
            . ' WHERE id = ' . $input->getInt('id', 0))->loadObject();
        if (!$row || $row->request_type !== 'remove' || !in_array((int) $row->status, [0, 1], true)) {
            return;
        }
        $field = '';
        if ((int) $row->status === 0) {
            $failed = (int) $db->setQuery('SELECT delivery_failed FROM ' . $db->quoteName('#__privacy_guest_subjects')
                . ' WHERE request_id = ' . $input->getInt('id', 0))->loadResult();
            if ($failed !== 1) {
                return;
            }
            $field = '<div class="alert alert-warning" role="alert" data-privacy-delivery="failed">'
                . htmlspecialchars(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_DELIVERY_WARNING'), ENT_QUOTES, 'UTF-8')
                . $this->contactLink() . '</div>';
        } else {
            // Core's review layout does not load a Form. Add native fields through
            // the supported output hook; no Core template or model is replaced.
            $form = new Form('plg_system_privacyrequests.review', ['control' => 'jform']);
            $form->load('<form><fieldset name="default"><field name="privacy_scope_reviewed" type="checkbox"'
                . ' filter="integer" label="PLG_SYSTEM_PRIVACYREQUESTS_REVIEW_LABEL" description="PLG_SYSTEM_PRIVACYREQUESTS_REVIEW_DESC" />'
                . '<field name="privacy_remediation_reviewed" type="checkbox" filter="integer"'
                . ' label="PLG_SYSTEM_PRIVACYREQUESTS_REMEDIATION_LABEL" description="PLG_SYSTEM_PRIVACYREQUESTS_REMEDIATION_DESC" /></fieldset></form>');
            $field = $form->renderField('privacy_scope_reviewed') . $form->renderField('privacy_remediation_reviewed');
        }
        $body = preg_replace_callback('/<form\b[^>]*\bid="item-form"[^>]*>/i',
            static fn (array $match): string => $match[0] . '<div class="card card-body mt-3" data-privacyrequests-review>' . $field . '</div>',
            $app->getBody(), 1);
        if ($body === null) {
            throw new \RuntimeException('Cannot render privacy scope review.');
        }
        $app->setBody($body);
    }

    public function onBeforeCompileHead(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();
        if (!$app->isClient('administrator') || $input->getCmd('option') !== 'com_privacy'
            || $input->getCmd('view') !== 'request' || $app->getDocument()->getType() !== 'html'
            || !$app->getIdentity()->authorise('core.admin', 'com_privacy')) {
            return;
        }
        // The marker is added only when this adapter renders its native review
        // fields or delivery warning. Other Core views/templates remain unchanged.
        $scope = 'body.com_privacy.view-request:has([data-privacyrequests-review])';
        $css = <<<CSS
@media (max-width: 991.98px) {
    {$scope} #header .header-inside,
    {$scope} #header .header-title,
    {$scope} #header .header-title > .d-flex {
        block-size: auto;
        min-inline-size: 0;
    }
    {$scope} #header .header-title { flex: 1 1 0%; }
    {$scope} #header .header-title > .d-flex:first-child { flex-shrink: 0; }
    {$scope} #header .container-title { min-inline-size: 0; }
    {$scope} #header .page-title {
        white-space: normal;
        overflow-wrap: anywhere;
        line-height: 1.4;
        padding-block: .5rem;
    }
    {$scope} joomla-alert.js-pstats-alert { flex-direction: column; }
    {$scope} joomla-alert.js-pstats-alert > div {
        inline-size: auto;
        min-inline-size: 0;
    }
    {$scope} joomla-alert.js-pstats-alert .alert-heading { padding-inline-end: 2rem; }
    {$scope} joomla-alert.js-pstats-alert table,
    {$scope} #item-form table {
        table-layout: fixed;
        inline-size: 100%;
    }
    {$scope} joomla-alert.js-pstats-alert th:first-child { inline-size: 45% !important; }
    {$scope} joomla-alert.js-pstats-alert th,
    {$scope} joomla-alert.js-pstats-alert td,
    {$scope} #item-form th,
    {$scope} #item-form td,
    {$scope} #item-form dd {
        white-space: normal;
        overflow-wrap: anywhere;
    }
}
CSS;
        $app->getDocument()->getWebAssetManager()->addInlineStyle($css, ['name' => 'plg_system_privacyrequests.native-review']);
    }

    public function onAfterRoute(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();
        $command = self::coreCommand($input);
        if (!$app->isClient('administrator') || $input->getCmd('option') !== 'com_privacy'
            || !in_array($command, ['request.remove', 'request.complete'], true)
            || !$app->getIdentity()->authorise('core.admin', 'com_privacy')) {
            return;
        }
        $remove = $command === 'request.remove';
        // The same filters as Core's RequestController: remove reads uint, complete reads int.
        $id = $remove ? (int) $input->getUint('id', 0) : $input->getInt('id', 0);
        if ($id < 1 || !Session::checkToken($remove ? 'request' : 'post')) {
            return;
        }
        try {
            $this->operationLock = new OperationLock($this->getDatabase(), $id, (string) $app->get('secret'));
        } catch (\Throwable $e) {
            Log::add('Privacy operation admission failed (' . get_class($e) . ').', Log::ERROR, 'plg_system_privacyrequests');
            throw new \RuntimeException(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_OPERATION_BUSY'), 409, $e);
        }
        if ($remove) {
            $previous = $this->getDatabase()->setQuery('SELECT reviewed_result FROM '
                . $this->getDatabase()->quoteName('#__privacy_guest_outcomes') . ' WHERE request_id = ' . $id)->loadResult();
            $form = $input->post->get('jform', [], 'array');
            if ((string) $previous === '0' && ($form['privacy_remediation_reviewed'] ?? '') !== '1') {
                $this->operationLock->release();
                $this->operationLock = null;
                throw new \RuntimeException(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_REMEDIATION_REQUIRED'), 409);
            }
            $this->removing = $id;
            $this->initialMessages = $app->getMessageQueue();
            // Written BEFORE dispatch: an exception or an interrupted callback leaves
            // an incomplete outcome. Core's later Complete remains a separate operation.
            $this->outcome(0);
        } else {
            $this->completing = $id;
        }
    }

    /**
     * The controller.task Core's ComponentDispatcher will execute: `task=request.remove`,
     * `task=request.remove.x` and `controller=request&task=remove` all reach the same
     * method, and BaseController matches the task case-insensitively.
     */
    private static function coreCommand(\Joomla\Input\Input $input): string
    {
        $command = (string) $input->getCmd('task', 'display');
        if (str_contains($command, '.')) {
            [$controller, $task] = explode('.', $command);
        } else {
            $controller = (string) $input->get('controller', 'display');
            $task = $command;
        }

        return strtolower($controller . '.' . $task);
    }

    public function onBeforeRespond(): void
    {
        if ($this->operationLock === null) {
            return;
        }
        try {
            if ($this->removing > 0) {
                $success = false;
                $warnings = false;
                $messages = $this->getApplication()->getMessageQueue();
                if (array_slice($messages, 0, count($this->initialMessages)) !== $this->initialMessages) {
                    $messages = [];
                } else {
                    $messages = array_slice($messages, count($this->initialMessages));
                }
                foreach ($messages as $message) {
                    $success = $success || $message['message'] === Text::_('COM_PRIVACY_DATA_REMOVED');
                    $warnings = $warnings || in_array($message['type'], ['warning', 'error'], true);
                }
                $this->outcome($success && !$warnings ? 1 : 0);
            }
        } finally {
            $this->operationLock->release();
            $this->operationLock = null;
        }
    }

    private function outcome(int $result): void
    {
        $db = $this->getDatabase();
        $sql = 'INSERT INTO ' . $db->quoteName('#__privacy_guest_outcomes')
            . ' (request_id, reviewed_result) VALUES (' . $this->removing . ', ' . $result . ')';
        $sql .= strtolower($db->getServerType()) === 'postgresql'
            ? ' ON CONFLICT (request_id) DO UPDATE SET reviewed_result = EXCLUDED.reviewed_result'
            : ' ON DUPLICATE KEY UPDATE reviewed_result = VALUES(reviewed_result)';
        $db->setQuery($sql)->execute();
    }

    /**
     * The form posts back in the language of the page that shows it. Without lang, the language
     * filter answers a non-SEF com_ajax request in the site default language, so a visitor on an
     * English or French page got the result in German.
     */
    private function formUrl(): string
    {
        $url = rtrim(Uri::root(), '/') . '/' . self::ROUTE;
        if (!Multilanguage::isEnabled()) {
            return $url;
        }
        $languages = LanguageHelper::getLanguages('lang_code');
        $tag = $this->getApplication()->getLanguage()->getTag();
        $sef = isset($languages[$tag]) ? (string) $languages[$tag]->sef : '';

        return $sef === '' ? $url : $url . '&lang=' . rawurlencode($sef);
    }

    private function form(string $email, string $token, string $message): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $token = preg_match('/^[A-Za-z0-9]{16,64}$/D', $token) ? $token : '';
        $url = $this->formUrl();

        return '<section class="privacy-requests"><h1>' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_TITLE')) . '</h1>'
            . ($message === '' ? '' : '<p role="status">' . $escape($message) . '</p>')
            . '<p>' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_INTRO')) . '</p>'
            . '<form action="' . $escape($url) . '" method="post"><p><label for="privacy-email">'
            . $escape(Text::_('JGLOBAL_EMAIL')) . '</label> <input type="email" name="email" id="privacy-email" required maxlength="100" autocomplete="email" value="'
            . $escape($email) . '"></p><p><label for="privacy-token">' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_TOKEN'))
            . '</label> <input name="confirm_token" id="privacy-token" autocomplete="off" maxlength="64" value="' . $escape($token) . '"></p>'
            . $this->captchaField()
            . '<input type="hidden" name="' . Session::getFormToken() . '" value="1">'
            . '<button name="operation" value="request" type="submit">' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_REQUEST')) . '</button> '
            . '<button name="operation" value="confirm" type="submit">' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONFIRM')) . '</button>'
            . '</form>' . $this->contactLink()
            . '<p>' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_LIMITS')) . '</p></section>';
    }

    /**
     * The captcha chosen under Global Configuration → Default Captcha, or null when none is set.
     * The page has no captcha option of its own: with an empty setting it behaves as before.
     *
     * @throws \RuntimeException when the configured captcha plugin cannot be loaded
     */
    private function captcha(): ?Captcha
    {
        $name = (string) $this->getApplication()->get('captcha', '');

        if ($name === '' || $name === '0') {
            return null;
        }

        return Captcha::getInstance($name, ['namespace' => 'plg_system_privacyrequests']);
    }

    /**
     * Whether the posted captcha answer is valid. Without a configured captcha there is nothing
     * to check. A captcha that cannot load, or a provider that throws, fails closed.
     */
    private function captchaPassed(): bool
    {
        try {
            $captcha = $this->captcha();

            return $captcha === null
                || (bool) $captcha->checkAnswer($this->getApplication()->getInput()->post->getString('captcha', ''));
        } catch (\Throwable $e) {
            Log::add('Privacy request captcha could not be checked (' . get_class($e) . ').', Log::WARNING, 'plg_system_privacyrequests');

            return false;
        }
    }

    /**
     * The captcha widget with its visible name: the group is labelled by the text above it, so a
     * screen reader announces the widget as the security check of this form. A configured captcha
     * that renders nothing (plugin missing or disabled) says so; the server then refuses the form.
     */
    private function captchaField(): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        try {
            $captcha = $this->captcha();

            if ($captcha === null) {
                return '';
            }

            $widget = (string) $captcha->display('captcha', 'privacy-captcha', 'privacy-requests-captcha-widget');
        } catch (\Throwable $e) {
            Log::add('Privacy request captcha could not be displayed (' . get_class($e) . ').', Log::WARNING, 'plg_system_privacyrequests');
            $widget = '';
        }

        if ($widget === '') {
            return '<p role="alert">' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CAPTCHA_UNAVAILABLE')) . '</p>';
        }

        return '<div class="privacy-requests-captcha" role="group" aria-labelledby="privacy-captcha-label">'
            . '<p id="privacy-captcha-label">' . $escape(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CAPTCHA_LABEL')) . '</p>'
            . $widget . '</div>';
    }

    private function contactLink(): string
    {
        // A booted but disabled plugin has no params registry; it then offers no contact link.
        $route = trim((string) ($this->params?->get('contact_route', '') ?? ''));
        if ($route === '' || strlen($route) > 2048 || !preg_match('~^index\.php(?:\?[^\x00-\x20\x7f\\\\#]*)?$~D', $route)) {
            if ($route !== '') {
                Log::add('Invalid local privacy contact route configuration.', Log::ERROR, 'plg_system_privacyrequests');
            }

            return '<p role="note">' . htmlspecialchars(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONTACT_UNCONFIGURED'), ENT_QUOTES, 'UTF-8') . '</p>';
        }

        return '<p><a data-privacy-contact href="'
            . htmlspecialchars($this->contactUrl($route), ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONTACT'), ENT_QUOTES, 'UTF-8') . '</a></p><p>'
            . htmlspecialchars(Text::_('PLG_SYSTEM_PRIVACYREQUESTS_CONTACT_NOTE'), ENT_QUOTES, 'UTF-8') . '</p>';
    }

    /**
     * Address of the configured contact route. On a multilingual site the public page links the
     * version of the contact page in the language of the page (Joomla associations) and builds
     * the address with the router, so it carries the language path. Without such a version, or on
     * a single-language site, or in the administrator, the configured route is linked as before.
     */
    private function contactUrl(string $route): string
    {
        $fallback = rtrim(Uri::root(), '/') . '/' . $route;
        $app = $this->getApplication();
        if (!$app->isClient('site') || !Multilanguage::isEnabled()) {
            return $fallback;
        }

        try {
            $localised = self::localiseRoute(
                $route,
                $app->getLanguage()->getTag(),
                fn (int $id): ?object => $this->siteMenuItem($id),
                fn (int $id): array => self::menuAssociations($id),
                fn (string $option, string $view, int $id): array => $this->itemAssociations($option, $view, $id),
                fn (string $option, string $view, int $id): ?string => $this->itemLanguage($option, $view, $id)
            );
            // Relative path from the router, host from Uri::root() like the fallback: an absolute
            // Route::link() would take the host from the request (Host header), not from live_site.
            $path = Route::link('site', $localised, false, Route::TLS_IGNORE, false);
        } catch (\Throwable $e) {
            Log::add('Privacy contact route could not be localised: ' . $e->getMessage(), Log::WARNING, 'plg_system_privacyrequests');

            return $fallback;
        }

        if (!\is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }

        return Uri::getInstance(Uri::root())->toString(['scheme', 'user', 'pass', 'host', 'port']) . $path;
    }

    /**
     * Targets whose language versions are resolved: component => view => [table, association
     * context, state column, category column].
     */
    private const TARGETS = [
        'com_content' => [
            'article' => ['#__content', 'com_content.item', 'state', 'catid'],
            'category' => ['#__categories', 'com_categories.item', 'published', ''],
        ],
        'com_contact' => [
            'contact' => ['#__contact_details', 'com_contact.item', 'published', 'catid'],
            'category' => ['#__categories', 'com_categories.item', 'published', ''],
        ],
    ];

    /**
     * The configured route for a page in the language $tag, as an internal URL with lang for the
     * router. Pure apart from the four lookups, so it is unit-testable outside Joomla.
     *
     *  - The target is the article, contact or category the route names, or, for a bare menu
     *    route (index.php?Itemid=n), the one its menu item links.
     *  - A usable version of the target in $tag (association, published, visible) replaces it.
     *    Without one the configured target stays, in its own language, so it still opens.
     *  - A menu item is kept only if it opens exactly that final target in that language or in
     *    all languages (*): the configured one or its association in $tag. Otherwise the router
     *    picks one.
     *  - A route without such a target follows only the association of its menu item; a bare
     *    menu route then takes that menu item's link, with its parameters.
     *  - A replaced article or contact id drops catid, so the router derives the category.
     *
     * @param callable(int): ?object                           $menuItem     reachable site menu item or null
     * @param callable(int): array<string,int>                 $menuAssoc    language tag => menu item id
     * @param callable(string, string, int): array<string,int> $itemAssoc    language tag => usable item id
     * @param callable(string, string, int): ?string           $itemLanguage language of the item, null if unknown
     */
    public static function localiseRoute(
        string $route,
        string $tag,
        callable $menuItem,
        callable $menuAssoc,
        callable $itemAssoc,
        callable $itemLanguage
    ): string {
        $query = self::routeQuery($route);
        $itemId = (int) ($query['Itemid'] ?? 0);
        unset($query['Itemid']);
        $item = $itemId > 0 ? $menuItem($itemId) : null;
        $menuQuery = \is_object($item) ? self::routeQuery((string) ($item->link ?? '')) : [];
        // Bare: the route only names the menu item, or repeats exactly what it opens.
        $bare = $query === [] || ($menuQuery !== [] && $query == $menuQuery);
        if ($bare && \is_object($item)) {
            $query = $menuQuery;
        }

        // The menu item for the page language: the configured one or its association.
        $menuLanguage = \is_object($item) ? (string) ($item->language ?? '*') : '';
        $pageMenu = 0;
        if (\is_object($item)) {
            if ($menuLanguage === $tag || $menuLanguage === '*') {
                $pageMenu = $itemId;
            } else {
                $other = (int) ($menuAssoc($itemId)[$tag] ?? 0);
                $pageMenu = $other > 0 && \is_object($menuItem($other)) ? $other : 0;
            }
        }

        $target = self::target($query);
        if ($target === null) {
            if ($pageMenu > 0) {
                if ($bare && $pageMenu !== $itemId) {
                    // A bare route opens what the associated menu item opens, with its parameters.
                    $query = self::routeQuery((string) ($menuItem($pageMenu)->link ?? ''));
                }
                $query['Itemid'] = (string) $pageMenu;
                $lang = $tag;
            } elseif (\is_object($item)) {
                $query['Itemid'] = (string) $itemId;
                $lang = $menuLanguage === '*' ? $tag : $menuLanguage;
            } else {
                $lang = $tag;
            }
            $query['lang'] = $lang;

            return 'index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        [$option, $view, $id] = $target;
        $translated = (int) ($itemAssoc($option, $view, $id)[$tag] ?? 0);
        if ($translated > 0) {
            $query['id'] = (string) $translated;
            // The translation may sit in another category: the router derives it from the id.
            unset($query['catid']);
            $lang = $tag;
        } else {
            $source = (string) ($itemLanguage($option, $view, $id) ?? '');
            $lang = $source === '' || $source === '*' ? $tag : $source;
        }

        $final = [$option, $view, (int) $query['id']];
        foreach (array_unique([$pageMenu, $itemId]) as $candidate) {
            $menu = $candidate > 0 ? $menuItem($candidate) : null;
            if (\is_object($menu) && \in_array((string) ($menu->language ?? '*'), [$lang, '*'], true)
                && self::target(self::routeQuery((string) ($menu->link ?? ''))) === $final) {
                $query['Itemid'] = (string) $candidate;
                break;
            }
        }
        $query['lang'] = $lang;

        return 'index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Query of an internal URL: string values only, without lang. */
    private static function routeQuery(string $url): array
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $query = array_filter($query, 'is_string');
        unset($query['lang']);

        return $query;
    }

    /** [option, view, id] when the query names a target of TARGETS, else null. */
    private static function target(array $query): ?array
    {
        $option = (string) ($query['option'] ?? '');
        $view = (string) ($query['view'] ?? '');
        $id = (int) ($query['id'] ?? 0);

        return $id > 0 && isset(self::TARGETS[$option][$view]) ? [$option, $view, $id] : null;
    }

    /** Published site menu item the current user may open, or null. */
    private function siteMenuItem(int $id): ?object
    {
        $menu = $this->getApplication()->getMenu();
        $item = $menu->getItem($id);

        return \is_object($item) && $menu->authorise($id) ? $item : null;
    }

    /** @return array<string,int> language tag => associated menu item id */
    private static function menuAssociations(int $id): array
    {
        $out = [];
        foreach (\Joomla\Component\Menus\Administrator\Helper\MenusHelper::getAssociations($id) as $tag => $other) {
            $out[(string) $tag] = (int) $other;
        }

        return $out;
    }

    /** Language of the target item, null if unknown. */
    private function itemLanguage(string $option, string $view, int $id): ?string
    {
        if (!isset(self::TARGETS[$option][$view])) {
            return null;
        }

        $db = $this->getDatabase();
        $language = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName('language'))
                ->from($db->quoteName(self::TARGETS[$option][$view][0]))
                ->where($db->quoteName('id') . ' = ' . (int) $id)
        )->loadResult();

        return \is_string($language) ? $language : null;
    }

    /**
     * Associated versions of an article, contact or category that a visitor can open:
     * published, visible to the visitor and, for articles and contacts, within their publishing
     * window and in a published category the visitor may see.
     *
     * @return array<string,int> language tag => item id
     */
    private function itemAssociations(string $option, string $view, int $id): array
    {
        if (!isset(self::TARGETS[$option][$view])) {
            return [];
        }
        [$table, $context, $state, $cat] = self::TARGETS[$option][$view];
        $identity = $this->getApplication()->getIdentity();
        $levels = implode(',', array_map('intval', ($identity ? $identity->getAuthorisedViewLevels() : []) ?: [1]));

        $clauses = ['c2.' . $state . ' = 1', 'c2.access IN (' . $levels . ')'];
        if ($cat !== '') {
            $db = $this->getDatabase();
            $now = $db->quote(\Joomla\CMS\Factory::getDate()->toSql());
            $clauses[] = '(c2.publish_up IS NULL OR c2.publish_up <= ' . $now . ')';
            $clauses[] = '(c2.publish_down IS NULL OR c2.publish_down > ' . $now . ')';
            $clauses[] = 'ca.published = 1';
            $clauses[] = 'ca.access IN (' . $levels . ')';
        }
        // Joomla does not open an item below an unpublished or trashed parent category either
        // (same rule as the core article model); a hidden parent hides it from the visitor too.
        $node = $cat !== '' ? 'ca' : 'c2';
        $clauses[] = 'NOT EXISTS (SELECT 1 FROM #__categories AS anc WHERE anc.extension = ' . $node . '.extension'
            . ' AND anc.lft < ' . $node . '.lft AND anc.rgt > ' . $node . '.rgt'
            . ' AND (anc.published <= 0 OR anc.access NOT IN (' . $levels . ')))';

        $associations = Associations::getAssociations($option, $table, $context, $id, 'id', 'alias', $cat, $clauses);
        $out = [];
        foreach ($associations as $tag => $item) {
            $out[(string) $tag] = (int) ($item->id ?? 0);
        }

        return $out;
    }
}