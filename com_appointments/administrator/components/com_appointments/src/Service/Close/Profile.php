<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service\Close;

use Advans\Component\Appointments\Administrator\Helper\Attribution;

defined('_JEXEC') or die;

/**
 * One Close destination: its own API origin and key reference, its own delivery mode and mapping.
 * The API key itself is never part of the options. Each event type may have its own key, entered in
 * the backend and stored sealed (CredentialStore); the optional server environment variable named
 * here applies to event types without a usable stored key.
 */
final class Profile
{
    public const MODE_NOTE = 'note';
    public const MODE_ACTIVITY = 'activity';
    private const ACTIVITY_REQUIRED = ['uid', 'sequence', 'start', 'end', 'state', 'source'];
    private const ACTIVITY_OPTIONAL = ['event_type', 'campaign', 'contact_created', 'start_local', 'matched_by', 'duplicates'];

    public readonly string $key;
    public readonly string $origin;
    public readonly string $credential;
    /** Optional expected organisation; the authenticated one is always bound per transfer record. */
    public readonly string $organization;
    public readonly string $mode;
    public readonly string $type;
    /** @var array<string, string> activity value name => cf_ ID */
    public readonly array $fields;
    /** @var array<int, string> local question ID => activity cf_ ID */
    public readonly array $activityAnswers;
    /** @var list<int> event type IDs routed to this profile */
    public readonly array $eventTypes;
    public readonly string $campaign;
    public readonly string $source;
    /** @var list<int> local question IDs written into the booking note */
    public readonly array $noteAnswers;
    /** @var list<int> */
    public readonly array $leadName;
    /**
     * @var list<int> the title of a new contact; on an existing contact found by e-mail address, telephone
     *      number or name with company it fills an empty title and a new answer replaces the present one
     */
    public readonly array $contactTitle;
    /** @var array<int, string> local question ID => lead cf_ ID; set on new leads, on existing leads only where empty */
    public readonly array $leadAnswers;
    /** @var array<string, string> lead cf_ ID => fixed value, new leads only */
    public readonly array $leadValues;
    /** The campaign parameters of a booking's origin that may be transferred, in this order. */
    public const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
    /** Whether the campaign parameters of the booking's origin are transferred (note lines and mapped lead fields). */
    public readonly bool $utm;
    /** Whether the first campaign visit is preferred over the last one. */
    public readonly bool $utmFirst;
    /**
     * @var array<string, string> campaign parameter => lead custom field: a cf_ ID or the exact field
     *      name, resolved by Client; filled on new leads and where empty on existing leads.
     */
    public readonly array $utmFields;
    /**
     * Optional funnel lead field (cf_ ID or exact name) and its fixed value; both '' when unused. A
     * multi-value field gets the value added, a single-value field only while empty (Client::funnel()).
     */
    public readonly string $funnelField;
    public readonly string $funnelValue;
    /**
     * Lead fields (cf_ ID or exact name) for the origin of the booking, only with $utm: 'origin' (the
     * channel), 'referrer' (the referring domain) and 'landing' (the landing page path).
     *
     * @var array<string, string>
     */
    public readonly array $originFields;
    /** @var array<string, string> origin channel => the value its lead field receives; others use the translated name */
    public readonly array $originValues;
    /**
     * @var array<int, array{field: string, values: array<string, string>, object: string}> local question ID
     *      => lead or contact field (cf_ ID or exact name) and the Close value of each answer; set on new
     *      leads and contacts; on an existing contact and its lead an empty field is filled and a new
     *      non-empty answer replaces the value, an empty answer never clears it; a lead found only by the company e-mail domain is
     *      filled where empty, a differing answer goes into the review task instead
     */
    public readonly array $answerFields;
    /** Whether the note lists every answer of the booking form, not only the selected ones. */
    public readonly bool $noteAll;
    /** Whether a new person whose company e-mail domain is already known in Close joins that lead. */
    public readonly bool $matchDomain;
    /** @var list<string> further e-mail domains that never identify a company, lower case */
    public readonly array $freeDomains;
    /**
     * Whether a booking creates a review task in Close at its first transfer when it replaced a present
     * value of an existing lead or contact or kept one although the form differs (Client::review()).
     * New leads and the mere filling of empty fields create none.
     */
    public readonly bool $task;
    /** The Close user the review task is assigned to; '' for the user of the API key. */
    public readonly string $taskUser;
    /** Identifies the remote destination; a change stops updates of already transferred bookings. */
    public readonly string $binding;

    public function __construct(array $entry)
    {
        $this->key = (string) ($entry['key'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $this->key)) {
            throw new \InvalidArgumentException('Invalid Close profile key.');
        }
        $this->origin = rtrim(trim((string) ($entry['origin'] ?? '')), '/');
        $parts = parse_url($this->origin);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !empty($parts['path']) || (isset($parts['port']) && $parts['port'] !== 443)
            || filter_var($parts['host'], FILTER_VALIDATE_IP) || !str_contains($parts['host'], '.')
            || preg_match('/[\s\x00-\x1f\x7f]/', $this->origin)) {
            throw new \InvalidArgumentException('Close API origin is not configured as an HTTPS origin.');
        }
        // Optional since keys can be stored per event type; without both, delivery blocks with "credential".
        $this->credential = trim((string) ($entry['credential_env'] ?? ''));
        if ($this->credential !== '' && !preg_match('/^[A-Z][A-Z0-9_]{2,100}$/D', $this->credential)) {
            throw new \InvalidArgumentException('Close credential environment reference is invalid.');
        }
        $this->mode = (string) ($entry['delivery'] ?? self::MODE_NOTE);
        if (!in_array($this->mode, [self::MODE_NOTE, self::MODE_ACTIVITY], true)) {
            throw new \InvalidArgumentException('Invalid Close delivery mode.');
        }
        $organization = trim((string) ($entry['organization_id'] ?? ''));
        $this->organization = $organization === '' ? '' : Settings::id($organization, 'orga');
        $this->eventTypes = self::ids($entry['eventtypes'] ?? [], true);
        if ($this->eventTypes === []) {
            throw new \InvalidArgumentException('A Close profile needs at least one event type.');
        }
        $this->campaign = self::text($entry['campaign'] ?? '', 255);
        $this->source = self::text($entry['source'] ?? '', 255) ?: 'Joomla appointments';
        $this->noteAnswers = self::ids($entry['note_answers'] ?? '');
        $this->leadName = self::ids($entry['lead_name'] ?? '');
        $this->contactTitle = self::ids($entry['contact_title'] ?? '');
        $this->leadAnswers = self::questionMap($entry['lead_answers'] ?? '');
        $values = self::object($entry['lead_values'] ?? '');
        $leadValues = [];
        foreach ($values as $field => $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Close lead values must be text.');
            }
            $leadValues[Settings::id((string) $field, 'cf')] = self::text($value, 1000);
        }
        ksort($leadValues);
        $this->leadValues = $leadValues;
        if (array_intersect(array_keys($leadValues), array_values($this->leadAnswers))) {
            throw new \InvalidArgumentException('A lead field cannot have a fixed value and an answer.');
        }
        $this->utm = (string) ($entry['utm_transfer'] ?? '0') === '1';
        $touch = (string) ($entry['utm_touch'] ?? 'last');
        if (!in_array($touch, ['last', 'first'], true)) {
            throw new \InvalidArgumentException('Invalid Close campaign visit.');
        }
        $this->utmFirst = $touch === 'first';
        $utmFields = [];
        if ($this->utm) {
            foreach (self::UTM as $parameter) {
                $field = self::text($entry[$parameter . '_field'] ?? '', 255);
                if ($field === '') {
                    continue;
                }
                // A cf_ ID must be valid; anything else is the exact name of a lead field.
                if (str_starts_with($field, 'cf_')) {
                    Settings::id($field, 'cf');
                }
                $utmFields[$parameter] = $field;
            }
            // Names compare like Client resolves them: ignoring case and spacing.
            if (count($utmFields) !== count(array_unique(array_map([Client::class, 'comparable'], $utmFields)))
                || array_intersect($utmFields, [...array_keys($leadValues), ...array_values($this->leadAnswers)])) {
                throw new \InvalidArgumentException('Each campaign parameter needs its own lead field.');
            }
        }
        $this->utmFields = $utmFields;
        // Optional funnel: one fixed value per profile, added to new and existing leads (Client::funnel()): a
        // multi-value field gets the value added to its list, a single-value field is set only while empty.
        $funnelField = self::text($entry['funnel_field'] ?? '', 255);
        $funnelValue = self::text($entry['funnel_value'] ?? '', 1000);
        if (($funnelField === '') !== ($funnelValue === '')) {
            throw new \InvalidArgumentException('The funnel needs both a lead field and a value.');
        }
        if (str_starts_with($funnelField, 'cf_')) {
            Settings::id($funnelField, 'cf');
        }
        if ($funnelField !== '' && (in_array(Client::comparable($funnelField), array_map([Client::class, 'comparable'], $utmFields), true)
            || in_array($funnelField, [...array_keys($leadValues), ...array_values($this->leadAnswers)], true))) {
            throw new \InvalidArgumentException('The funnel needs its own lead field.');
        }
        $this->funnelField = $funnelField;
        $this->funnelValue = $funnelValue;
        $originFields = [];
        $originValues = [];
        if ($this->utm) {
            foreach (['origin', 'referrer', 'landing'] as $name) {
                if (($field = self::field($entry[$name . '_field'] ?? '')) !== '') {
                    $originFields[$name] = $field;
                }
            }
            foreach (self::object($entry['origin_values'] ?? '') as $channel => $value) {
                if (!in_array($channel, Attribution::CHANNELS, true) || !is_string($value)) {
                    throw new \InvalidArgumentException('Unknown origin channel.');
                }
                if (($value = self::text($value, 255)) !== '') {
                    $originValues[$channel] = $value;
                }
            }
        }
        $this->originFields = $originFields;
        $this->originValues = $originValues;
        $answerFields = [];
        foreach (self::object($entry['answer_fields'] ?? '') as $question => $target) {
            if (!ctype_digit((string) $question) || (int) $question < 1 || (int) $question > 4294967295) {
                throw new \InvalidArgumentException('Close answer mappings must use local field IDs.');
            }
            $values = [];
            $object = 'lead';
            if (is_array($target)) {
                $object = (string) ($target['object'] ?? 'lead');
                if (!in_array($object, ['lead', 'contact'], true)) {
                    throw new \InvalidArgumentException('A Close answer goes to a lead or a contact field.');
                }
                foreach (self::object($target['values'] ?? []) as $answer => $value) {
                    if (!is_string($value)) {
                        throw new \InvalidArgumentException('Close answer values must be text.');
                    }
                    $values[self::text((string) $answer, 1000)] = self::text($value, 1000);
                }
                $target = $target['field'] ?? '';
            }
            if (!is_string($target) || ($field = self::field($target)) === '') {
                throw new \InvalidArgumentException('A Close answer mapping needs a lead field.');
            }
            $answerFields[(int) $question] = ['field' => $field, 'values' => $values, 'object' => $object];
        }
        ksort($answerFields);
        if (array_intersect_key($answerFields, $this->leadAnswers)) {
            throw new \InvalidArgumentException('A question is mapped twice.');
        }
        $this->answerFields = $answerFields;
        // Each origin value needs its own field; answers of different questions may share one field
        // (the same question on several event types), but none may share a campaign, funnel or fixed field.
        $own = array_map([Client::class, 'comparable'], [...array_values($utmFields), ...array_values($originFields),
            ...($funnelField !== '' ? [$funnelField] : [])]);
        $answers = array_unique(array_map(static fn (array $map): string => Client::comparable($map['field']),
            array_filter($answerFields, static fn (array $map): bool => $map['object'] === 'lead')));
        $fixed = array_map([Client::class, 'comparable'], [...array_keys($leadValues), ...array_values($this->leadAnswers)]);
        if (count($own) !== count(array_unique($own)) || array_intersect($own, $answers) || array_intersect([...$own, ...$answers], $fixed)) {
            throw new \InvalidArgumentException('Each origin value and answer needs its own lead field.');
        }
        $this->noteAll = (string) ($entry['note_all_answers'] ?? '0') === '1';
        $this->matchDomain = (string) ($entry['match_domain'] ?? '0') === '1';
        $free = [];
        foreach (preg_split('/[\s,;]+/', strtolower(self::text($entry['free_domains'] ?? '', 2000))) ?: [] as $domain) {
            if ($domain === '') {
                continue;
            }
            if (!preg_match('/^(?=.{3,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/D', $domain)) {
                throw new \InvalidArgumentException('Invalid free e-mail domain.');
            }
            $free[] = $domain;
        }
        $this->freeDomains = array_values(array_unique($free));
        $this->task = (string) ($entry['review_task'] ?? '0') === '1';
        $taskUser = trim((string) ($entry['review_task_user'] ?? ''));
        $this->taskUser = $taskUser === '' ? '' : Settings::id($taskUser, 'user');
        if ($this->mode === self::MODE_ACTIVITY) {
            $this->type =Settings::id(trim((string) ($entry['activity_type'] ?? '')), 'actitype');
            $fields = [];
            foreach (self::object($entry['activity_fields'] ?? '') as $name => $field) {
                if (!in_array($name, [...self::ACTIVITY_REQUIRED, ...self::ACTIVITY_OPTIONAL], true) || !is_string($field)) {
                    throw new \InvalidArgumentException('Unknown Close activity field.');
                }
                $fields[$name] = Settings::id($field, 'cf');
            }
            if (array_diff(self::ACTIVITY_REQUIRED, array_keys($fields))) {
                throw new \InvalidArgumentException('Close booking field mapping is incomplete.');
            }
            ksort($fields);
            $this->fields = $fields;
            $this->activityAnswers = self::questionMap($entry['activity_answers'] ?? '');
            if (count($fields) !== count(array_unique($fields)) || array_intersect($fields, $this->activityAnswers)) {
                throw new \InvalidArgumentException('Close mappings must use distinct destination fields.');
            }
        } else {
            $this->type = '';
            $this->fields = [];
            $this->activityAnswers = [];
        }
        $this->binding = hash('sha256', json_encode([$this->origin, $this->credential, $this->mode, $this->type], JSON_THROW_ON_ERROR));
    }

    /**
     * Keeps the configured order (the first non-empty answer wins) unless sorting is requested.
     *
     * @return list<int>
     */
    private static function ids(mixed $value, bool $sort = false): array
    {
        if (is_string($value) || is_int($value)) {
            $value = trim((string) $value) === '' ? [] : preg_split('/\s*,\s*/', trim((string) $value));
        }
        if (!is_array($value) || count($value) > 200) {
            throw new \InvalidArgumentException('Invalid Close ID list.');
        }
        $ids = [];
        foreach ($value as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || (int) $id < 1 || (int) $id > 4294967295) {
                throw new \InvalidArgumentException('Close ID lists must contain local numeric IDs.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        if ($sort) {
            sort($ids);
        }
        return $ids;
    }

    /** @return array<int, string> */
    private static function questionMap(mixed $value): array
    {
        $map = [];
        foreach (self::object($value) as $question => $field) {
            if (!ctype_digit((string) $question) || (int) $question < 1 || !is_string($field)) {
                throw new \InvalidArgumentException('Close answer mappings must use local field IDs.');
            }
            $map[(int) $question] = Settings::id($field, 'cf');
        }
        ksort($map);
        return $map;
    }

    private static function object(mixed $value): array
    {
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        }
        if (!is_array($value) || count($value) > 100 || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException('Close mappings must be JSON objects.');
        }
        return $value;
    }

    /** A lead field as configured: a valid cf_ ID, or any other text as the exact field name; '' for none. */
    private static function field(mixed $value): string
    {
        $field = self::text($value, 255);
        if (str_starts_with($field, 'cf_')) {
            Settings::id($field, 'cf');
        }
        return $field;
    }

    private static function text(mixed $value, int $max): string
    {
        $value = trim((string) $value);
        if (mb_strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \InvalidArgumentException('Invalid Close profile text.');
        }
        return $value;
    }
}
