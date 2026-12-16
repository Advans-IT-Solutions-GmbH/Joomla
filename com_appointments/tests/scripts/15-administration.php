<?php

require __DIR__ . '/appointments-fixtures.php';
require __DIR__ . '/appointments-joomla.php';

$fixture = new AppointmentsFixture('administration');
$admin = new AppointmentsHttp(appointments_test_base_url(), 'administration-admin');
$db = $fixture->db;
$prefix = $fixture->prefix;
$failed = 0;
$groupId = 0;
$userId = 0;
$events = [];
$templateIds = [];
$tag = 'suite-admin-' . bin2hex(random_bytes(6));
$componentRules = $db->query("SELECT rules FROM {$prefix}assets WHERE name='com_appointments'")->fetch_assoc()['rules'];
$check = static function (bool $ok, string $message) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n";
    $failed += $ok ? 0 : 1;
};
$listing = static function (AppointmentsHttp $client, array $filters = []): string {
    return $client->request('/administrator/index.php?' . http_build_query(array_replace([
        'option' => 'com_appointments', 'view' => 'bookings', 'filter_eventtype_id' => '',
        'filter_state' => '', 'filter_search' => '', 'filter_from' => '', 'filter_to' => '',
    ], $filters)));
};
$export = static function (AppointmentsHttp $client, array $filters = []) use ($listing): string {
    $token = $client->token($listing($client, $filters));
    return $client->request('/administrator/index.php?option=com_appointments', array_replace([
        'task' => 'bookings.exportCsv', $token => 1, 'filter_eventtype_id' => '',
        'filter_state' => '', 'filter_search' => '', 'filter_from' => '', 'filter_to' => '',
    ], $filters));
};
$listIds = static function (string $html): array {
    $document = new DOMDocument();
    @$document->loadHTML($html);
    $ids = [];
    foreach ((new DOMXPath($document))->query('//form[@id="adminForm"]//tbody/tr//input[@name="cid[]"]') as $input) {
        $ids[] = (int) $input->getAttribute('value');
    }

    return $ids;
};
$csvIds = static function (string $csv): array {
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        throw new RuntimeException('Cannot open the CSV assertion stream.');
    }
    try {
        if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
            throw new RuntimeException('Cannot prepare the CSV assertion stream.');
        }
        $header = fgetcsv($stream, 0, ',', '"', '');
        if ($header === false || $header[0] !== 'id') {
            throw new RuntimeException('The booking export has no CSV id column.');
        }
        $ids = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $ids[] = (int) $row[0];
        }

        return $ids;
    } finally {
        fclose($stream);
    }
};

try {
    $admin->login();
    foreach (['dashboard', 'bookings', 'eventtypes', 'schedules', 'blockeds', 'fields', 'templates', 'feeds', 'system',
        'calendars', 'invitations', 'devices', 'teamlog'] as $view) {
        $html = $admin->request('/administrator/index.php?option=com_appointments&view=' . $view);
        $check($admin->status === 200 && str_contains($html, 'class="header-title')
            && str_contains($html, '/media/com_appointments/css/admin-layout.css'),
            'Administrator page loads the layout stylesheet that keeps the title and tables inside the screen: ' . $view);
    }
    $options = $admin->request('/administrator/index.php?option=com_config&view=component&component=com_appointments');
    $document = new DOMDocument();
    @$document->loadHTML($options);
    $heading = (new DOMXPath($document))->query('//h1[contains(@class,"page-title")]')->item(0);
    $check($admin->status === 200 && $heading !== null
        && trim($heading->textContent) === 'Appointments: Options',
        'Native component Options uses its translated runtime heading, not a raw generated key');
    $check((new DOMXPath($document))->query('//fieldset[@id="jform_phone_country_choice"]//label[contains(@class,"form-check-label")]')->length === 2,
        'Long calling-code choices use native in-flow radio labels rather than fixed-height switcher labels');
    foreach (['schedule', 'blocked'] as $formView) {
        $html = $admin->request('/administrator/index.php?option=com_appointments&task=' . $formView . '.add');
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $check((new DOMXPath($document))->query('//script[contains(@src, "/validate")]')->length > 0,
            'Save & Close has its required Joomla form validator: ' . $formView);
        $admin->request('/administrator/index.php?option=com_appointments', [
            'task' => $formView . '.cancel', $admin->token($html) => 1,
        ]);
    }
    foreach ([0, 1] as $index) {
        $id = $fixture->event();
        $events[] = $id;
        $row = $db->query("SELECT * FROM {$prefix}appointments_eventtypes WHERE id={$id}")->fetch_assoc();
        $row['title'] = $tag . ($index === 0 ? '-event-allowed' : '-event-denied');
        $row['conference_params'] = [];
        $admin->submit('eventtype', $row);
        $asset = $db->query("SELECT id FROM {$prefix}assets WHERE name='com_appointments.eventtype.{$id}'")->fetch_assoc();
        $check($asset && (int) $asset['id'] > 0, 'Real event administration creates its permission asset');
    }
    [$eventA, $eventB] = $events;
    foreach ([$eventA => 'allowed', $eventB => 'denied'] as $event => $scope) {
        $db->query("INSERT INTO {$prefix}appointments_fields (eventtype_id,label,type,options) VALUES ({$event},'{$tag}-{$scope}-field','text','[]')");
    }
    foreach ([$eventA => 'allowed', $eventB => 'denied', 0 => 'sitewide'] as $event => $scope) {
        $db->query("INSERT INTO {$prefix}appointments_templates (eventtype_id,purpose,language,subject,body) VALUES ({$event},'confirmation','en-US','{$tag}-{$scope}-template','Fixture')");
        $templateIds[] = (int) $db->insert_id;
    }
    $day = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 days')->format('Y-m-d');
    // The last names sort opposite to the start times, so a list that still sorts by time fails the checks below.
    $first = $fixture->booking($eventA, $day . ' 10:00:00', ['first_name' => '=1+1', 'last_name' => 'zzz-' . $tag])['booking'];
    $second = $fixture->booking($eventA, $day . ' 11:00:00', ['first_name' => $tag . '-allowed', 'last_name' => 'aaa-' . $tag . '-surname'])['booking'];
    $third = $fixture->booking($eventB, $day . ' 12:00:00', ['first_name' => $tag . '-denied', 'email' => $tag . '-denied@example.test'])['booking'];
    $id = (int) $first['id'];
    $db->query("UPDATE {$prefix}appointments_bookings SET state=0 WHERE id={$id}");
    $html = $listing($admin, ['filter_state' => '0']);
    $check($admin->status === 200 && str_contains($html, '=1+1') && !str_contains($html, $tag . '-allowed'),
        'Pending status is an explicit filter, not an empty all-status value');
    $html = $listing($admin, ['filter_eventtype_id' => $eventA, 'filter_search' => $tag . '-allowed', 'filter_from' => $day, 'filter_to' => $day]);
    $check($admin->status === 200 && str_contains($html, $tag . '-allowed')
        && !str_contains($html, '=1+1') && !str_contains($html, $tag . '-denied'), 'Event, UTC date and contact search filters combine');
    $check($second['invitee_first_name'] === $tag . '-allowed' && $second['invitee_last_name'] === 'aaa-' . $tag . '-surname'
        && $second['invitee_name'] === $tag . '-allowed aaa-' . $tag . '-surname', 'First and last name are stored separately and as the full name');
    $html = $listing($admin, ['filter_search' => $tag . '-surname']);
    $check($admin->status === 200 && str_contains($html, $tag . '-allowed') && !str_contains($html, '=1+1'),
        'The contact search finds a booking by its last name');
    $order = static function (string $html) use ($tag): ?bool {
        $a = strpos($html, $tag . '-allowed');
        $b = strpos($html, '=1+1');

        return $a === false || $b === false ? null : $a < $b;
    };
    $asc = $order($listing($admin, ['filter_eventtype_id' => $eventA, 'list' => ['fullordering' => 'b.invitee_last_name ASC']]));
    $desc = $order($listing($admin, ['filter_eventtype_id' => $eventA, 'list' => ['fullordering' => 'b.invitee_last_name DESC']]));
    $byTime = $order($listing($admin, ['filter_eventtype_id' => $eventA, 'list' => ['fullordering' => 'b.start_utc ASC']]));
    $check($admin->status === 200 && $asc === true && $desc === false && $byTime === false,
        'The booking list sorts by last name in both directions, against the order of the start times');
    $csv = $export($admin, ['filter_eventtype_id' => $eventA]);
    $check(str_contains($csv, 'invitee_name,invitee_first_name,invitee_last_name,invitee_email')
        && str_contains($csv, $tag . '-surname'), 'CSV exports first and last name next to the full name');
    $listing($admin, ['list' => ['fullordering' => 'b.start_utc DESC']]);
    $check($admin->status === 200 && str_starts_with($csv, 'id,eventtype_title,')
        && str_contains($csv, "'=1+1") && str_contains($csv, $tag . '-allowed') && !str_contains($csv, $tag . '-denied'),
        'CSV uses the selected scope, neutralises spreadsheet formulas and is not an HTML response');
    $admin->request('/administrator/index.php?option=com_appointments&task=bookings.exportCsv');
    $check($admin->status === 403, 'CSV requires a token-protected POST');
    $detail = $admin->request('/administrator/index.php?option=com_appointments&view=booking&id=' . $id);
    $check($admin->status === 200 && str_contains($detail, $first['uid']) && str_contains($detail, 'bookings.reschedule')
        && str_contains($detail, 'name="start"'), 'Booking detail displays its stable calendar identity and reschedule form');
    $token = $admin->token($detail);
    $admin->request('/administrator/index.php?option=com_appointments', [
        'task' => 'bookings.reschedule', 'id' => $id, 'start' => $day . 'T14:00', $token => 1,
    ]);
    $moved = $fixture->row($id);
    $check($admin->status === 200 && $moved['uid'] === $first['uid'] && (int) $moved['sequence'] === 1
        && $moved['start_utc'] === $day . ' 14:00:00' && (int) $moved['state'] === 0,
        'Administrator reschedule preserves UID and pending state, raises sequence and moves in place');
    $detail = $admin->request('/administrator/index.php?option=com_appointments&view=booking&id=' . $id);
    $html = $admin->request('/administrator/index.php?option=com_appointments', [
        'task' => 'bookings.reschedule', 'id' => $id, 'start' => $day . 'T11:00', $admin->token($detail) => 1,
    ]);
    $unchanged = $fixture->row($id);
    $check($admin->status === 200 && str_contains($html, 'unavailable or was just taken')
        && $unchanged['start_utc'] === $moved['start_utc'] && $unchanged['uid'] === $moved['uid']
        && $unchanged['sequence'] === $moved['sequence'], 'Occupied administrator reschedule is a friendly refusal with no calendar revision');
    $admin->request('/administrator/index.php?option=com_appointments', [
        'task' => 'bookings.reschedule', 'id' => $id, 'start' => $day . 'T15:00',
    ]);
    $check($admin->status === 403 && $fixture->row($id)['start_utc'] === $day . ' 14:00:00', 'Tokenless administrator reschedule changes nothing');
    $detail = $admin->request('/administrator/index.php?option=com_appointments&view=booking&id=' . $id);
    $admin->request('/administrator/index.php?option=com_appointments', [
        'task' => 'bookings.approve', 'cid' => [$id], $admin->token($detail) => 1,
    ]);
    $check((int) $fixture->row($id)['state'] === 1, 'Detail action approves a pending booking through the same locked lifecycle');
    $dashboard = $admin->request('/administrator/index.php?option=com_appointments&view=dashboard');
    $check($admin->status === 200 && str_contains($dashboard, 'Upcoming active appointments')
        && str_contains($dashboard, 'Bookings by authorised event type'), 'Dashboard renders time-aware and per-event statistics');
    $document = new DOMDocument();
    @$document->loadHTML($dashboard);
    $check((new DOMXPath($document))->query('//link[contains(@href,"/com_appointments/css/admin.css")]')->length === 1,
        'Administrator navigation loads its local responsive styles outside event-type forms too');
    $styles = $admin->request('/media/com_appointments/css/admin.css');
    $check((new DOMXPath($document))->query('//section[contains(concat(" ",normalize-space(@class)," ")," com-appointments-close ")]')->length === 1
        && str_contains($styles, '.com-appointments-close-queue')
        && preg_match('~\.com-appointments-close-queue\s*\{[^}]*table-layout:\s*fixed~', $styles) === 1
        && preg_match('~\.com-appointments-close\s+code\s*\{[^}]*overflow-wrap:\s*anywhere~', $styles) === 1
        && preg_match('~@media\s*\(max-width:\s*767\.98px\)[\s\S]*?\.com-appointments-close-queue\s+td\s*\{[^}]*display:\s*block~', $styles) === 1,
        'The installed Close queue has scoped wrapping and a stacked mobile layout without hiding recovery fields');
    $check($admin->status === 200
        && preg_match('~#calendar-form\s+\.switcher\s*\{[^}]*max-inline-size:\s*100%~', $styles) === 1,
        'The installed stylesheet bounds native calendar switchers to their settings column without clipping');
    $check(preg_match('~#appointments-help\s*>\s*section\[id\]\s*\{[^}]*scroll-margin-block-start:\s*8rem~', $styles) === 1,
        'The installed stylesheet reserves native sticky-toolbar clearance for every Help topic fragment');
    $check(preg_match('~html:has\(\#appointments-help\)[^{]*\{[^}]*scroll-behavior:\s*auto\s*;~', $styles) === 1,
        'The installed stylesheet keeps native Help navigation from moving targets during pointer activation');
    $componentParams = $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_assoc()['params'];
    try {
        foreach ([0, 1] as $enabled) {
            $params = json_decode($componentParams, true, 512, JSON_THROW_ON_ERROR);
            $params['teamcal_enabled'] = $enabled;
            $encoded = $db->real_escape_string(json_encode($params, JSON_THROW_ON_ERROR));
            $db->query("UPDATE {$prefix}extensions SET params='{$encoded}' WHERE element='com_appointments' AND type='component'");
            $keyRows = (int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_user_keys")->fetch_row()[0];
            $help = $admin->request('/administrator/index.php?option=com_appointments&view=help');
            $document = new DOMDocument();
            @$document->loadHTML($help);
            $helpXpath = new DOMXPath($document);
            $check($admin->status === 200 && $helpXpath->query('//div[@id="appointments-help"]//section')->length === 21
                && $helpXpath->query('//a[@id="toolbar-back"]')->length === 1,
                'Central help has all generic topics and a real overview return, enabled=' . $enabled);
            // Owner decision 18.11.2026: the existing permission model stays; the help explains it.
            $check($helpXpath->query('//section[@id="help-permissions"]//h2[normalize-space()="Permissions"]')->length === 1
                && $helpXpath->query('//table[@id="help-permissions-table"]/tbody/tr')->length === 8
                && $helpXpath->query('//section[@id="help-permissions"]//ol/li')->length === 6
                && str_contains($help, 'there is no separate reading permission in the administrator')
                && str_contains($help, 'Administrator Login')
                && $helpXpath->query('//section[@id="help-module"]//h2[normalize-space()="Dashboard module"]')->length === 1,
                'Central help explains every permission, how another account gets access, and the dashboard module, enabled=' . $enabled);
            $topicLinks = $helpXpath->query('//div[@id="appointments-help"]/nav/a[starts-with(@href,"#help-")]');
            $topicTargetsValid = $topicLinks->length === 21;
            foreach ($topicLinks as $topicLink) {
                $target = substr($topicLink->getAttribute('href'), 1);
                $topicTargetsValid = $topicTargetsValid && preg_match('/^help-[a-z]+$/D', $target) === 1
                    && $helpXpath->query('//div[@id="appointments-help"]/section[@id="' . $target . '"]')->length === 1;
            }
            $check($topicTargetsValid
                && $helpXpath->query('//link[contains(@href,"/com_appointments/css/admin.css")]')->length === 1,
                'All twenty-one native Help fragments target sections with the installed scroll-clearance stylesheet, enabled=' . $enabled);
            $check($helpXpath->query('//section[@id="help-plugins"]//h2[normalize-space()="Bundled plugins"]')->length === 1
                && $helpXpath->query('//section[@id="help-plugins"]//h3')->length === 6
                && $helpXpath->query('//section[@id="help-plugins"]//h3[normalize-space()="System - Appointments origin of bookings"]')->length === 1
                && $helpXpath->query('//table[@id="help-tasks-table"]/tbody/tr')->length === 7
                && $helpXpath->query('//section[@id="help-bookings"]')->length === 1
                && $helpXpath->query('//section[@id="help-close"]')->length === 1
                && $helpXpath->query('//section[@id="help-captcha"]//h2[normalize-space()="Spam protection (Captcha)"]')->length === 1
                && $helpXpath->query('//section[@id="help-serverkey"]//h2')->length === 1
                && $helpXpath->query('//section[@id="help-prefill"]//h2[normalize-space()="Prefill link"]')->length === 1
                && str_contains($help, 'CalDAV address') && str_contains($help, 'Uncertain creation: reconcile before continuing'),
                'Central help explains bookings, the Close transfer, the prefill link, all seven task routines and the six bundled plugins, enabled=' . $enabled);
            if ($enabled === 0) {
                // The toolbar Help button opens the page with tmpl=component in a popup: no links that leave the page.
                $popup = $admin->request('/administrator/index.php?option=com_appointments&view=help&tmpl=component');
                $popupDocument = new DOMDocument();
                @$popupDocument->loadHTML($popup);
                $popupXpath = new DOMXPath($popupDocument);
                $check($admin->status === 200 && $popupXpath->query('//div[@id="appointments-help"]/section[@id="help-plugins"]')->length === 1
                    && $popupXpath->query('//div[@id="appointments-help"]/nav/a[starts-with(@href,"#help-")]')->length === 21
                    && $popupXpath->query('//div[@id="appointments-help"]/nav/a[not(starts-with(@href,"#"))]')->length === 0,
                    'The Help popup keeps the topic navigation and hides the Overview and Options buttons');
            }
            $check(str_contains($help, 'id="help-removal"') && str_contains($help, 'PROPFIND and REPORT')
                && str_contains($help, 'main Outlook calendar'),
                'Central help explains removing devices and why Outlook with the main calendar uses «Block only», enabled=' . $enabled);
            $overviewButton = $helpXpath->query('//div[@id="appointments-help"]/nav/a[contains(@class,"btn-primary")]')->item(0);
            $check($overviewButton !== null && trim($overviewButton->textContent) === 'Overview',
                'Help overview button uses the runtime language catalogue, enabled=' . $enabled);
            $check(str_contains($help, 'THISANDFUTURE') && str_contains($help, 'does not mean unlimited retention')
                && str_contains($help, 'fixed 12-month period') && !str_contains($help, 'COM_APPOINTMENTS_HELP_'),
                'Central help renders the separate translated retention contracts, enabled=' . $enabled);
            $check($helpXpath->query('//section[@id="help-retention"]//h2[normalize-space()="Retention and deletion"]')->length === 1
                && $helpXpath->query('//table[@id="help-retention-table"]/tbody/tr')->length === 12
                && str_contains($help, 'Campaign statistics')
                && str_contains($help, 'never deletes entries of your own') && str_contains($help, 'does not cancel the appointment')
                && str_contains($help, 'Block only') && str_contains($help, 'catch up on the deletions at once')
                && str_contains($help, 'Remove only the address') && str_contains($help, 'view=privacyreview')
                && str_contains($help, 'the booking retention waits until the booking has reached Close'),
                'Central help states the retention and deletion rules with the overview table, enabled=' . $enabled);
            $check((int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_user_keys")->fetch_row()[0] === $keyRows,
                'Reading central help never initialises personal keys, enabled=' . $enabled);
            $calendars = $admin->request('/administrator/index.php?option=com_appointments&view=calendars');
            $document = new DOMDocument();
            @$document->loadHTML($calendars);
            $xpath = new DOMXPath($document);
            $back = $xpath->query('//a[@id="toolbar-dashboard"]')->item(0);
            $check($xpath->query('//a[@id="toolbar-invitations"]')->length === 1
                && $xpath->query('//a[@id="toolbar-devices"]')->length === 1
                && $xpath->query('//a[@id="toolbar-teamlog"]')->length === 1,
                'Calendar hub retains authorised branch links, enabled=' . $enabled);
            $check($admin->status === 200 && $back !== null,
                'Calendar list has an overview toolbar link when internet calendars are ' . ($enabled ? 'enabled' : 'disabled'));
            if ($back !== null) {
                $link = html_entity_decode($back->getAttribute('href'));
                $overview = $admin->request(str_starts_with($link, '/') ? $link : '/administrator/' . $link);
                $check($admin->status === 200 && str_contains($overview, 'com-appointments-dashboard'),
                    'Calendar overview link reaches the existing navigation');
            }
            foreach (['view=invitations', 'view=invitations&layout=revoke', 'view=calendar', 'view=devices', 'view=teamlog'] as $query) {
                if ($enabled && $query === 'view=calendar') {
                    continue;
                }
                $html = $admin->request('/administrator/index.php?option=com_appointments&' . $query);
                $return = $query === 'view=calendar' ? 'id="toolbar-cancel"' : 'id="toolbar-calendars"';
                $check($admin->status === 200 && str_contains($html, $return),
                    'Calendar child view keeps its return toolbar: ' . $query . ', enabled=' . $enabled);
                if ($query === 'view=calendar') {
                    $check(str_contains($html, 'id="calendar-form" class="form-validate"'),
                        'The disabled calendar Close button can find its form through Joomla core');
                    $admin->request('/administrator/index.php?option=com_appointments', [
                        'task' => 'calendars.cancel', $admin->token($html) => 1,
                    ]);
                    $check($admin->status === 200, 'A disabled calendar editor closes through its token-protected cancel task');
                }
            }
        }
    } finally {
        $encoded = $db->real_escape_string($componentParams);
        $db->query("UPDATE {$prefix}extensions SET params='{$encoded}' WHERE element='com_appointments' AND type='component'");
    }
    $options = $admin->request('/administrator/index.php?option=com_config&view=component&component=com_appointments');
    $check(str_contains($dashboard, 'view=help') && str_contains($options, 'view=help')
        && (int) $db->query("SELECT COUNT(*) FROM {$prefix}menu WHERE client_id=1 AND link='index.php?option=com_appointments&view=help'")->fetch_row()[0] === 1,
        'Dashboard, native component options and installed administrator menu expose central help');
    $check($admin->status === 200 && preg_match('/>\\s*General\\s*</', $options) === 1
        && !str_contains($options, 'COM_CONFIG_basic_FIELDSET_LABEL'),
        'Component options resolve the first fieldset label');
    $system = $admin->request('/administrator/index.php?option=com_appointments&view=system');
    $config = new JConfig();
    $check($admin->status === 200 && str_contains($system, 'Oldest accountability audit record')
        && str_contains($system, 'Latest enabled retention task') && !str_contains($system, $config->secret),
        'System checks report task/audit health without exposing signing credentials');

    // Without a valid public site URL or live_site the component sends no mail and takes no booking (fail closed).
    $siteUrlRow = static fn (string $html, string $status): bool => preg_match('#Public site URL for e-mail links</th>\s*<td class="text-'
        . ($status === 'ok' ? 'success">OK' : 'danger fw-bold">Error') . '#', $html) === 1;
    $withSiteUrl = static function (string $url) use ($db, $prefix, $componentParams): void {
        $params = json_decode($componentParams, true) ?: [];
        $params['public_site_url'] = $url;
        $encoded = $db->real_escape_string(json_encode($params));
        $db->query("UPDATE {$prefix}extensions SET params='{$encoded}' WHERE element='com_appointments' AND type='component'");
    };
    try {
        if (trim((string) ($config->live_site ?? '')) === '') {
            $withSiteUrl('');
            $system = $admin->request('/administrator/index.php?option=com_appointments&view=system');
            $check($admin->status === 200 && $siteUrlRow($system, 'attention') && str_contains($system, 'Not set')
                && str_contains($system, 'Host header'),
                'Without a public site URL and live_site, the system checks report an error naming the public site URL');
        }
        if (trim((string) ($config->live_site ?? '')) === '') {
            $dashboard = $admin->request('/administrator/index.php?option=com_appointments');
            $check($admin->status === 200 && str_contains($dashboard, 'id="appointments-site-url-missing"') && str_contains($dashboard, 'alert-danger'),
                'Without a public site URL the dashboard shows an error that no mails are sent and no bookings taken');
        }
        $withSiteUrl('https://www.example.test/site');
        $dashboard = $admin->request('/administrator/index.php?option=com_appointments');
        $check($admin->status === 200 && !str_contains($dashboard, 'id="appointments-site-url-missing"'),
            'With a valid public site URL the dashboard shows no error');
        $system = $admin->request('/administrator/index.php?option=com_appointments&view=system');
        $check($admin->status === 200 && $siteUrlRow($system, 'ok') && str_contains($system, 'https://www.example.test/site'),
            'A configured public site URL satisfies the system check and is shown');
        // The same values that NotificationService::linkBase() refuses: a query, an upper-case scheme,
        // surrounding spaces, and an option of spaces only (which mail links use instead of live_site).
        foreach (['https://www.example.test/?x=1', 'HTTPS://www.example.test', ' https://www.example.test ', '   '] as $refused) {
            $withSiteUrl($refused);
            $system = $admin->request('/administrator/index.php?option=com_appointments&view=system');
            $check($admin->status === 200 && $siteUrlRow($system, 'attention'),
                'A public site URL that mail links refuse is an error: ' . json_encode($refused));
        }
    } finally {
        $encoded = $db->real_escape_string($componentParams);
        $db->query("UPDATE {$prefix}extensions SET params='{$encoded}' WHERE element='com_appointments' AND type='component'");
    }

    $parent = $db->query("SELECT rgt FROM {$prefix}usergroups WHERE id=6")->fetch_assoc();
    $right = (int) $parent['rgt'];
    $db->begin_transaction();
    try {
        $db->query("UPDATE {$prefix}usergroups SET rgt=rgt+2 WHERE rgt>={$right}");
        $db->query("UPDATE {$prefix}usergroups SET lft=lft+2 WHERE lft>{$right}");
        $db->query("INSERT INTO {$prefix}usergroups (parent_id,lft,rgt,title) VALUES (6,{$right}," . ($right + 1) . ",'{$tag}')");
        $groupId = (int) $db->insert_id;
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    $password = 'Fixture-' . bin2hex(random_bytes(12));
    $hash = $db->real_escape_string(password_hash($password, PASSWORD_BCRYPT));
    $db->query("INSERT INTO {$prefix}users (name,username,email,password,block,sendEmail,registerDate,params) VALUES ('{$tag}','{$tag}','{$tag}@example.test','{$hash}',0,0,UTC_TIMESTAMP(),'{}')");
    $userId = (int) $db->insert_id;
    $db->query("INSERT INTO {$prefix}user_usergroup_map (user_id,group_id) VALUES ({$userId},{$groupId})");
    $rules = json_decode($componentRules, true, 512, JSON_THROW_ON_ERROR);
    $rules['core.manage'][(string) $groupId] = 1;
    $rules['core.options'][(string) $groupId] = 0;
    $rules['core.admin'][(string) $groupId] = 0;
    $db->query("UPDATE {$prefix}assets SET rules='" . $db->real_escape_string(json_encode($rules, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR)) . "' WHERE name='com_appointments'");
    foreach ([$eventA => 1, $eventB => 0] as $event => $edit) {
        $rules = $db->real_escape_string(json_encode([
            'core.edit' => [(string) $groupId => $edit], 'core.edit.state' => [(string) $groupId => 0],
            'core.delete' => [(string) $groupId => 0],
        ], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR));
        $db->query("UPDATE {$prefix}assets SET rules='{$rules}' WHERE name='com_appointments.eventtype.{$event}'");
    }
    $restricted = new AppointmentsHttp(appointments_test_base_url(), 'administration-restricted');
    $oldUsername = getenv('JOOMLA_ADMIN_USERNAME');
    $oldPassword = getenv('JOOMLA_ADMIN_PASSWORD');
    try {
        putenv('JOOMLA_ADMIN_USERNAME=' . $tag);
        putenv('JOOMLA_ADMIN_PASSWORD=' . $password);
        $restricted->login();
    } finally {
        putenv($oldUsername === false ? 'JOOMLA_ADMIN_USERNAME' : 'JOOMLA_ADMIN_USERNAME=' . $oldUsername);
        putenv($oldPassword === false ? 'JOOMLA_ADMIN_PASSWORD' : 'JOOMLA_ADMIN_PASSWORD=' . $oldPassword);
    }
    $closeParams = $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_assoc()['params'];
    try {
        $disabledClose = array_replace(json_decode($closeParams, true, 512, JSON_THROW_ON_ERROR), [
            'close_enabled' => 0, 'close_profiles' => [],
        ]);
        $db->query("UPDATE {$prefix}extensions SET params='"
            . $db->real_escape_string(json_encode($disabledClose, JSON_THROW_ON_ERROR))
            . "' WHERE element='com_appointments' AND type='component'");
        $closeDashboard = '/administrator/index.php?option=com_appointments&view=dashboard';
        $closeHtml = $admin->request($closeDashboard);
        $check($admin->status === 200 && str_contains($closeHtml, 'Transfer disabled: no CRM calls.')
            && str_contains($closeHtml, 'Close configuration is incomplete or invalid.')
            && str_contains($closeHtml, 'task=close.retry'),
            'Administrator sees disabled Close status, configuration warning and safe retry form');
        $adminToken = $admin->token($closeHtml);
        $restrictedHtml = $restricted->request($closeDashboard);
        $check($restricted->status === 200 && !str_contains($restrictedHtml, 'task=close.retry')
            && !str_contains($restrictedHtml, 'task=close.reconcile')
            && !str_contains($restrictedHtml, 'Close booking transfer'),
            'Event editor with component access but no core.admin sees no Close controls');
        $restrictedToken = $restricted->token($listing($restricted));
        foreach (['retry', 'reconcile'] as $action) {
            $endpoint = '/administrator/index.php?option=com_appointments&task=close.' . $action;
            $admin->request($endpoint . '&' . $adminToken . '=1');
            $check($admin->status === 403, 'Close ' . $action . ' rejects GET even with a valid token');
            $admin->request($endpoint, ['booking_id' => 0, 'remote_id' => 'acti_fixture']);
            $check($admin->status === 403, 'Close ' . $action . ' rejects a tokenless POST');
            $admin->request($endpoint, [$adminToken => 'invalid', 'booking_id' => 0]);
            $check($admin->status === 403, 'Close ' . $action . ' rejects an invalid POST token');
            $admin->request($endpoint . '&' . $adminToken . '=1', ['booking_id' => 0]);
            $check($admin->status === 403, 'Close ' . $action . ' does not accept a query token for POST');
            $restricted->request($endpoint, [$restrictedToken => 1, 'booking_id' => 0, 'remote_id' => 'acti_fixture']);
            $check($restricted->status === 403, 'Close ' . $action . ' rejects a valid-token event editor without core.admin');
        }
        $retryHtml = $admin->request('/administrator/index.php?option=com_appointments&task=close.retry', [$adminToken => 1]);
        $check($admin->status === 200 && str_contains($retryHtml, 'Delivery pass finished.')
            && str_contains($retryHtml, 'Transfer disabled: no CRM calls.'),
            'Authorised token-protected retry returns to the dashboard without enabling delivery');
        $invalidReconcile = $admin->request('/administrator/index.php?option=com_appointments&task=close.reconcile', [
            $adminToken => 1, 'booking_id' => 0, 'remote_id' => 'acti_fixture',
        ]);
        $check($admin->status === 200 && str_contains($invalidReconcile, 'Close delivery could not run.'),
            'Authorised reconciliation rejects an invalid booking locally with a visible error');
    } finally {
        $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($closeParams)
            . "' WHERE element='com_appointments' AND type='component'");
    }
    // Joomla ignores the top-level limit once list options are supplied.
    $scopeFilters = ['filter_search' => $tag, 'limit' => 100, 'limitstart' => 0,
        'list' => ['limit' => 100, 'fullordering' => 'b.start_utc ASC']];
    $expectedIds = [(int) $first['id'], (int) $second['id']];
    sort($expectedIds);
    $deniedId = (int) $third['id'];
    $adminIds = $listIds($listing($admin, $scopeFilters));
    sort($adminIds);
    $allFixtureIds = [...$expectedIds, $deniedId];
    sort($allFixtureIds);
    $check($admin->status === 200 && $adminIds === $allFixtureIds,
        'The scoped administrator control renders all three booking fixture rows');
    $html = $listing($restricted, $scopeFilters);
    $restrictedIds = $listIds($html);
    sort($restrictedIds);
    $check($restricted->status === 200 && $restrictedIds === $expectedIds,
        'Per-event editor sees only permitted booking contacts');
    // Audit 18.11.2026, B3: buttons whose task this account may not run ended in an error page. The
    // editor has «Edit» but neither «Edit State» nor «Delete»: no approve, cancel or erase button.
    $toolbarIds = static function (string $html): array {
        preg_match_all('/id="toolbar-([a-z]+)"/', $html, $matches);

        return array_values(array_unique($matches[1]));
    };
    $restrictedButtons = $toolbarIds($html);
    $adminButtons = $toolbarIds($listing($admin, $scopeFilters));
    $check(!array_intersect(['approve', 'cancel', 'delete'], $restrictedButtons) && in_array('retry', $restrictedButtons, true)
        && in_array('export', $restrictedButtons, true) && !array_diff(['approve', 'cancel', 'delete', 'retry', 'export'], $adminButtons),
        'The bookings toolbar shows approve, cancel and erase only with the permission: ' . json_encode([$restrictedButtons, $adminButtons]));
    // The dashboard module follows the bookings list: the editor sees the allowed event type's next
    // appointments and nothing of the denied one; the Super User sees both.
    $restrictedHome = $restricted->request('/administrator/index.php');
    $adminHome = $admin->request('/administrator/index.php');
    $check($restricted->status === 200 && str_contains($restrictedHome, 'mod-appointments-list')
        && str_contains($restrictedHome, $tag . '-allowed') && !str_contains($restrictedHome, $tag . '-denied'),
        'The dashboard module shows the editor only the appointments of the event types the editor may edit');
    $check($admin->status === 200 && str_contains($adminHome, $tag . '-allowed') && str_contains($adminHome, $tag . '-denied')
        && str_contains($adminHome, 'option=com_appointments&amp;view=bookings'),
        'The dashboard module shows a Super User every next appointment with a link into the bookings list');
    $pagedIds = [];
    $pagesOk = true;
    foreach ([0, 1] as $start) {
        $pageIds = $listIds($listing($restricted, array_replace($scopeFilters, [
            'limit' => 1, 'limitstart' => $start, 'list' => ['limit' => 1, 'fullordering' => 'b.start_utc ASC'],
        ])));
        $pagesOk = $pagesOk && $restricted->status === 200 && count($pageIds) === 1
            && !in_array($deniedId, $pageIds, true);
        $pagedIds = [...$pagedIds, ...$pageIds];
    }
    sort($pagedIds);
    $check($pagesOk && $pagedIds === $expectedIds,
        'Per-event booking permissions hold across single-row pages');
    $deniedPageIds = $listIds($listing($restricted, array_replace($scopeFilters, ['filter_eventtype_id' => $eventB])));
    $check($restricted->status === 200 && $deniedPageIds === [],
        'An explicit denied-event booking filter cannot widen the editor scope');
    $calendarHub = $restricted->request('/administrator/index.php?option=com_appointments&view=calendars');
    $check($restricted->status === 200 && !str_contains($calendarHub, 'id="toolbar-devices"')
        && !str_contains($calendarHub, 'id="toolbar-teamlog"') && !str_contains($calendarHub, 'id="toolbar-invitations"'),
        'Calendar navigation does not advertise administrator-only branch pages to an event editor');
    foreach (['devices', 'teamlog', 'invitations'] as $view) {
        $restricted->request('/administrator/index.php?option=com_appointments&view=' . $view);
        $check($restricted->status === 403, 'Direct calendar branch access retains its permission boundary: ' . $view);
    }
    $csv = $export($restricted, $scopeFilters);
    $exportedIds = $csvIds($csv);
    sort($exportedIds);
    $check($restricted->status === 200
        && strtolower(trim(explode(';', $restricted->contentType, 2)[0])) === 'text/csv'
        && $exportedIds === $expectedIds,
        'CSV cannot widen the editor scope');
    $dashboard = $restricted->request('/administrator/index.php?option=com_appointments&view=dashboard');
    $deniedTitle = $db->query("SELECT title FROM {$prefix}appointments_eventtypes WHERE id={$eventB}")->fetch_assoc()['title'];
    $check($restricted->status === 200 && !str_contains($dashboard, $deniedTitle), 'Dashboard statistics exclude denied event types');
    $allowedTitle = $db->query("SELECT title FROM {$prefix}appointments_eventtypes WHERE id={$eventA}")->fetch_assoc()['title'];
    foreach (['eventtypes' => [$allowedTitle, $deniedTitle], 'fields' => [$tag . '-allowed-field', $tag . '-denied-field'],
        'templates' => [$tag . '-allowed-template', $tag . '-denied-template']] as $view => [$allowed, $denied]) {
        $html = $restricted->request('/administrator/index.php?' . http_build_query([
            'option' => 'com_appointments', 'view' => $view, 'limit' => 100, 'limitstart' => 0,
            'filter_eventtype_id' => -1, 'filter_search' => $tag, 'list' => ['limit' => 100],
        ]));
        $rowIds = $listIds($html);
        $check($restricted->status === 200 && str_contains($html, $allowed) && !str_contains($html, $denied)
            && ($view !== 'eventtypes' || $rowIds === [$eventA])
            && ($view !== 'templates' || !str_contains($html, $tag . '-sitewide-template')),
            'Administrator list hides denied event metadata and site-wide template content: ' . $view);
    }
    foreach (['field', 'template'] as $view) {
        $html = $restricted->request('/administrator/index.php?option=com_appointments&task=' . $view . '.add');
        $check($restricted->status === 200 && str_contains($html, $allowedTitle) && !str_contains($html, $deniedTitle),
            'Event selector exposes only authorised titles: ' . $view);
    }
    // The Close API key of an event type: only core.admin sets or deletes it, even for an editor of that event type.
    $closeKeyTable = "{$prefix}appointments_close_credentials";
    $placeholder = 'v1:' . base64_encode(random_bytes(80));
    $db->query("INSERT INTO {$closeKeyTable} (eventtype_id,secret,modified_utc,modified_by) VALUES ({$eventA},'{$placeholder}',UTC_TIMESTAMP(),0)");
    $editForm = $restricted->request('/administrator/index.php?option=com_appointments&task=eventtype.edit&id=' . $eventA);
    $check($restricted->status === 200 && str_contains($editForm, 'name="jform[title]"') && !str_contains($editForm, 'close_api_secret'),
        'An event editor without core.admin does not see the Close API key field');
    $restricted->request('/administrator/index.php?option=com_appointments&task=eventtype.cancel&id=' . $eventA, [$restricted->token($editForm) => 1]);
    $eventRow = $db->query("SELECT * FROM {$prefix}appointments_eventtypes WHERE id={$eventA}")->fetch_assoc();
    $eventRow['conference_params'] = [];
    foreach ([['close_api_secret' => 'api_SyntheticEditorKey0123456789.DummyOnlyEdit'], ['close_api_secret_delete' => 1]] as $attempt) {
        $html = $restricted->submit('eventtype', $eventRow + $attempt);
        $storedKey = $db->query("SELECT secret FROM {$closeKeyTable} WHERE eventtype_id={$eventA}")->fetch_assoc()['secret'] ?? null;
        $check($restricted->status === 200 && $storedKey === $placeholder
            && str_contains($html, 'Only component administrators can set or delete the Close API key.')
            && !str_contains($html, 'DummyOnly'),
            'An event editor without core.admin can neither set nor delete the Close API key: ' . array_key_first($attempt));
    }
    $db->query("DELETE FROM {$closeKeyTable} WHERE eventtype_id={$eventA}");
    $denyAll =$db->real_escape_string(json_encode(['core.edit' => [(string) $groupId => 0]], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR));
    $db->query("UPDATE {$prefix}assets SET rules='{$denyAll}' WHERE name='com_appointments.eventtype.{$eventA}'");
    foreach (['eventtypes', 'fields', 'templates'] as $view) {
        $html = $restricted->request('/administrator/index.php?' . http_build_query([
            'option' => 'com_appointments', 'view' => $view, 'limit' => 100, 'limitstart' => 0,
            'filter_eventtype_id' => -1, 'filter_search' => $tag, 'list' => ['limit' => 100],
        ]));
        $check($restricted->status === 200 && !str_contains($html, $allowedTitle) && !str_contains($html, $deniedTitle)
            && !str_contains($html, $tag . '-allowed-field') && !str_contains($html, $tag . '-allowed-template')
            && !str_contains($html, $tag . '-sitewide-template'), 'An empty event ACL scope returns no list rows: ' . $view);
    }
    $restrictedHome = $restricted->request('/administrator/index.php');
    $check($restricted->status === 200 && !str_contains($restrictedHome, 'mod-appointments') && !str_contains($restrictedHome, 'Next appointments'),
        'Without the permission for the bookings list the dashboard module shows nothing, not even its title');
    $restricted->request('/administrator/index.php?option=com_appointments&view=booking&id=' . (int) $third['id']);
    $check($restricted->status === 403, 'Direct booking details require the event permission');
    $token = $restricted->token($listing($restricted));
    $restricted->request('/administrator/index.php?option=com_appointments', [
        'task' => 'bookings.reschedule', 'id' => $third['id'], 'start' => $day . 'T15:00', $token => 1,
    ]);
    $check($restricted->status === 403 && $fixture->row((int) $third['id'])['start_utc'] === $third['start_utc'],
        'Direct administrator reschedule cannot bypass event permission');
    $restricted->request('/administrator/index.php?option=com_appointments&task=feeds.export&id=' . (int) $third['id']);
    $check($restricted->status === 403, 'Single-booking ICS export also enforces event permission');
    $restricted->request('/administrator/index.php?option=com_appointments&view=system');
    $check($restricted->status === 403, 'System configuration diagnostics require options permission');

    $before = $fixture->row($id);
    $eventRow = $db->query("SELECT * FROM {$prefix}appointments_eventtypes WHERE id={$eventA}")->fetch_assoc();
    $eventRow['host_user_id'] = $userId;
    $eventRow['conference_params'] = [];
    $html = $admin->submit('eventtype', $eventRow);
    $host = (int) $db->query("SELECT host_user_id FROM {$prefix}appointments_eventtypes WHERE id={$eventA}")->fetch_assoc()['host_user_id'];
    $check($admin->status === 200 && str_contains($html, 'host cannot be changed')
        && $host === $fixture->host && $fixture->row($id) === $before,
        'Host reassignment with retained bookings is explicitly refused without changing ownership or calendar data');
    $emptyEvent = $fixture->event();
    $events[] = $emptyEvent;
    $eventRow = $db->query("SELECT * FROM {$prefix}appointments_eventtypes WHERE id={$emptyEvent}")->fetch_assoc();
    $eventRow['host_user_id'] = $userId;
    $eventRow['conference_params'] = [];
    $admin->submit('eventtype', $eventRow);
    $host = (int) $db->query("SELECT host_user_id FROM {$prefix}appointments_eventtypes WHERE id={$emptyEvent}")->fetch_assoc()['host_user_id'];
    $check($admin->status === 200 && $host === $userId, 'An event type without bookings may still be assigned to another valid host');
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    $db->query("UPDATE {$prefix}assets SET rules='" . $db->real_escape_string($componentRules) . "' WHERE name='com_appointments'");
    foreach ($templateIds as $templateId) {
        $db->query("DELETE FROM {$prefix}appointments_templates WHERE id={$templateId}");
    }
    foreach ($events as $event) {
        $db->query("DELETE FROM {$prefix}appointments_fields WHERE eventtype_id={$event}");
        $db->query("DELETE FROM {$prefix}appointments_close_credentials WHERE eventtype_id={$event}");
    }
    foreach ($events as $event) {
        $row = $db->query("SELECT id FROM {$prefix}assets WHERE name='com_appointments.eventtype.{$event}'")->fetch_assoc();
        if ($row) {
            $asset = new \Joomla\CMS\Table\Asset($joomlaDb);
            if (!$asset->delete((int) $row['id'])) {
                echo "FAIL Permission asset cleanup failed.\n";
                $failed++;
            }
        }
    }
    if ($userId) {
        $db->query("DELETE FROM {$prefix}session WHERE userid={$userId}");
        $db->query("DELETE FROM {$prefix}user_usergroup_map WHERE user_id={$userId}");
        $db->query("DELETE FROM {$prefix}users WHERE id={$userId}");
    }
    if ($groupId) {
        $row = $db->query("SELECT rgt FROM {$prefix}usergroups WHERE id={$groupId}")->fetch_assoc();
        $right = (int) $row['rgt'];
        $db->query("DELETE FROM {$prefix}usergroups WHERE id={$groupId}");
        $db->query("UPDATE {$prefix}usergroups SET lft=lft-2 WHERE lft>{$right}");
        $db->query("UPDATE {$prefix}usergroups SET rgt=rgt-2 WHERE rgt>{$right}");
    }
    $fixture->cleanup();
}
exit($failed ? 1 : 0);
