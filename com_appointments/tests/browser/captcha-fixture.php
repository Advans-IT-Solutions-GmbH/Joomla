<?php
/**
 * Disposable, mail-disabled test sites only. Places a synthetic captcha plugin (registered through
 * onCaptchaSetup, a hidden field, no external service) on the test site for captcha-draft.spec.cjs.
 * The workflow then selects it as the Default Captcha (config:set captcha=advanstestcaptcha). The
 * same provider as tests/scripts/24-captcha.php. Nothing is read from the site but its configuration.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('CAPTCHA_TEST') !== '1') {
    throw new RuntimeException('Explicit disposable-site CLI opt-in required.');
}
$root = realpath((string) getenv('CAPTCHA_SITE'));
if (!$root) {
    throw new RuntimeException('A disposable site path is required.');
}
define('_JEXEC', 1);
require $root . DIRECTORY_SEPARATOR . 'configuration.php';
$config = new JConfig();
if ($config->mailonline || !in_array(explode(':', $config->host)[0], ['mysql', 'localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Local database and disabled mail are required.');
}

$dir = $root . '/plugins/captcha/advanstestcaptcha/services';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    throw new RuntimeException('The synthetic captcha plugin could not be created.');
}
file_put_contents($dir . '/provider.php', <<<'PHP'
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

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$db->set_charset('utf8mb4');
$p = $config->dbprefix;
$db->query("DELETE FROM {$p}extensions WHERE type='plugin' AND folder='captcha' AND element='advanstestcaptcha'");
$db->query("INSERT INTO {$p}extensions (name,type,element,folder,client_id,enabled,access,manifest_cache,params,custom_data)"
    . " VALUES ('plg_captcha_advanstestcaptcha','plugin','advanstestcaptcha','captcha',0,1,1,'{}','{}','')");
echo "advanstestcaptcha\n";
