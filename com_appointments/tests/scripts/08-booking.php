<?php

require __DIR__ . '/appointments-http.php';
require __DIR__ . '/appointments-mail.php';
require '/var/www/html/configuration.php';
require __DIR__ . '/appointments-bookingdata.php';
$config = new JConfig();
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$prefix = $config->dbprefix;
$tag = 'suite-booking-' . bin2hex(random_bytes(6));
$scheduleIds = [];
$eventIds = [];
$componentParams = null;
$originalParams = null;
$setParams = static function (array $changes) use ($db, $prefix, &$originalParams): void {
    $params = array_replace(json_decode((string) $originalParams, true) ?: [], $changes);
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string(json_encode($params)) . "' WHERE element='com_appointments' AND type='component'");
};
$privacyMenu = null;
$failures = 0;
$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $failures += $condition ? 0 : 1;
};
$utc = new DateTimeZone('UTC');
$day = (new DateTimeImmutable('now', $utc))->modify('+2 days')->format('Y-m-d');
$slot = $day . ' 10:00:00';
$admin = new AppointmentsHttp('http://localhost', 'booking-admin');

$prepare = static function (int $event, string $start) use ($check): array {
    $client = new AppointmentsHttp('http://localhost', 'booking-guest');
    $html = $client->request(appointments_page($event, '&timezone=UTC&start=' . urlencode($start)));
    $check($client->status === 200 && str_contains($html, 'name="booking[start]"'), 'No-JavaScript booking form rendered');
    $document = new DOMDocument();
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $hidden = [];
    foreach ($xpath->query('//input[@type="hidden"]') as $input) {
        $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
    }
    $data = [
        $client->token($html) => 1, 'rendered_at' => $hidden['rendered_at'] ?? '',
        'form_signature' => $hidden['form_signature'] ?? '', 'website' => '', 'consent' => 1,
        'consent_version' => $hidden['consent_version'] ?? '',
        'booking' => ['first_name' => 'Fixture', 'last_name' => 'Invitee', 'email' => 'invitee@example.test', 'timezone' => 'UTC', 'start' => $start],
    ];
    return [$client, '/index.php?option=com_appointments&task=booking.submit&id=' . $event, $data];
};
$dom = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    @$document->loadHTML($html);

    return new DOMXPath($document);
};
// A field error is wired to its control: aria-invalid, aria-describedby and the message next to it.
$fieldError = static function (DOMXPath $xpath, string $control, string $message): bool {
    $input = $xpath->query('//*[@id="' . $control . '"]')->item(0);
    $error = $xpath->query('//*[@id="' . $control . '-error"]')->item(0);

    return $input instanceof DOMElement && $error !== null
        && $input->getAttribute('aria-invalid') === 'true'
        && in_array($control . '-error', preg_split('/\s+/', $input->getAttribute('aria-describedby')), true)
        && trim($error->textContent) === $message;
};
$pageTitle = static fn (string $html): string => preg_match('#<title>(.*?)</title>#s', $html, $m) ? trim(html_entity_decode($m[1])) : '';
$bookings = static fn (int $event): int => (int) $db->query("SELECT COUNT(*) AS n FROM {$prefix}appointments_bookings WHERE eventtype_id={$event}")->fetch_assoc()['n'];

try {
    $originalParams = (string) $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_row()[0];
    // Most checks below cover the privacy checkbox, which only the acknowledge and consent
    // modes render; the default notice mode is checked on its own further down.
    $setParams(['consent_mode' => 'consent']);
    $admin->login();
    $username = $db->real_escape_string(getenv('JOOMLA_ADMIN_USERNAME') ?: 'admin');
    $host = (int) $db->query("SELECT id FROM {$prefix}users WHERE username='{$username}'")->fetch_assoc()['id'];
    $time = (new DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s');
    foreach ([0, 1] as $i) {
        $title = $tag . '-' . $i;
        $db->query("INSERT INTO {$prefix}appointments_schedules (title,timezone,owner_user_id,published,created_utc,modified_utc) VALUES ('{$title}','UTC',{$host},1,'{$time}','{$time}')");
        $schedule = (int) $db->insert_id;
        $scheduleIds[] = $schedule;
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $db->query("INSERT INTO {$prefix}appointments_schedule_rules (schedule_id,weekday,start_time,end_time) VALUES ({$schedule},{$weekday},'09:00:00','17:00:00')");
        }
        $token = bin2hex(random_bytes(32));
        $db->query("INSERT INTO {$prefix}appointments_eventtypes (title,alias,schedule_id,host_user_id,duration_minutes,slot_step_minutes,feed_token,created_utc,modified_utc) VALUES ('{$title}','{$title}',{$schedule},{$host},60,30,'{$token}','{$time}','{$time}')");
        $eventIds[] = (int) $db->insert_id;
    }
    $token = bin2hex(random_bytes(32));
    $db->query("INSERT INTO {$prefix}appointments_hosts (user_id,feed_token,created_utc,modified_utc) VALUES ({$host},'{$token}','{$time}','{$time}') ON DUPLICATE KEY UPDATE user_id=user_id");

    $check($scheduleIds[0] !== $scheduleIds[1], 'Overlap fixture uses two different schedules');
    $first = $prepare($eventIds[0], $slot);
    $second = $prepare($eventIds[0], $slot);
    sleep(2);
    $bodies = AppointmentsHttp::parallel([$first, $second]);
    $successes = count(array_filter($bodies, static fn ($html) => str_contains($html, 'Appointment confirmed')));
    $friendly = count(array_filter($bodies, static fn ($html) => str_contains($html, 'This time was just taken')));
    $count = (int) $db->query("SELECT COUNT(*) AS n FROM {$prefix}appointments_bookings WHERE eventtype_id={$eventIds[0]} AND start_utc='{$slot}' AND state IN(0,1)")->fetch_assoc()['n'];
    $check($successes === 1 && $friendly === 1 && $count === 1, 'Identical concurrent slot: exactly one success and one friendly refreshed form');

    $db->query("DELETE FROM {$prefix}appointments_bookings WHERE eventtype_id IN(" . implode(',', $eventIds) . ')');
    $first = $prepare($eventIds[0], $slot);
    $secondSlot = $day . ' 10:30:00';
    $second = $prepare($eventIds[1], $secondSlot);
    sleep(2);
    $db->begin_transaction();
    $db->query("SELECT user_id FROM {$prefix}appointments_hosts WHERE user_id={$host} FOR UPDATE");
    $started = microtime(true);
    $released = false;
    $bothWaited = false;
    try {
        $bodies = AppointmentsHttp::parallel([$first, $second], static function (int $running) use ($db, &$released, &$bothWaited, $started): void {
            if ($released) {
                return;
            }
            $processes = $db->query('SHOW PROCESSLIST');
            $waiting = 0;
            while ($row = $processes->fetch_assoc()) {
                if ((int) $row['Id'] !== $db->thread_id && str_contains((string) $row['Info'], 'appointments_hosts')) {
                    $waiting++;
                }
            }
            if ($waiting >= 2 || microtime(true) - $started > 12 || !$running) {
                $bothWaited = $waiting >= 2;
                $db->commit();
                $released = true;
            }
        });
    } finally {
        if (!$released) {
            $db->rollback();
        }
    }
    $successes = count(array_filter($bodies, static fn ($html) => str_contains($html, 'Appointment confirmed')));
    $friendly = count(array_filter($bodies, static fn ($html) => str_contains($html, 'This time was just taken')));
    $count = (int) $db->query("SELECT COUNT(*) AS n FROM {$prefix}appointments_bookings WHERE eventtype_id IN(" . implode(',', $eventIds) . ') AND state IN(0,1)')->fetch_assoc()['n'];
    $check($bothWaited, 'Both requests wait on the host row rather than their different schedules');
    $check($successes === 1 && $friendly === 1 && $count === 1, 'Cross-event overlapping concurrent slots: exactly one success and one friendly refreshed form');

    $db->query("DELETE FROM {$prefix}appointments_bookings WHERE eventtype_id IN(" . implode(',', $eventIds) . ')');
    $db->query("UPDATE {$prefix}appointments_eventtypes SET requires_approval=1 WHERE id={$eventIds[0]}");
    $request = $prepare($eventIds[0], $slot);
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $stored = $db->query("SELECT * FROM {$prefix}appointments_bookings WHERE eventtype_id={$eventIds[0]}")->fetch_assoc();
    $booking = appointments_open_booking($stored);
    $check($stored && appointments_is_sealed($stored['invitee_email']) && appointments_is_sealed($stored['invitee_first_name'])
        && appointments_is_sealed($stored['invitee_last_name']) && appointments_is_sealed($stored['invitee_name'])
        && !str_contains(implode('|', array_map('strval', $stored)), 'invitee@example.test'),
        'The personal fields of a booking are stored encrypted, the address appears nowhere in the row');
    $check($booking && (int) $booking['state'] === 0 && str_contains($body, 'held while'), 'Pending request holds its slot');
    $check($booking && $booking['consent_utc'] !== null && $booking['consent_utc'] >= $time
        && $booking['consent_version'] === hash('sha256', "consent\nen-GB\nI agree to the processing of my data for this appointment."),
        'The consent mode stores the consent time and the 64-hex version of mode, language and label');
    $check($booking && $booking['invitee_first_name'] === 'Fixture' && $booking['invitee_last_name'] === 'Invitee'
        && $booking['invitee_name'] === 'Fixture Invitee', 'First and last name are stored separately and the full name stays in invitee_name');
    $check($pageTitle($body) === 'Appointment received', 'The confirmation page sets its own title without a menu item of its own');
    // Step 3: the calendar entry and the reschedule and cancel links of the confirmation mail.
    $confirmation = $dom($body);
    $calendarLink = $confirmation->query('//a[contains(@class, "com-appointments-calendar-add")]')->item(0);
    $calendarHref = $calendarLink instanceof DOMElement ? preg_replace('#^https?://[^/]+#', '', html_entity_decode($calendarLink->getAttribute('href'))) : '';
    $check(str_contains($calendarHref, 'task=booking.ics') && str_contains($calendarHref, 'id=' . (int) ($booking['id'] ?? 0))
        && $confirmation->query('//a[contains(@class, "com-appointments-reschedule")][contains(@href, "action=reschedule")]')->length === 1
        && $confirmation->query('//a[contains(@class, "com-appointments-cancel")][contains(@href, "action=cancel")]')->length === 1,
        'The confirmation offers the calendar entry and the signed reschedule and cancel links');
    $ics = $calendarHref !== '' ? $request[0]->request($calendarHref) : '';
    $check($request[0]->status === 200 && str_starts_with($ics, 'BEGIN:VCALENDAR') && str_contains($ics, 'UID:' . ($booking['uid'] ?? '-')),
        'The .ics download of the confirmation carries the appointment with the UID of its mail attachment');
    $request[0]->request(str_replace('id=' . (int) ($booking['id'] ?? 0), 'id=' . ((int) ($booking['id'] ?? 0) + 1000), $calendarHref));
    $stale = $request[0]->status;
    $check($stale === 404, 'An .ics link of another appointment is refused in the booking session');
    $stranger = new AppointmentsHttp('http://localhost', 'booking-stranger');
    $stranger->request($calendarHref !== '' ? $calendarHref : '/index.php?option=com_appointments&task=booking.ics&id=1');
    $check($stranger->status === 404, 'The .ics download is not available to another browser session');
    $bookingId = (int) ($booking['id'] ?? 0);
    $db->query("UPDATE {$prefix}appointments_bookings SET sequence=sequence+1 WHERE id={$bookingId}");
    $request[0]->request('/index.php?option=com_appointments&view=booking');
    $check($request[0]->status === 404, 'The original confirmation session cannot issue fresh links after a sequence change within the same second');
    $db->query("UPDATE {$prefix}appointments_bookings SET sequence=" . (int) $booking['sequence'] . " WHERE id={$bookingId}");
    // Release test 16.11.: the confirmation page shows its event type (a template override frames the
    // card with it). getItem() drops the personal fields it read to open the row, not the event type.
    $itemScript = sys_get_temp_dir() . '/confirmation-item-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($itemScript, '<?php
        require "/var/www/html/tests/scripts/appointments-joomla.php";
        $session = new \Joomla\CMS\Session\Session(new \Joomla\Session\Storage\RuntimeStorage());
        $session->set("registry", new \Joomla\Registry\Registry());
        $application->setSession($session);
        $application->setUserState("com_appointments.confirmation.id", ' . (int) ($booking['id'] ?? 0) . ');
        $application->setUserState("com_appointments.confirmation.modified_utc", ' . var_export((string) ($booking['modified_utc'] ?? ''), true) . ');
        $application->setUserState("com_appointments.confirmation.sequence", ' . (int) ($booking['sequence'] ?? 0) . ');
        $item = (new \Advans\Component\Appointments\Site\Model\BookingModel(["ignore_request" => true]))->getItem();
        echo "\n@@ITEM@@" . json_encode(["eventtype_id" => (int) ($item->eventtype_id ?? 0),
            "personal" => array_values(array_intersect(array_keys(get_object_vars($item)), ["invitee_name", "invitee_email", "invitee_phone", "guest_emails", "custom_fields"]))]);');
    $itemOutput = [];
    exec('cd /var/www/html && php ' . escapeshellarg($itemScript) . ' 2>&1', $itemOutput);
    unlink($itemScript);
    $itemText = implode("\n", $itemOutput);
    $itemAt = strrpos($itemText, '@@ITEM@@');
    $confirmationItem = $itemAt === false ? [] : (array) json_decode(substr($itemText, $itemAt + 8), true);
    $check(($confirmationItem['eventtype_id'] ?? 0) === $eventIds[0] && ($confirmationItem['personal'] ?? null) === [],
        'The confirmation keeps the event type of the booking and none of its personal fields: ' . ($itemAt === false ? substr($itemText, 0, 300) : json_encode($confirmationItem)));
    $page = $admin->request('/administrator/index.php?option=com_appointments&view=bookings');
    $check($admin->status === 200 && str_contains($page, 'invitee@example.test'), 'Booking visible in administrator list');
    $admin->request('/administrator/index.php?option=com_appointments', ['task' => 'bookings.approve', 'cid' => [$bookingId], $admin->token($page) => 1]);
    $approved = $db->query("SELECT state,sequence,uid,modified_utc FROM {$prefix}appointments_bookings WHERE id={$bookingId}")->fetch_assoc();
    $check($approved && (int) $approved['state'] === 1 && (int) $approved['sequence'] === 1 && $approved['uid'] === $booking['uid'] && $approved['modified_utc'] > $booking['modified_utc'], 'Approval raises sequence and invalidates previous links');
    $page = $admin->request('/administrator/index.php?option=com_appointments&view=bookings');
    $admin->request('/administrator/index.php?option=com_appointments', ['task' => 'bookings.cancel', 'cid' => [$bookingId], $admin->token($page) => 1]);
    $cancelled = $db->query("SELECT state,state_active,sequence FROM {$prefix}appointments_bookings WHERE id={$bookingId}")->fetch_assoc();
    $check($cancelled && (int) $cancelled['state'] === 2 && $cancelled['state_active'] === null && (int) $cancelled['sequence'] === 2, 'Cancellation releases active slot index');

    $request = $prepare($eventIds[0], $slot);
    $request[2]['consent'] = 0;
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $check($fieldError($dom($body), 'booking-consent', 'Please confirm your consent.')
        && !str_contains($body, 'The form has expired') && $bookings($eventIds[0]) === 1,
        'Missing consent gets its own message at the checkbox and never creates a booking');
    // A tick given to another wording (the options changed while the form was open) counts as missing.
    $request = $prepare($eventIds[0], $slot);
    $request[2]['consent_version'] = str_repeat('0', 64);
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $check($fieldError($dom($body), 'booking-consent', 'Please confirm your consent.') && $bookings($eventIds[0]) === 1,
        'A consent to a label version other than the current one is refused at the checkbox and creates no booking');
    $request[2]['consent'] = 1;
    unset($request[2][$request[0]->token($body)]);
    $request[0]->request($request[1], $request[2]);
    $check($request[0]->status === 403, 'Missing CSRF token is rejected before mutation');

    // Release test 22.10.: every invalid field gets its own message at the field.
    $request = $prepare($eventIds[0], $slot);
    $request[2]['booking']['first_name'] = '';
    $request[2]['booking']['last_name'] = '';
    $request[2]['booking']['email'] = 'not-an-address';
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $xpath = $dom($body);
    $check($fieldError($xpath, 'booking-first_name', 'Please enter your first name.')
        && $fieldError($xpath, 'booking-last_name', 'Please enter your last name.')
        && $fieldError($xpath, 'booking-email', 'Please enter a valid email address.'),
        'Empty first name, empty last name and invalid email each get their own message at the field with aria-invalid and aria-describedby');
    $check(substr_count($body, 'Please enter your first name.') === 1 && !str_contains($body, 'Please complete all required fields'),
        'Field messages are not repeated as a collective message above the form');
    $email = $xpath->query('//input[@id="booking-email"]')->item(0);
    $check($email instanceof DOMElement && $email->getAttribute('value') === 'not-an-address' && $bookings($eventIds[0]) === 1,
        'A refused submission keeps the entered values and creates no booking');

    // With Joomla's page cache on, the booking page that shows one visitor's refused entries must not
    // be stored and served to the next visitor of the same address.
    $cacheState = (int) $db->query("SELECT enabled FROM {$prefix}extensions WHERE type='plugin' AND folder='system' AND element='cache'")->fetch_row()[0];
    $db->query("UPDATE {$prefix}extensions SET enabled=1 WHERE type='plugin' AND folder='system' AND element='cache'");
    try {
        $marker = 'cache-' . bin2hex(random_bytes(6));
        $db->query("DELETE FROM {$prefix}appointments_ratelimit");
        $request = $prepare($eventIds[0], $slot);
        $request[2]['booking']['first_name'] = $marker;
        $request[2]['booking']['email'] = $marker . '-not-an-address';
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $refusedAt = (string) end($request[0]->locations);
        $check(str_contains($body, $marker) && $refusedAt !== '', 'With the page cache on, the refused submission still shows its own entries');
        $next = new AppointmentsHttp('http://localhost', 'booking-cache-next');
        $nextBody = $next->request(preg_replace('#^https?://[^/]+#', '', $refusedAt));
        $nextBody .= $next->request(preg_replace('#^https?://[^/]+#', '', $refusedAt));
        $check($next->status === 200 && !str_contains($nextBody, $marker),
            'Another visitor of the same booking page address never receives the refused entries from the page cache');
    } finally {
        $db->query("UPDATE {$prefix}extensions SET enabled={$cacheState} WHERE type='plugin' AND folder='system' AND element='cache'");
    }

    $request = $prepare($eventIds[0], $slot);
    $request[2]['consent'] = 0;
    $request[2]['booking']['first_name'] = '';
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $xpath = $dom($body);
    $check($fieldError($xpath, 'booking-consent', 'Please confirm your consent.')
        && $fieldError($xpath, 'booking-first_name', 'Please enter your first name.'),
        'A missing consent and an empty first name are reported together in one round trip');
    $focused = $xpath->query('//*[@autofocus]');
    $check($focused->length === 1 && $focused->item(0)->getAttribute('id') === 'booking-first_name',
        'The first invalid control in page order receives the focus, not the consent checkbox');
    $check($request[0]->landedAt($xpath->document->saveHTML(), null),
        'A refused booking has no result fragment or region, so the focus stays at the first invalid field');
    $locations = $request[0]->locations;
    $lastLocation = $locations === [] ? '' : $locations[array_key_last($locations)];
    $check($lastLocation !== '' && !str_contains($lastLocation, '#')
        && !str_contains($body, 'com_appointments.focusSystemMessage'),
        'A refused booking with field errors does not let a section fragment suppress native autofocus');

    // A forged form signature is a page-level error, not an invalid field. Keep it in Joomla's
    // live system-message region and leave the page without a result or fragment.
    $db->query("DELETE FROM {$prefix}appointments_ratelimit");
    $request = $prepare($eventIds[0], $slot);
    $request[2]['form_signature'] = str_repeat('0', 64);
    $body = $request[0]->request($request[1], $request[2]);
    $xpath = $dom($body);
    $systemMessage = $xpath->query('//*[@id="system-message-container"][@aria-live="polite"]')->item(0);
    $locations = $request[0]->locations;
    $lastLocation = $locations === [] ? '' : $locations[array_key_last($locations)];
    $check($systemMessage instanceof DOMElement
        && str_contains($systemMessage->textContent, 'The form has expired or could not be verified.')
        && $lastLocation !== '' && !str_contains($lastLocation, '#')
        && str_contains($body, 'com_appointments.focusSystemMessage')
        && $xpath->query('//*[@data-appointments-result]')->length === 0,
        'A forged form signature is present in Joomla\'s live region without a result fragment');
    $cleanPage = $request[0]->request(appointments_page($eventIds[0],
        '&timezone=UTC&start=' . urlencode($slot)));
    $check(!str_contains($cleanPage, 'com_appointments.focusSystemMessage'),
        'The one-request error-message focus option is consumed after the refused submission');

    // The component option max_guests limits the guests on the server, whatever the form sends.
    // The submissions above used the hourly booking budget of this client address.
    $db->query("DELETE FROM {$prefix}appointments_ratelimit");
    $guestParams = (string) $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_row()[0];
    $componentParams ??= $guestParams;
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string(json_encode(array_merge(json_decode($guestParams, true) ?: [], ['max_guests' => 2]))) . "' WHERE element='com_appointments' AND type='component'");
    $request = $prepare($eventIds[0], $slot);
    $request[2]['booking']['guests'] = 'one@example.test, two@example.test, three@example.test';
    sleep(2);
    $xpath = $dom($request[0]->request($request[1], $request[2]));
    $guestError = trim((string) ($xpath->query('//*[@id="booking-guests-error"]')->item(0)?->textContent ?? ''));
    $check($guestError === 'Please enter valid email addresses for at most 2 guests.' && $bookings($eventIds[0]) === 1,
        'More guests than the configured maximum are refused at the guest field with the configured number');
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string(json_encode(array_merge(json_decode($guestParams, true) ?: [], ['max_guests' => 0]))) . "' WHERE element='com_appointments' AND type='component'");
    $request = $prepare($eventIds[0], $slot);
    $request[2]['booking']['guests'] = 'one@example.test';
    sleep(2);
    $request[0]->request($request[1], $request[2]);
    $check($bookings($eventIds[0]) === 1, 'With max_guests 0 a submitted guest list is refused as a tampered form');
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($guestParams) . "' WHERE element='com_appointments' AND type='component'");

    // The privacy notice modes. Default (and unknown values): no checkbox, nothing required or
    // stored. Acknowledge: a required checkbox, nothing stored.
    $db->query("DELETE FROM {$prefix}appointments_ratelimit");
    $modeForm = static fn (int $event, string $start): DOMXPath => $dom((new AppointmentsHttp('http://localhost', 'booking-mode'))
        ->request(appointments_page($event, '&timezone=UTC&start=' . urlencode($start))));
    $stored = static fn (int $event, string $start): ?array => $db->query("SELECT id,consent_utc,consent_version FROM {$prefix}appointments_bookings"
        . " WHERE eventtype_id={$event} AND start_utc='{$start}' AND state IN (0,1)")->fetch_assoc();
    $setParams(['consent_mode' => 'unknown-mode']);
    $noticeSlot = $day . ' 09:00:00';
    $check($modeForm($eventIds[1], $noticeSlot)->query('//input[@name="consent"]')->length === 0,
        'Notice mode (also for an unknown value): the form has no privacy checkbox');
    $request = $prepare($eventIds[1], $noticeSlot);
    unset($request[2]['consent']);
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $row = $stored($eventIds[1], $noticeSlot);
    $check(str_contains($body, 'Appointment confirmed') && $row !== null && $row['consent_utc'] === null && $row['consent_version'] === null,
        'Notice mode: a booking without the checkbox succeeds and stores no consent');
    $check($request[0]->landedAt($body, 'appointment-confirmation') && !str_contains($body, 'appointment-notices'),
        'A booking lands at #appointment-confirmation with a focusable status region the screen reader announces');
    $setParams(['consent_mode' => 'acknowledge']);
    $ackSlot = $day . ' 16:00:00';
    $check($modeForm($eventIds[1], $ackSlot)->query('//input[@name="consent"][@required]')->length === 1,
        'Acknowledge mode: the form has a required checkbox');
    $request = $prepare($eventIds[1], $ackSlot);
    $request[2]['consent'] = 0;
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $check($fieldError($dom($body), 'booking-consent', 'Please confirm that you have taken note of the notice.') && $stored($eventIds[1], $ackSlot) === null,
        'Acknowledge mode: without the checkbox the booking is refused at the checkbox');
    $request = $prepare($eventIds[1], $ackSlot);
    sleep(2);
    // A failed notification: the warning is part of the announced confirmation, shown once.
    $hostEmail = $db->query("SELECT email FROM {$prefix}users WHERE id={$host}")->fetch_assoc()['email'];
    $db->query("UPDATE {$prefix}users SET email='not-an-address' WHERE id={$host}");
    try {
        $body = $request[0]->request($request[1], $request[2]);
    } finally {
        $db->query("UPDATE {$prefix}users SET email='" . $db->real_escape_string($hostEmail) . "' WHERE id={$host}");
    }
    $warning = 'Your appointment was saved, but one or more notification emails could not be delivered.';
    $xpath = $dom($body);
    $check($request[0]->landedAt($body, 'appointment-confirmation')
        && $xpath->query('//p[@data-appointments-result][@aria-describedby="appointment-notices"]')->length === 1
        && str_contains((string) $xpath->query('//*[@id="appointment-confirmation"]//*[@id="appointment-notices"]')->item(0)?->textContent, $warning)
        && substr_count($body, $warning) === 1,
        'A failed confirmation email is shown once, inside the confirmation, as the description of the focused status');
    $row = $stored($eventIds[1], $ackSlot);
    $check(str_contains($body, 'Appointment confirmed') && $row !== null && $row['consent_utc'] === null && $row['consent_version'] === null,
        'Acknowledge mode: with the checkbox the booking succeeds and nothing is stored');
    $setParams(['consent_mode' => 'consent']);
    $db->query("DELETE FROM {$prefix}appointments_ratelimit");

    $request = $prepare($eventIds[0], $slot);
    $request[2]['website'] = 'filled by a robot';
    sleep(2);
    $body = $request[0]->request($request[1], $request[2]);
    $check(str_contains($body, 'The form has expired or could not be verified.') && !str_contains($body, 'Please confirm your consent.')
        && $bookings($eventIds[0]) === 1, 'A filled honeypot gets the form message, never the consent message');

    // A missing or malformed time names no field control, so the alert above the calendar
    // takes native autofocus; no section fragment may suppress it.
    foreach (['', 'not-a-time'] as $invalidStart) {
        $db->query("DELETE FROM {$prefix}appointments_ratelimit");
        $request = $prepare($eventIds[0], $slot);
        $request[2]['booking']['start'] = $invalidStart;
        $request[2]['booking']['timezone'] = 'Europe/Zurich';
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $xpath = $dom($body);
        $startError = $xpath->query('//*[@id="booking-start-error"]')->item(0);
        $locations = $request[0]->locations;
        $lastLocation = $locations === [] ? '' : $locations[array_key_last($locations)];
        parse_str((string) parse_url($lastLocation, PHP_URL_QUERY), $redirectQuery);
        $check(trim((string) ($startError?->textContent ?? '')) === 'Please choose an available time.'
            && $startError instanceof DOMElement && $startError->getAttribute('role') === 'alert'
            && $startError->getAttribute('tabindex') === '-1' && $startError->hasAttribute('autofocus')
            && !str_contains($body, 'com_appointments.focusSystemMessage')
            && $lastLocation !== '' && !str_contains($lastLocation, '#')
            && ($redirectQuery['timezone'] ?? '') === 'Europe/Zurich'
            && $xpath->query('//form[@id="appointment-details-form"]')->length === 0 && $bookings($eventIds[0]) === 1,
            'An empty or malformed time keeps its submitted timezone, focusable alert and no booking');
    }

    // Release test 22.10.: dates in words of the site language, times without a zone abbreviation.
    $dates = new AppointmentsHttp('http://localhost', 'booking-dates');
    // Below the list of event types, so the booking page has no menu item of its own.
    $html = $dates->request('/index.php?option=com_appointments&view=eventtype&id=' . $eventIds[1]
        . '&Itemid=' . appointments_menu_item('index.php?option=com_appointments&view=eventtypes')
        . '&timezone=UTC&month=' . substr($day, 0, 7) . '&day=' . $day);
    $xpath = $dom($html);
    $date = new DateTimeImmutable($day, $utc);
    $text = static fn (string $query): string => trim((string) ($xpath->query($query)->item(0)?->textContent ?? ''));
    $check($pageTitle($html) === $tag . '-1' && $text('//h1[contains(@class, "com-appointments-heading")]') === $tag . '-1',
        'The booking page uses the event type title as page title and heading without a menu item of its own');
    $check($text('//*[@id="appointment-calendar-title"]') === $date->format('F Y'), 'The month heading is written in words');
    $check($text('//legend[contains(@class, "com-appointments-slots-legend")]/span[contains(@class, "visually-hidden")]') === 'Available times on ' . $date->format('l, j F Y')
        && $text('//legend[contains(@class, "com-appointments-slots-legend")]/span[@aria-hidden="true"]') === $date->format('l, j F'),
        'The slot legend shows the weekday and the date without the year, its full wording for screen readers');
    $abbreviated = preg_match('/.{0,80}\b\d{2}:\d{2} (?:UTC|CES?T)\b.{0,20}/s', $html, $context) === 1;
    // The consent sections above book the first times of this event type, so the first free time is not always 09:00.
    $check(preg_match('/^(?:0\d|1\d|2[0-3]):[0-5]\d$/', $text('//label[@for="booking-slot-0"]')) === 1 && !$abbreviated,
        'Slot times read like 09:00 without a zone abbreviation at every time (first time "' . $text('//label[@for="booking-slot-0"]') . '"'
        . ($abbreviated ? ', abbreviated at: ' . preg_replace('/\s+/', ' ', strip_tags($context[0])) : '') . ')');
    $check(substr_count($html, 'All times are shown in the UTC time zone.') === 1, 'The time zone is stated once');
    $weekdays = $xpath->query('//table[contains(@class, "com-appointments-calendar-grid")]/thead//th');
    $firstWeekday = $xpath->query('//table[contains(@class, "com-appointments-calendar-grid")]/thead//th//abbr')->item(0);
    $check($weekdays->length === 7 && $firstWeekday instanceof DOMElement && $firstWeekday->getAttribute('title') === 'Monday',
        'The calendar has a weekday row that starts on Monday');

    // A UTC schedule seen from Zurich on the next day the clocks go back: the repeated
    // local hour must not show two different slots with the same label.
    $zurich = new DateTimeZone('Europe/Zurich');
    $back = null;
    $previous = null;
    foreach ($zurich->getTransitions(time() + 86400, time() + 400 * 86400) as $index => $transition) {
        if ($index > 0 && $transition['offset'] < $previous) {
            $back = (int) $transition['ts'];
            break;
        }
        $previous = $transition['offset'];
    }
    $check($back !== null, 'Fixture finds the next change back to standard time in Europe/Zurich');
    $title = $tag . '-repeated';
    $db->query("INSERT INTO {$prefix}appointments_schedules (title,timezone,owner_user_id,published,created_utc,modified_utc) VALUES ('{$title}','UTC',{$host},1,'{$time}','{$time}')");
    $schedule = (int) $db->insert_id;
    $scheduleIds[] = $schedule;
    $weekday = (int) gmdate('N', $back - 3600);
    $from = gmdate('H:i:s', $back - 3600);
    $until = gmdate('H:i:s', $back + 7200);
    $db->query("INSERT INTO {$prefix}appointments_schedule_rules (schedule_id,weekday,start_time,end_time) VALUES ({$schedule},{$weekday},'{$from}','{$until}')");
    $token = bin2hex(random_bytes(32));
    $db->query("INSERT INTO {$prefix}appointments_eventtypes (title,alias,schedule_id,host_user_id,duration_minutes,slot_step_minutes,horizon_days,feed_token,created_utc,modified_utc) VALUES ('{$title}','{$title}',{$schedule},{$host},60,60,400,'{$token}','{$time}','{$time}')");
    $eventIds[] = $repeatedEvent = (int) $db->insert_id;
    $localDay = (new DateTimeImmutable('@' . ($back - 3600)))->setTimezone($zurich);
    $html = $dates->request(appointments_page($repeatedEvent,
        '&timezone=Europe%2FZurich&month=' . $localDay->format('Y-m') . '&day=' . $localDay->format('Y-m-d')));
    $xpath = $dom($html);
    $labels = [];
    foreach ($xpath->query('//div[contains(@class, "com-appointments-slot")]/label') as $label) {
        $labels[] = trim($label->textContent);
    }
    $first = (new DateTimeImmutable('@' . ($back - 3600)))->setTimezone($zurich);
    $second = (new DateTimeImmutable('@' . $back))->setTimezone($zurich);
    $third = (new DateTimeImmutable('@' . ($back + 3600)))->setTimezone($zurich);
    $check($labels === [
        $first->format('H:i') . ' (UTC' . $first->format('P') . ')',
        $second->format('H:i') . ' (UTC' . $second->format('P') . ')',
        $third->format('H:i'),
    ] && count(array_unique($labels)) === 3, 'Slots in the repeated local hour carry their UTC offset, other slots stay compact');

    // Booking form rework: the submissions above used most of the hourly booking budget of
    // this one client address, so the following checks start with a fresh rate-limit window.
    $db->query("DELETE FROM {$prefix}appointments_ratelimit");
    $page = new AppointmentsHttp('http://localhost', 'booking-page');
    // Step 1 shows the times of the day, step 2 (start=) the details form of the chosen time.
    $show = static fn (int $event, string $start = ''): DOMXPath => $dom($page->request(appointments_page($event,
        '&timezone=UTC' . ($start === '' ? '&month=' . substr($day, 0, 7) . '&day=' . $day : '&start=' . urlencode($start)))));
    $freeSlot = $day . ' 15:00:00';

    // Without JavaScript every step is a link or a form; the script is an external, deferred
    // file of the component and the markup carries no inline code (CSP without unsafe-inline).
    $xpath = $show($eventIds[1]);
    $root = '//div[contains(@class, "com-appointments-eventtype")]';
    $script = $xpath->query('//script[contains(@src, "media/com_appointments/js/booking.js")]')->item(0);
    $check($script instanceof DOMElement && $script->hasAttribute('defer'), 'The booking script is loaded as a deferred file through the asset manager');
    $check($xpath->query($root . '//script')->length === 0 && $xpath->query($root . '//@*[starts-with(name(), "on")]')->length === 0,
        'The booking markup has no inline script and no inline event handler');
    $dayLink = $xpath->query($root . '//a[contains(@class, "com-appointments-day-available")]')->item(0);
    $check($dayLink instanceof DOMElement && str_ends_with($dayLink->getAttribute('href'), '#appointment-picker')
        && $xpath->query('//*[@id="appointment-picker"]')->length === 1,
        'Without JavaScript a day link reloads the page and lands at the date and time part');
    $check($xpath->query('//a[contains(@class, "com-appointments-calendar-next")][@aria-label="Next month"]')->length === 1
        && trim($xpath->query('//a[contains(@class, "com-appointments-calendar-next")]')->item(0)->textContent) === ''
        && $xpath->query('//*[contains(@class, "com-appointments-calendar-prev")][contains(@class, "disabled")]')->length === (substr($day, 0, 7) === gmdate('Y-m') ? 1 : 0),
        'Month navigation uses arrow buttons with accessible names, and the current month has no way back into the past');
    $xpath = $show($eventIds[1], $freeSlot);
    $check($xpath->query('//input[@id="booking-phone"]')->length === 0, 'Without a telephone location the form has no fixed telephone field');
    $check($xpath->query('//label[@for="booking-consent"]//a')->length === 0
        && rtrim(trim($xpath->query('//label[@for="booking-consent"]')->item(0)->textContent), '*') === 'I agree to the processing of my data for this appointment.'
        && $xpath->query('//label[@for="booking-consent"]/span[contains(@class, "com-appointments-required")][@aria-hidden="true"]')->length === 1,
        'Without a configured privacy notice the consent label is plain text');

    // The privacy notice option: the consent label links to it, and the calling-code option preselects a code.
    $componentParams = (string) $db->query("SELECT params FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_row()[0];
    $configured = json_encode(array_merge(json_decode($componentParams, true) ?: [], ['privacy_url' => '/privacy-fixture#booking', 'phone_default_country' => '41']));
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($configured) . "' WHERE element='com_appointments' AND type='component'");
    $xpath = $show($eventIds[1], $freeSlot);
    $privacy = $xpath->query('//label[@for="booking-consent"]//a')->item(0);
    $check($privacy instanceof DOMElement && $privacy->getAttribute('href') === '/privacy-fixture#booking'
        && $privacy->getAttribute('target') === '_blank' && str_contains($privacy->getAttribute('rel'), 'noopener')
        && str_starts_with(trim($xpath->query('//label[@for="booking-consent"]')->item(0)->textContent), 'I have read the privacy notice'),
        'The configured privacy notice is a link in the consent label that opens in a new window');

    // A privacy menu item takes precedence over the URL and carries its anchor; a menu item a guest
    // cannot open is never linked and the URL applies again.
    $component = (int) $db->query("SELECT extension_id FROM {$prefix}extensions WHERE element='com_appointments' AND type='component'")->fetch_row()[0];
    $menuAlias = $tag . '-privacy';
    $db->query("INSERT INTO {$prefix}menu (menutype,title,alias,note,path,link,type,published,parent_id,level,component_id,browserNav,access,img,template_style_id,params,lft,rgt,home,language,client_id)"
        . " VALUES ('mainmenu','{$menuAlias}','{$menuAlias}','','{$menuAlias}','index.php?option=com_appointments&view=eventtypes','component',1,1,1,{$component},0,1,'',0,'{}',0,0,0,'*',0)");
    $privacyMenu = (int) $db->insert_id;
    $configured = json_encode(array_merge(json_decode($componentParams, true) ?: [], ['privacy_url' => '/privacy-fixture#booking',
        'phone_default_country' => '41', 'privacy_menuitem' => (string) $privacyMenu, 'privacy_anchor' => 'privacy-section']));
    $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($configured) . "' WHERE element='com_appointments' AND type='component'");
    $privacy = $show($eventIds[1], $freeSlot)->query('//label[@for="booking-consent"]//a')->item(0);
    $check($privacy instanceof DOMElement && (str_contains($privacy->getAttribute('href'), $menuAlias) || str_contains($privacy->getAttribute('href'), 'Itemid=' . $privacyMenu))
        && str_ends_with($privacy->getAttribute('href'), '#privacy-section') && !str_contains($privacy->getAttribute('href'), '&amp;'),
        'The privacy menu item takes precedence over the URL and keeps its section anchor');
    $db->query("UPDATE {$prefix}menu SET access=3 WHERE id={$privacyMenu}");
    $privacy = $show($eventIds[1], $freeSlot)->query('//label[@for="booking-consent"]//a')->item(0);
    $check($privacy instanceof DOMElement && $privacy->getAttribute('href') === '/privacy-fixture#booking',
        'A privacy menu item the visitor cannot open is not linked, the URL applies instead');
    // One host serves both events, so each books its own hour.
    foreach (['phone_host_calls' => $day . ' 11:00:00', 'phone_invitee_calls' => $day . ' 13:00:00'] as $location => $phoneSlot) {
        $title = $tag . '-' . $location;
        // Four submissions per location; each location starts with a fresh hourly booking budget.
        $db->query("DELETE FROM {$prefix}appointments_ratelimit");
        $db->query("INSERT INTO {$prefix}appointments_schedules (title,timezone,owner_user_id,published,created_utc,modified_utc) VALUES ('{$title}','UTC',{$host},1,'{$time}','{$time}')");
        $schedule = (int) $db->insert_id;
        $scheduleIds[] = $schedule;
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $db->query("INSERT INTO {$prefix}appointments_schedule_rules (schedule_id,weekday,start_time,end_time) VALUES ({$schedule},{$weekday},'09:00:00','17:00:00')");
        }
        $token = bin2hex(random_bytes(32));
        $db->query("INSERT INTO {$prefix}appointments_eventtypes (title,alias,schedule_id,host_user_id,duration_minutes,slot_step_minutes,location_type,feed_token,created_utc,modified_utc) VALUES ('{$title}','{$title}',{$schedule},{$host},30,30,'{$location}','{$token}','{$time}','{$time}')");
        $eventIds[] = $phoneEvent = (int) $db->insert_id;

        $xpath = $show($phoneEvent, $phoneSlot);
        $number = $xpath->query('//input[@id="booking-phone"]')->item(0);
        $selected = $xpath->query('//select[@id="booking-phone-country"][@name="booking[phone][country]"]/option[@selected]')->item(0);
        $check($number instanceof DOMElement && $number->getAttribute('name') === 'booking[phone][number]'
            && $number->getAttribute('type') === 'tel' && $number->hasAttribute('required')
            && $selected instanceof DOMElement && $selected->getAttribute('value') === '41',
            $location . ': the telephone number is a fixed required field with the configured calling code preselected');
        $codes = array_map(static fn (DOMElement $option): string => $option->getAttribute('value'),
            iterator_to_array($xpath->query('//select[@id="booking-phone-country"]/option')));
        $check(count(array_intersect(['1', '41', '44', '49', '33', '423'], $codes)) === 6
            && $xpath->query('//*[contains(concat(" ", @class, " "), " com-appointments-tel-fixed ")]')->length === 0,
            $location . ': the preselected calling code is only a preselection, every other code can be chosen');

        $request = $prepare($phoneEvent, $phoneSlot);
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $check($fieldError($dom($body), 'booking-phone', 'Please fill in this field.') && $bookings($phoneEvent) === 0,
            $location . ': a booking without a telephone number is refused at the telephone field');
        // Release test 16.11.: the missing number is the error, not the preselected calling code.
        $country = $dom($body)->query('//select[@id="booking-phone-country"]')->item(0);
        $check($country instanceof DOMElement && !$country->hasAttribute('aria-invalid') && !$country->hasAttribute('aria-describedby')
            && !str_contains(' ' . $country->getAttribute('class') . ' ', ' is-invalid '),
            $location . ': without a number the calling code stays unmarked and is not described by the message');

        $request = $prepare($phoneEvent, $phoneSlot);
        $request[2]['booking']['phone'] = ['country' => '41', 'number' => 'call me'];
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $check($fieldError($dom($body), 'booking-phone', 'Please enter a valid telephone number with its country calling code.')
            && $bookings($phoneEvent) === 0, $location . ': an invalid telephone number is refused at the telephone field');

        // "+41 123": a known calling code, but Swiss numbers have nine digits after it.
        $request = $prepare($phoneEvent, $phoneSlot);
        $request[2]['booking']['phone'] = ['country' => '41', 'number' => '+41 123'];
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $check($fieldError($dom($body), 'booking-phone', 'This number has too few or too many digits for its country calling code. Please check the number and the calling code.')
            && $bookings($phoneEvent) === 0, $location . ': a number too short for its calling code is refused at the telephone field');

        // One location books a Swiss number, the other a foreign one typed with "+" while +41 stays preselected.
        [$typed, $expected] = $location === 'phone_host_calls' ? ['099 123 45 67', '+41991234567'] : ['+1 202 555 0100', '+12025550100'];
        $request = $prepare($phoneEvent, $phoneSlot);
        $request[2]['booking']['phone'] = ['country' => '41', 'number' => $typed];
        $before = AppointmentsMail::snapshot();
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $stored = appointments_open_booking($db->query("SELECT * FROM {$prefix}appointments_bookings WHERE eventtype_id={$phoneEvent} AND state IN (0,1)")->fetch_assoc());
        $check(str_contains($body, 'Appointment confirmed') && $stored && $stored['invitee_phone'] === $expected
            && $stored['custom_fields'] === '[]', $location . ': the number is stored in invitee_phone in international form');
        $mailed = array_filter(AppointmentsMail::messagesSince($before), static fn (string $mime): bool => str_contains(AppointmentsMail::decoded($mime), $expected));
        $check($mailed !== [], $location . ': the notification mail states the telephone number');
        // Without a location text the invitation names the kind of call: for the invitee in their
        // words, for the host neutrally (EventLocation), never an empty LOCATION.
        $calendars = implode("\n", array_map(static fn (string $mime): string => str_replace("\r\n ", '', AppointmentsMail::decoded($mime)),
            AppointmentsMail::messagesSince($before)));
        [$inviteeLocation, $hostLocation] = $location === 'phone_host_calls'
            ? ['LOCATION:Phone call\\, you will be called', 'LOCATION:Telephone: host calls invitee']
            : ['LOCATION:Phone call\\, you call', 'LOCATION:Telephone: invitee calls host'];
        $check(str_contains($calendars, $inviteeLocation) && str_contains($calendars, $hostLocation)
            && preg_match('/^LOCATION:\r?$/m', $calendars) !== 1,
            $location . ': the invitations of invitee and host name the kind of call as LOCATION');
        $detail = $admin->request('/administrator/index.php?option=com_appointments&view=booking&id=' . (int) ($stored['id'] ?? 0));
        $check($admin->status === 200 && str_contains($detail, $expected), $location . ': the administrator detail shows the telephone number');
    }

    // «Maximum characters» of a custom field: set in the administrator form, shown and counted on
    // the booking form, enforced by the server with its own message. A value above the type's
    // limit is refused in the form, a field without one keeps the type's limit (8000).
    $fieldTitle = $tag . '-length';
    $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $fieldTitle, 'type' => 'textarea', 'max_length' => '10',
        'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
    $lengthField = $db->query("SELECT id, max_length FROM {$prefix}appointments_fields WHERE label='" . $db->real_escape_string($fieldTitle) . "'")->fetch_assoc();
    $check($lengthField !== null && (int) $lengthField['max_length'] === 10, 'The field form stores the maximum characters of a textarea');
    $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $fieldTitle . '-too-long', 'type' => 'textarea', 'max_length' => '9000',
        'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
    $check((int) $db->query("SELECT COUNT(*) FROM {$prefix}appointments_fields WHERE label='" . $db->real_escape_string($fieldTitle . '-too-long') . "'")->fetch_row()[0] === 0,
        'A maximum above the type limit is refused');
    try {
        $lengthId = (int) ($lengthField['id'] ?? 0);
        $xpath = $show($eventIds[1], $freeSlot);
        $area = $xpath->query('//textarea[@id="booking-field-' . $lengthId . '"]')->item(0);
        $count = $xpath->query('//*[@id="booking-field-' . $lengthId . '-count"]')->item(0);
        $check($area instanceof DOMElement && $area->getAttribute('maxlength') === '10' && $count instanceof DOMElement
            && trim($count->textContent) === 'At most 10 characters.' && $count->getAttribute('data-appointments-count') === '10'
            && in_array('booking-field-' . $lengthId . '-count', preg_split('/\s+/', $area->getAttribute('aria-describedby')), true),
            'The booking form limits the textarea to its maximum and names it below the field');
        $request = $prepare($eventIds[1], $freeSlot);
        $request[2]['booking']['fields'] = [$lengthId => str_repeat('a', 11)];
        $booked = $bookings($eventIds[1]);
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $check($fieldError($dom($body), 'booking-field-' . $lengthId, 'Please shorten your entry to at most 10 characters.') && $bookings($eventIds[1]) === $booked,
            'A longer answer is refused at the field with the number of characters allowed');
        // Release test 16.11.: a name longer than its column allows names the maximum, not a missing name.
        $db->query("DELETE FROM {$prefix}appointments_ratelimit");
        $request = $prepare($eventIds[1], $freeSlot);
        $request[2]['booking']['first_name'] = str_repeat('a', 128);
        sleep(2);
        $body = $request[0]->request($request[1], $request[2]);
        $check($fieldError($dom($body), 'booking-first_name', 'Please shorten your entry to at most 127 characters.') && $bookings($eventIds[1]) === $booked,
            'A first name above 127 characters is refused with the number of characters allowed');
    } finally {
        $db->query("DELETE FROM {$prefix}appointments_fields WHERE label LIKE '" . $db->real_escape_string($fieldTitle) . "%'");
    }

    // «Prefill link» of a custom field: company or title of a text field, one field per value and
    // event type, marked on the booking form for booking.js. Other types never carry a value.
    $prefillTitle = $tag . '-prefill';
    $prefillRow = static fn (string $label): ?array => $db->query("SELECT id, prefill_key FROM {$prefix}appointments_fields WHERE label='"
        . $db->real_escape_string($label) . "'")->fetch_assoc();
    try {
        $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $prefillTitle . '-company', 'type' => 'text', 'prefill_key' => 'company',
            'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
        $companyField = $prefillRow($prefillTitle . '-company');
        $check($companyField !== null && $companyField['prefill_key'] === 'company', 'The field form stores the prefill value of a text field');
        $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $prefillTitle . '-second', 'type' => 'textarea', 'prefill_key' => 'company',
            'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
        $check($prefillRow($prefillTitle . '-second') === null, 'A second field of the event type for the same prefill value is refused');
        // A field in the trash no longer holds its prefill value.
        $db->query("UPDATE {$prefix}appointments_fields SET published=-2 WHERE id=" . (int) ($companyField['id'] ?? 0));
        $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $prefillTitle . '-replacement', 'type' => 'text', 'prefill_key' => 'company',
            'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
        $replacement = $prefillRow($prefillTitle . '-replacement');
        $check($replacement !== null && $replacement['prefill_key'] === 'company', 'A trashed field leaves its prefill value to another field');

        // Taking the trashed field out of the trash from the list runs no check(): it must not give
        // the event type a second field for the value another field took meanwhile.
        $companyId = (int) ($companyField['id'] ?? 0);
        $replacementId = (int) ($replacement['id'] ?? 0);
        $listTask = static function (string $task, array $ids) use ($admin): string {
            $list = '/administrator/index.php?option=com_appointments&view=fields';

            return $admin->request($list, ['task' => $task, 'cid' => $ids, 'boxchecked' => count($ids), $admin->token($admin->request($list)) => 1]);
        };
        $published = static fn (int $id): ?int => ($row = $db->query("SELECT published FROM {$prefix}appointments_fields WHERE id={$id}")->fetch_assoc())
            ? (int) $row['published'] : null;
        foreach (['fields.publish' => 'Publishing', 'fields.unpublish' => 'Unpublishing'] as $task => $action) {
            $body = $listTask($task, [$companyId]);
            $check($published($companyId) === -2 && $published($replacementId) === 1
                && str_contains($body, 'The field with ID ' . $replacementId . ' of this event type already takes this value of the prefill link.'),
                $action . ' a trashed field whose prefill value another field took is refused and names that field');
        }
        // Two trashed fields with the same value in one request: neither is restored.
        $db->query("UPDATE {$prefix}appointments_fields SET published=-2 WHERE id={$replacementId}");
        $body = $listTask('fields.publish', [$replacementId, $companyId]);
        $check($published($companyId) === -2 && $published($replacementId) === -2
            && str_contains($body, 'The field with ID ' . $companyId . ' of this event type already takes this value of the prefill link.'),
            'Restoring two trashed fields with the same prefill value in one request restores neither');
        // A value only trashed fields hold is free: one of them is restored, the trash of the other still works.
        $listTask('fields.publish', [$companyId]);
        $check($published($companyId) === 1 && $published($replacementId) === -2, 'A trashed field is restored when no other field holds its prefill value');
        $listTask('fields.unpublish', [$companyId]);
        $listTask('fields.trash', [$companyId]);
        $check($published($companyId) === -2, 'A field that holds a prefill value can be unpublished and moved to the trash');
        $listTask('fields.publish', [$companyId]);
        $check($published($companyId) === 1, 'The field takes its prefill value back from the trash');

        // Two saves at the same moment both pass the check of the form. The row of the event type is
        // locked for the test and the write, so exactly one of them stores the value.
        $second = new AppointmentsHttp('http://localhost', 'booking-admin-second');
        $second->login();
        $save = static function (AppointmentsHttp $client, string $label) use ($eventIds): array {
            $token = $client->token($client->request('/administrator/index.php?option=com_appointments&task=field.add'));

            return [$client, '/administrator/index.php?option=com_appointments&id=0', ['task' => 'field.save', $token => 1, 'jform' => [
                'eventtype_id' => $eventIds[1], 'label' => $label, 'type' => 'text', 'prefill_key' => 'title',
                'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']]];
        };
        $saves = [$save($admin, $prefillTitle . '-race-a'), $save($second, $prefillTitle . '-race-b')];
        $db->begin_transaction();
        $db->query("SELECT id FROM {$prefix}appointments_eventtypes WHERE id={$eventIds[1]} FOR UPDATE");
        $started = microtime(true);
        $released = false;
        $bothWaited = false;
        try {
            $bodies = AppointmentsHttp::parallel($saves, static function (int $running) use ($db, &$released, &$bothWaited, $started): void {
                if ($released) {
                    return;
                }
                $processes = $db->query('SHOW PROCESSLIST');
                $waiting = 0;
                while ($row = $processes->fetch_assoc()) {
                    if ((int) $row['Id'] !== $db->thread_id && str_contains((string) $row['Info'], 'appointments_eventtypes')
                        && str_contains((string) $row['Info'], 'FOR UPDATE')) {
                        $waiting++;
                    }
                }
                if ($waiting >= 2 || microtime(true) - $started > 12 || !$running) {
                    $bothWaited = $waiting >= 2;
                    $db->commit();
                    $released = true;
                }
            });
        } finally {
            if (!$released) {
                $db->rollback();
            }
        }
        $raced = (int) $db->query("SELECT COUNT(*) AS n FROM {$prefix}appointments_fields WHERE eventtype_id={$eventIds[1]} AND prefill_key='title' AND published >= 0")->fetch_assoc()['n'];
        $refused = count(array_filter($bodies, static fn ($html) => str_contains($html, 'of this event type already takes this value of the prefill link.')));
        $check($bothWaited, 'Both saves wait for the row of the event type before they test the prefill value');
        $check($raced === 1 && $refused === 1, 'Two saves of the same prefill value at the same moment: exactly one field stores it, the other save is refused');
        $db->query("DELETE FROM {$prefix}appointments_fields WHERE label LIKE '" . $db->real_escape_string($prefillTitle) . "-race-%'");
        $db->query("DELETE FROM {$prefix}appointments_fields WHERE id=" . (int) ($replacement['id'] ?? 0));
        $db->query("UPDATE {$prefix}appointments_fields SET published=1 WHERE id=" . (int) ($companyField['id'] ?? 0));
        $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $prefillTitle . '-choice', 'type' => 'checkbox', 'prefill_key' => 'title',
            'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
        $choiceField = $prefillRow($prefillTitle . '-choice');
        $check($choiceField !== null && $choiceField['prefill_key'] === '', 'A checkbox never takes a prefill value');
        $admin->submit('field', ['eventtype_id' => $eventIds[1], 'label' => $prefillTitle . '-unknown', 'type' => 'text', 'prefill_key' => 'email',
            'options' => '', 'required' => '0', 'published' => '1', 'ordering' => '0']);
        $unknownField = $prefillRow($prefillTitle . '-unknown');
        $check($unknownField === null || $unknownField['prefill_key'] === '', 'An unknown prefill value is never stored');
        $xpath = $show($eventIds[1], $freeSlot);
        $input = $xpath->query('//input[@id="booking-field-' . (int) ($companyField['id'] ?? 0) . '"]')->item(0);
        $root = $xpath->query('//*[@data-appointments-booking]')->item(0);
        $check($input instanceof DOMElement && $input->getAttribute('data-appointments-prefill') === 'company'
            && $xpath->query('//*[@data-appointments-prefill="title"]')->length === 0
            && $root instanceof DOMElement && $root->getAttribute('data-appointments-eventtype') === (string) $eventIds[1],
            'The booking form marks the company field and names the event type for the prefill link');
    } finally {
        $db->query("DELETE FROM {$prefix}appointments_fields WHERE label LIKE '" . $db->real_escape_string($prefillTitle) . "%'");
    }
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    $failures++;
} finally {
    if ($privacyMenu !== null) {
        $db->query("DELETE FROM {$prefix}menu WHERE id={$privacyMenu}");
    }
    if ($componentParams !== null) {
        $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($componentParams) . "' WHERE element='com_appointments' AND type='component'");
    }
    if ($originalParams !== null) {
        $db->query("UPDATE {$prefix}extensions SET params='" . $db->real_escape_string($originalParams) . "' WHERE element='com_appointments' AND type='component'");
    }
    if ($eventIds) {
        $db->query("DELETE FROM {$prefix}appointments_bookings WHERE eventtype_id IN(" . implode(',', $eventIds) . ')');
        $db->query("DELETE FROM {$prefix}appointments_eventtypes WHERE id IN(" . implode(',', $eventIds) . ')');
    }
    if ($scheduleIds) {
        $db->query("DELETE FROM {$prefix}appointments_schedule_rules WHERE schedule_id IN(" . implode(',', $scheduleIds) . ')');
        $db->query("DELETE FROM {$prefix}appointments_schedules WHERE id IN(" . implode(',', $scheduleIds) . ')');
    }
}
exit($failures ? 1 : 0);
