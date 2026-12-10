<?php
/*
 * The Default Captcha of the Global Configuration on the public booking form. A synthetic captcha
 * plugin (registered through onCaptchaSetup, accepts one fixed answer) is placed on the test site
 * for this suite only, so the same checks run on Joomla 5.4 and 6.x:
 *   - no captcha setting: no widget, the booking works as before;
 *   - with the captcha: the widget sits in a group labelled by its visible name, a booking without
 *     or with a wrong answer is refused before anything is stored and keeps the entries;
 *   - a configured captcha plugin that is missing fails closed;
 *   - the correct answer books the appointment.
 */

require __DIR__ . '/appointments-fixtures.php';

const CAPTCHA_PLUGIN = 'advanstestcaptcha';
const CAPTCHA_ANSWER = 'advans-test-captcha-solved';

$fixture = new AppointmentsFixture('captcha');
$db = $fixture->db;
$prefix = $fixture->prefix;
$root = appointments_test_root();
$configPath = $root . '/configuration.php';
$pluginDir = $root . '/plugins/captcha/' . CAPTCHA_PLUGIN;
$originalConfig = file_get_contents($configPath);
$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};
$setCaptcha = static function (string $name) use ($configPath, $originalConfig): void {
    $config = preg_replace('/public\s+\$captcha\s*=\s*[^;]*;/', 'public $captcha = ' . var_export($name, true) . ';', $originalConfig, 1, $count);

    if ($config === null || $count !== 1 || file_put_contents($configPath, $config) === false) {
        throw new RuntimeException('The captcha setting of the test configuration could not be written.');
    }

    // The web server may cache compiled files for up to two seconds.
    clearstatcache();
    sleep(3);
};
$xpathOf = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    @$document->loadHTML($html);

    return new DOMXPath($document);
};
$bookings = static fn (int $event): int => (int) $db->query("SELECT COUNT(*) AS n FROM {$prefix}appointments_bookings WHERE eventtype_id={$event}")->fetch_assoc()['n'];
$refusal = 'The security check has not been completed. Please complete it and resubmit the booking.';

try {
    if ($originalConfig === false) {
        throw new RuntimeException('The test configuration could not be read.');
    }

    // The synthetic captcha plugin: a provider in Joomla's captcha registry, no external service.
    if (!is_dir($pluginDir . '/services') && !mkdir($pluginDir . '/services', 0755, true)) {
        throw new RuntimeException('The synthetic captcha plugin could not be created.');
    }

    file_put_contents($pluginDir . '/services/provider.php', <<<'PHP'
<?php
defined('_JEXEC') or die;

use Joomla\CMS\Captcha\CaptchaProviderInterface;
use Joomla\CMS\Event\Captcha\CaptchaSetupEvent;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\SubscriberInterface;

if (!class_exists('AdvansTestCaptchaProvider', false)) {
    final class AdvansTestCaptchaProvider implements CaptchaProviderInterface
    {
        public function getName(): string
        {
            return 'advanstestcaptcha';
        }

        public function display(string $name = '', array $attributes = []): string
        {
            return '<input type="hidden" data-advans-test-captcha name="' . htmlspecialchars($name, ENT_QUOTES)
                . '" id="' . htmlspecialchars((string) ($attributes['id'] ?? $name), ENT_QUOTES) . '">';
        }

        public function checkAnswer(?string $code = null): bool
        {
            return $code === 'advans-test-captcha-solved';
        }

        public function setupField(FormField $field, \SimpleXMLElement $element): void
        {
        }
    }

    final class AdvansTestCaptchaPlugin extends CMSPlugin implements SubscriberInterface
    {
        public static function getSubscribedEvents(): array
        {
            return ['onCaptchaSetup' => 'setup'];
        }

        public function setup(CaptchaSetupEvent $event): void
        {
            $event->getCaptchaRegistry()->add(new AdvansTestCaptchaProvider());
        }
    }
}

return new class implements ServiceProviderInterface
{
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, static fn (): PluginInterface
            => new AdvansTestCaptchaPlugin((array) PluginHelper::getPlugin('captcha', 'advanstestcaptcha')));
    }
};
PHP);
    $db->query("DELETE FROM {$prefix}extensions WHERE type='plugin' AND folder='captcha' AND element='" . CAPTCHA_PLUGIN . "'");
    $db->query("INSERT INTO {$prefix}extensions (name,type,element,folder,client_id,enabled,access,manifest_cache,params,custom_data)"
        . " VALUES ('plg_captcha_" . CAPTCHA_PLUGIN . "','plugin','" . CAPTCHA_PLUGIN . "','captcha',0,1,1,'{}','{}','')");

    $event = $fixture->event();
    $start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+3 days')->format('Y-m-d') . ' 11:00:00';

    // Without a Default Captcha the form has no captcha.
    $setCaptcha('0');
    $client = new AppointmentsHttp(appointments_test_base_url(), 'captcha-none');
    $html = $client->request(appointments_page($event, '&timezone=UTC&start=' . urlencode($start)));
    $check($client->status === 200 && str_contains($html, 'id="appointment-details-form"')
        && $xpathOf($html)->query('//*[@data-appointments-captcha]')->length === 0 && !str_contains($html, 'name="captcha"'),
        'Without a Default Captcha the booking form shows no captcha');

    $setCaptcha(CAPTCHA_PLUGIN);
    $client = new AppointmentsHttp(appointments_test_base_url(), 'captcha-guest');
    [$browser, $path, $form] = $client->bookingForm($event, $start, ['first_name' => 'Captcha', 'last_name' => 'Kept']);
    $html = $client->request(appointments_page($event, '&timezone=UTC&start=' . urlencode($start)));
    $xpath = $xpathOf($html);
    $group = $xpath->query('//form[@id="appointment-details-form"]//*[@data-appointments-captcha][@role="group"][@aria-labelledby="booking-captcha-label"]')->item(0);
    $check($group instanceof DOMElement
        && trim((string) $xpath->query('.//*[@id="booking-captcha-label"]', $group)->item(0)?->textContent) === 'Security check'
        && $xpath->query('.//input[@name="captcha"][@id="booking-captcha"]', $group)->length === 1,
        'The widget sits inside the booking form, in a group labelled by its visible name');
    $check($xpath->query('//form[@id="appointment-time-form"]//*[@data-appointments-captcha]')->length === 0,
        'The date-and-time step carries no captcha');

    sleep(2);
    foreach (['without an answer' => null, 'with a wrong answer' => 'wrong'] as $label => $answer) {
        $post = $form;
        if ($answer !== null) {
            $post['captcha'] = $answer;
        }
        $html = $browser->request($path, $post);
        $values = $xpathOf($html);
        $check(str_contains($html, $refusal) && $bookings($event) === 0, 'A booking ' . $label . ' is refused before anything is stored');
        $check($values->query('//input[@id="booking-first_name"][@value="Captcha"]')->length === 1
            && $values->query('//input[@id="booking-last_name"][@value="Kept"]')->length === 1,
            'The refused form keeps the entries (' . $label . ')');
    }

    // A captcha plugin that is configured but missing renders nothing and refuses every booking.
    $setCaptcha('advansmissingcaptcha');
    $html = $client->request(appointments_page($event, '&timezone=UTC&start=' . urlencode($start)));
    $check(str_contains($html, 'The security check cannot be loaded'), 'A configured captcha that cannot load says so in the form');
    $post = $form;
    $post['captcha'] = CAPTCHA_ANSWER;
    $html = $browser->request($path, $post);
    $check(str_contains($html, $refusal) && $bookings($event) === 0, 'A configured captcha that cannot load fails closed');

    $setCaptcha(CAPTCHA_PLUGIN);
    $html = $browser->request($path, $post);
    $check(preg_match('/Appointment (?:received|confirmed)/', $html) === 1 && $bookings($event) === 1,
        'The correct answer books the appointment');
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    $failures++;
} finally {
    if ($originalConfig !== false) {
        file_put_contents($configPath, $originalConfig);
    }
    $db->query("DELETE FROM {$prefix}extensions WHERE type='plugin' AND folder='captcha' AND element='" . CAPTCHA_PLUGIN . "'");
    @unlink($pluginDir . '/services/provider.php');
    @rmdir($pluginDir . '/services');
    @rmdir($pluginDir);
    $fixture->cleanup();
}
exit($failures ? 1 : 0);
