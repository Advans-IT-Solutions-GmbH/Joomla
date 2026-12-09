<?php
/*
 * The public page with the captcha of the Global Configuration: no widget and no check while the
 * setting is empty; with a captcha the widget is shown in a labelled group, an unsolved or wrong
 * answer is refused before admission (no request, no counter, no mail), a missing captcha plugin
 * fails closed, and the correct answer lets the request through. The captcha is a synthetic
 * provider registered in Joomla's captcha registry, so the suite runs the same on 5.4 and 6.x.
 */
require __DIR__ . '/bootstrap.php';

use Joomla\CMS\Captcha\CaptchaProviderInterface;
use Joomla\CMS\Captcha\CaptchaRegistry;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Session\Session;

final class PrivacyTestCaptchaProvider implements CaptchaProviderInterface
{
    public const ANSWER = 'privacy-test-captcha-solved';

    public function getName(): string
    {
        return 'privacytestcaptcha';
    }

    public function display(string $name = '', array $attributes = []): string
    {
        return '<input type="hidden" data-privacy-test-captcha name="' . htmlspecialchars($name, ENT_QUOTES)
            . '" id="' . htmlspecialchars((string) ($attributes['id'] ?? $name), ENT_QUOTES) . '">';
    }

    public function checkAnswer(?string $code = null): bool
    {
        return $code === self::ANSWER;
    }

    public function setupField(FormField $field, \SimpleXMLElement $element): void
    {
    }
}

$intercepted = 0;
$app->getDispatcher()->addListener('onMailBeforeRendering', static function () use (&$intercepted): void {
    $intercepted++;
    throw new RuntimeException('Deliberately unavailable isolated test transport.');
});
$registry = $container->get(CaptchaRegistry::class);
$registry->initRegistry();
$registry->add(new PrivacyTestCaptchaProvider());
// The page sets its title on the document, which a CLI application has not created.
$app->loadDocument($container->get(\Joomla\CMS\Document\FactoryInterface::class)->createDocument('html'));
$plugin = $app->bootPlugin('privacyrequests', 'system');
privacyAssert($plugin instanceof \Advans\Plugin\System\PrivacyRequests\Extension\PrivacyRequests, 'The installed plugin boots');

$inputProperty = new ReflectionProperty(\Joomla\Application\AbstractWebApplication::class, 'input');
$page = static function (string $method, array $post = []) use ($app, $plugin, $inputProperty): string {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
    $_POST = $method === 'POST' ? $post : [];
    $_GET = [];
    $_REQUEST = $_POST;
    $inputProperty->setValue($app, new \Joomla\Input\Input());
    $event = new AjaxEvent('onAjaxPrivacyrequests', ['subject' => $app]);
    $plugin->onAjaxPrivacyrequests($event);

    return implode('', (array) $event->getArgument('result', []));
};
$requests = static fn (string $email): int => (int) $db->setQuery('SELECT COUNT(*) FROM #__privacy_requests WHERE email='
    . $db->quote($email))->loadResult();
$attempts = static fn (): int => (int) $db->setQuery('SELECT COUNT(*) FROM #__privacy_guest_attempts')->loadResult();
$token = Session::getFormToken();
$email = 'ci-captcha-' . bin2hex(random_bytes(6)) . '@example.test';
$failed = $app->getLanguage()->_('PLG_SYSTEM_PRIVACYREQUESTS_CAPTCHA_FAILED');
$previous = $app->get('captcha');

try {
    $app->set('captcha', '0');
    $html = $page('GET');
    privacyAssert(!str_contains($html, 'privacy-captcha-label') && !str_contains($html, 'name="captcha"'),
        'Without a Default Captcha the page shows no captcha');

    $app->set('captcha', 'privacytestcaptcha');
    $html = $page('GET');
    $document = new DOMDocument();
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $group = $xpath->query('//form//*[@role="group"][@aria-labelledby="privacy-captcha-label"]')->item(0);
    privacyAssert($group instanceof DOMElement && $xpath->query('.//*[@id="privacy-captcha-label"]', $group)->length === 1
        && $xpath->query('.//input[@name="captcha"][@id="privacy-captcha"]', $group)->length === 1,
        'The widget is rendered inside the form in a group labelled by its visible name');

    $before = $attempts();
    foreach (['' => 'without an answer', 'wrong' => 'with a wrong answer'] as $answer => $label) {
        $html = $page('POST', [$token => '1', 'email' => $email, 'operation' => 'request', 'captcha' => $answer]);
        privacyAssert(str_contains($html, htmlspecialchars($failed, ENT_QUOTES, 'UTF-8')) && $requests($email) === 0
            && $attempts() === $before && $intercepted === 0, 'A request ' . $label . ' is refused before admission, nothing stored or sent');
        privacyAssert(str_contains($html, 'value="' . htmlspecialchars($email, ENT_QUOTES) . '"'), 'The refused form keeps the entered address ' . $label);
    }
    $html = $page('POST', [$token => '1', 'email' => $email, 'operation' => 'confirm', 'confirm_token' => str_repeat('a', 32), 'captcha' => '']);
    privacyAssert(str_contains($html, htmlspecialchars($failed, ENT_QUOTES, 'UTF-8')) && $attempts() === $before,
        'A confirmation without an answer is refused before admission');

    $app->set('captcha', 'privacymissingcaptcha');
    $html = $page('GET');
    privacyAssert(str_contains($html, htmlspecialchars($app->getLanguage()->_('PLG_SYSTEM_PRIVACYREQUESTS_CAPTCHA_UNAVAILABLE'), ENT_QUOTES, 'UTF-8')),
        'A configured captcha that cannot load says so on the page');
    $html = $page('POST', [$token => '1', 'email' => $email, 'operation' => 'request', 'captcha' => PrivacyTestCaptchaProvider::ANSWER]);
    privacyAssert(str_contains($html, htmlspecialchars($failed, ENT_QUOTES, 'UTF-8')) && $requests($email) === 0,
        'A configured captcha that cannot load fails closed');

    $app->set('captcha', 'privacytestcaptcha');
    $html = $page('POST', [$token => '1', 'email' => $email, 'operation' => 'request', 'captcha' => PrivacyTestCaptchaProvider::ANSWER]);
    privacyAssert(!str_contains($html, htmlspecialchars($failed, ENT_QUOTES, 'UTF-8')) && $requests($email) === 1 && $intercepted > 0,
        'The correct answer lets the request through to the Core request');
} finally {
    $app->set('captcha', $previous);
}
