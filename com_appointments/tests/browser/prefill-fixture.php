<?php
/**
 * Disposable, mail-disabled test sites only. Creates a public telephone event type with booking
 * fields for the prefill link (company, title, a plain text field, a checkbox) for
 * prefill.spec.cjs. Synthetic data only; nothing is read from the site but its configuration.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('PREFILL_TEST') !== '1') {
    throw new RuntimeException('Explicit disposable-site CLI opt-in required.');
}
$root = realpath((string) getenv('PREFILL_SITE'));
$baseUrl = rtrim((string) getenv('PREFILL_BASE_URL'), '/');
if (!$root || !in_array(parse_url($baseUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
    throw new RuntimeException('A disposable site path and loopback URL are required.');
}
define('_JEXEC', 1);
require $root . DIRECTORY_SEPARATOR . 'configuration.php';
$config = new JConfig();
if ($config->mailonline || !in_array(explode(':', $config->host)[0], ['mysql', 'localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Local database and disabled mail are required.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$db->set_charset('utf8mb4');
$p = $config->dbprefix;
$now = gmdate('Y-m-d H:i:s');
$tag = 'prefill-' . bin2hex(random_bytes(5));
$host = (int) $db->query("SELECT u.id FROM {$p}users u JOIN {$p}user_usergroup_map m ON m.user_id = u.id WHERE m.group_id = 8 ORDER BY u.id LIMIT 1")->fetch_row()[0];
if ($host < 1) {
    throw new RuntimeException('The test site has no Super User to host the event type.');
}

$insert = static function (string $table, array $row) use ($db, $p): int {
    $columns = implode(', ', array_map(static fn (string $name): string => '`' . $name . '`', array_keys($row)));
    $values = implode(', ', array_map(static fn ($value): string => is_int($value) ? (string) $value : "'" . $db->real_escape_string((string) $value) . "'", $row));
    $db->query("INSERT INTO {$p}{$table} ({$columns}) VALUES ({$values})");

    return (int) $db->insert_id;
};

$schedule = $insert('appointments_schedules', ['title' => $tag, 'timezone' => 'UTC', 'owner_user_id' => $host, 'published' => 1,
    'created_utc' => $now, 'modified_utc' => $now]);
for ($weekday = 1; $weekday <= 7; $weekday++) {
    $insert('appointments_schedule_rules', ['schedule_id' => $schedule, 'weekday' => $weekday, 'start_time' => '00:00:00', 'end_time' => '23:30:00', 'is_unavailable' => 0]);
}
$event = $insert('appointments_eventtypes', ['title' => $tag, 'alias' => $tag, 'schedule_id' => $schedule, 'host_user_id' => $host,
    'location_type' => 'phone_invitee_calls', 'min_notice_minutes' => 60, 'horizon_days' => 60, 'feed_token' => bin2hex(random_bytes(32)),
    'created_utc' => $now, 'modified_utc' => $now]);
$fields = [];
foreach ([
    'company' => ['type' => 'text', 'label' => 'Company', 'prefill_key' => 'company'],
    'title' => ['type' => 'textarea', 'label' => 'Job title', 'prefill_key' => 'title'],
    'notes' => ['type' => 'text', 'label' => 'Notes', 'prefill_key' => ''],
    'agree' => ['type' => 'checkbox', 'label' => 'Newsletter', 'prefill_key' => ''],
] as $name => $field) {
    $fields[$name] = $insert('appointments_fields', $field + ['eventtype_id' => $event, 'options' => '[]', 'required' => 0, 'published' => 1,
        'ordering' => count($fields) + 1]);
}

// The public booking page opens only through a published menu item of its type (MenuViews), as on a real site.
$link = 'index.php?option=com_appointments&view=eventtype&id=' . $event;
$component = (int) $db->query("SELECT extension_id FROM {$p}extensions WHERE type='component' AND element='com_appointments'")->fetch_row()[0];
$menutype = (string) ($db->query("SELECT menutype FROM {$p}menu WHERE client_id=0 AND home=1 ORDER BY id LIMIT 1")->fetch_row()[0] ?? 'mainmenu');
$menu = $insert('menu', ['menutype' => $menutype, 'title' => $tag, 'alias' => $tag, 'note' => '', 'path' => $tag, 'link' => $link, 'type' => 'component',
    'published' => 1, 'parent_id' => 1, 'level' => 1, 'component_id' => $component, 'browserNav' => 0, 'access' => 1, 'img' => '',
    'template_style_id' => 0, 'params' => '{}', 'lft' => 0, 'rgt' => 0, 'home' => 0, 'language' => '*', 'client_id' => 0]);

echo json_encode([
    'baseURL' => $baseUrl,
    'path' => '/' . $link . '&Itemid=' . $menu,
    'event' => $event,
    'fields' => $fields,
], JSON_THROW_ON_ERROR);
