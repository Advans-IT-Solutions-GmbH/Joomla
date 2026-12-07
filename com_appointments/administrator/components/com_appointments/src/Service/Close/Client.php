<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Service\Close;

defined('_JEXEC') or die;

use Advans\Component\Appointments\Administrator\Helper\Attribution;

/**
 * Builds and sends the requests of one profile. It creates leads, contacts, one note or custom
 * activity per booking and, optionally, one review task, and updates them; it has no code path that deletes anything in Close.
 * Transport receives only relative paths; the production transport never follows redirects.
 */
final class Client
{
    private const STATES = [0 => 'pending', 1 => 'confirmed', 2 => 'cancelled'];

    /**
     * How the booking was assigned to a contact (match()); an ambiguous step is 'ambiguous_' . the step,
     * the name step beyond its bound MATCH_NAME_LIMIT.
     */
    public const MATCH_EMAIL = 'email';
    public const MATCH_PHONE = 'phone';
    public const MATCH_NAME_COMPANY = 'name_company';
    /** A new person whose company e-mail domain belongs to the contacts of exactly one lead: a new contact there. */
    public const MATCH_DOMAIN = 'domain';
    public const MATCH_NONE = 'none';
    /**
     * The name step reached its bound (more contacts with the name than one search page, or on more
     * leads than NAME_LEADS): the company could not be checked for all of them, a new lead.
     */
    public const MATCH_NAME_LIMIT = 'ambiguous_name_limit';

    /**
     * E-mail domains of providers that never identify a company. A domain matches itself and its
     * subdomains; the families below match with any top-level domain (gmx.ch, gmx.net, yahoo.co.uk).
     */
    private const FREE_DOMAINS = ['gmail.com', 'googlemail.com', 'bluewin.ch', 'bluemail.ch', 'sunrise.ch', 'hispeed.ch',
        'swissonline.ch', 'quickline.ch', 'green.ch', 'vtxmail.ch', 'freesurf.ch', 'mail.ch', 'icloud.com', 'me.com', 'mac.com',
        'msn.com', 'ymail.com', 'rocketmail.com', 'aol.com', 'web.de', 't-online.de', 'freenet.de', 'arcor.de', 'mail.de',
        'pm.me', 'tuta.io', 'mailbox.org', 'hey.com', 'zoho.com', 'mail.ru', 'orange.fr', 'free.fr', 'laposte.net', 'wanadoo.fr',
        'sfr.fr', 'libero.it', 'virgilio.it', 'seznam.cz', 'qq.com', '163.com', 'hin.ch', 'ik.me', 'ikmail.com', 'etik.com',
        'mail.com', 'email.com', 'windowslive.com', 'bluewin.com', 'gmx.ch', 'gmx.net', 'kabelmail.de', 'online.de', 'aon.at',
        'chello.at', 'a1.net', 'outlook.com', 'hotmail.com', 'live.com', 'yahoo.com', 'proton.me', 'protonmail.com', 'tuta.com'];
    private const FREE_FAMILIES = '/(?:\A|\.)(?:gmx|outlook|hotmail|live|yahoo|proton|protonmail|yandex|posteo|fastmail|tutanota|tutamail|tuta|gmail|aol|zohomail|zoho)\.[a-z]{2,6}(?:\.[a-z]{2,3})?\z/';

    /** Legal form suffixes left out when lead names are compared for possible duplicates. */
    private const LEGAL_FORMS = '/(?<![\p{L}\p{N}])(?:s\.?\s?à\.?\s?r\.?\s?l\.?|s\.?\s?a\.?\s?r\.?\s?l\.?|s\.?\s?a\.?|a\.?\s?g\.?|gmbh|kg|ohg|ug|ltd\.?|llc|inc\.?|plc|corp\.?|& co\.?|s\.?r\.?l\.?|s\.?p\.?a\.?|b\.?v\.?|n\.?v\.?|e\.?\s?v\.?)(?![\p{L}\p{N}])/u';

    /** The most contacts a step reads and the most possible duplicates a note names. */
    public const CANDIDATE_LIMIT = 10;

    /**
     * Searches by domain and for similar lead names read pages of NAME_PAGE, at most NAME_LIMIT results.
     * The name step reads one page of NAME_PAGE contacts and the company of at most NAME_LEADS leads.
     */
    private const NAME_PAGE = 100;
    private const NAME_LIMIT = 200;
    private const NAME_LEADS = 10;

    /** The note's text of each assignment, written out for the language lint. */
    private const MATCH_TEXTS = [
        self::MATCH_EMAIL => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_EMAIL',
        self::MATCH_PHONE => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_PHONE',
        self::MATCH_NAME_COMPANY => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NAME_COMPANY',
        self::MATCH_DOMAIN => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_DOMAIN',
        self::MATCH_NONE => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_NONE',
        'ambiguous_' . self::MATCH_EMAIL => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_EMAIL',
        'ambiguous_' . self::MATCH_PHONE => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_PHONE',
        'ambiguous_' . self::MATCH_NAME_COMPANY => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_NAME_COMPANY',
        'ambiguous_' . self::MATCH_DOMAIN => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_DOMAIN',
        self::MATCH_NAME_LIMIT => 'COM_APPOINTMENTS_CLOSE_NOTE_MATCH_AMBIGUOUS_NAME_LIMIT',
    ];

    /** The name of each origin channel, the default value of the origin lead field, written out for the language lint. */
    private const ORIGIN_TEXTS = [
        'google' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_GOOGLE',
        'bing' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_BING',
        'linkedin' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_LINKEDIN',
        'direct' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_DIRECT',
        'email' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_EMAIL',
        'other_website' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_OTHER_WEBSITE',
        'unknown' => 'COM_APPOINTMENTS_CLOSE_ORIGIN_UNKNOWN',
    ];

    /** The note's label of each campaign parameter, written out for the language lint. */
    private const UTM_TEXTS = [
        'utm_source' => 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_SOURCE',
        'utm_medium' => 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_MEDIUM',
        'utm_campaign' => 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_CAMPAIGN',
        'utm_content' => 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_CONTENT',
        'utm_term' => 'COM_APPOINTMENTS_CLOSE_NOTE_UTM_TERM',
    ];

    private ?array $typeData = null;
    private ?string $organization = null;
    /** @var array<string, bool> lead cf_ ID => accepts multiple values */
    private array $leadFields = [];
    /** @var array<string, ?list<string>> lead cf_ ID => the choices a choices field accepts, null for any value */
    private array $choices = [];
    /** @var array<string, string> fill key (campaign parameter, 'funnel', origin value or 'answer_<ID>') => resolved lead cf_ ID */
    private array $fillIds = [];
    /** @var list<string> lead cf_ IDs whose value was left out because it is no choice of the field; Queue logs them */
    public array $skipped = [];
    /**
     * @var list<array{question: int, field?: string, old: string, new: string, kept?: true, differs?: true}>
     *      values of existing leads and contacts that fill() and fillContact() write: an empty field filled
     *      (old ''), a value replaced by a new form answer, (kept) a present value that stays although the
     *      form differs (a lead found only by its company domain), or (differs) an e-mail address or
     *      telephone number of the form that differs from the contact's present ones (old) and was not
     *      applied, for the note and the review task. `field` names the contact's e-mail address, telephone
     *      number or title ('email', 'phone', 'title'; question 0), else the entry belongs to the form
     *      question.
     */
    public array $changes = [];

    /** The contact details a change can name besides form questions (contactDetails()), each with its label. */
    private const DETAIL_TEXTS = ['email' => 'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_EMAIL', 'phone' => 'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_PHONE',
        'title' => 'COM_APPOINTMENTS_CLOSE_CHANGE_FIELD_TITLE'];
    public const DETAIL_FIELDS = ['email', 'phone', 'title'];

    public function __construct(public readonly Profile $profile, private \Closure $transport)
    {
    }

    public function request(string $method, string $path, ?array $payload = null, bool $create = false): array
    {
        if (!in_array($method, ['GET', 'POST', 'PUT'], true)) {
            throw new DeliveryException('blocked', 'method');
        }
        try {
            $response = ($this->transport)($method, $path, $payload);
        } catch (\Throwable $e) {
            throw new DeliveryException($create ? 'uncertain' : 'retry', 'transport');
        }
        $code = (int) ($response['code'] ?? 0);
        if ($code === 429) {
            throw new DeliveryException('retry', 'rate_limit', max(1, min(86400, (int) ($response['retry_after'] ?? 300))));
        }
        if ($code < 200 || $code >= 300) {
            $state = $code >= 500 || $code === 0 || $code === 408 ? ($create ? 'uncertain' : 'retry') : 'blocked';
            throw new DeliveryException($state, 'http_' . $code);
        }
        try {
            $data = $response['data'] ?? json_decode((string) ($response['body'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new \UnexpectedValueException();
            }
            return $data;
        } catch (\Throwable $e) {
            throw new DeliveryException($create ? 'uncertain' : 'retry', 'invalid_response');
        }
    }

    /**
     * The organisation the configured key actually authenticates. It is read before any personal data
     * is sent, so a replaced key of another organisation is detected first.
     */
    public function organization(): string
    {
        if ($this->organization === null) {
            $me = $this->request('GET', '/api/v1/me/');
            $ids = [];
            foreach (is_array($me['organizations'] ?? null) ? $me['organizations'] : [] as $organization) {
                $ids[] = is_array($organization) ? (string) ($organization['id'] ?? '') : '';
            }
            $ids = array_values(array_unique($ids));
            if (count($ids) !== 1 || !preg_match('/^orga_[A-Za-z0-9]{1,100}$/D', $ids[0])) {
                throw new DeliveryException('blocked', 'organization_ambiguous');
            }
            if ($this->profile->organization !== '' && !hash_equals($this->profile->organization, $ids[0])) {
                throw new DeliveryException('blocked', 'organization_mismatch');
            }
            $this->organization = $ids[0];
        }
        return $this->organization;
    }

    /**
     * The existing contact or lead a booking belongs to, in steps, each only when the one before found
     * nothing: 1. the exact e-mail address; 2. the telephone number in E.164 form; 3. first and last
     * name of the contact together with the company (the answer of the configured lead-name field),
     * both exactly, ignoring case and spacing, bounded to one search page and NAME_LEADS leads; 4. with
     * «match_domain», the company e-mail domain: all contacts at that domain on one lead make the person
     * a new contact of that lead. A name alone never matches. Exactly one match in steps 1 to 3 reuses
     * that contact and lead; every empty field the form has a value for is filled, and a new non-empty
     * answer replaces the value of a mapped field in Close (Queue, fill() and fillContact()). The
     * contact's e-mail address and telephone number are written only while it has none, and the title
     * follows the answers (contactDetails()). A lead found by step 4 gets form values only where its fields are empty; a
     * differing answer is named in the review task instead. Several matches in a step never block: the
     * booking gets a new lead, and the leads that matched are named in its note as possible duplicates.
     * A name step that reaches its bound is MATCH_NAME_LIMIT: a new lead, the note says that the
     * company could not be checked for every contact with the name, and the leads read are named as
     * possible duplicates (those of the company when one was found among them). Without any match,
     * leads with a similar company name are named the same way (only while the profile's review task
     * option is on). Each step sends Close only the value it searches for, which the new lead would
     * carry anyway.
     *
     * @return array{match_rule: string, match_candidates: string, contact_id?: string, lead_id?: string}
     */
    public function match(array $booking): array
    {
        $this->assertBooking($booking);
        $steps = [
            self::MATCH_EMAIL => fn (): ?array => $this->byEmail(trim((string) $booking['invitee_email'])),
            self::MATCH_PHONE => fn (): ?array => $this->byPhone(self::e164((string) ($booking['invitee_phone'] ?? ''))),
            self::MATCH_NAME_COMPANY => fn (): ?array => $this->byNameAndCompany(self::personName($booking),
                $this->first(self::answers($booking), $this->profile->leadName)),
        ];
        foreach ($steps as $rule => $find) {
            $found = $find();
            // The name step is bounded: beyond its bound it is ambiguous even without a contact read.
            if ($found === null || ($found['contacts'] === [] && !($rule === self::MATCH_NAME_COMPANY && $found['more']))) {
                continue;
            }
            // Every match counts here; only the possible duplicates a note names are capped.
            if (count($found['contacts']) === 1 && !$found['more']) {
                return $found['contacts'][0] + ['match_rule' => $rule, 'match_candidates' => ''];
            }
            $leads = array_values(array_unique(array_column($found['contacts'], 'lead_id')));
            // The name step beyond its bound has its own reason: the company could not be checked for all.
            return ['match_rule' => $rule === self::MATCH_NAME_COMPANY && $found['more'] ? self::MATCH_NAME_LIMIT : 'ambiguous_' . $rule,
                'match_candidates' => implode(',', array_slice($leads, 0, self::CANDIDATE_LIMIT))];
        }
        // 4. Optional: the company e-mail domain. The contacts with an address at this domain all belong to
        // one lead: the person becomes a new contact of that lead. Several leads: a new lead, they are
        // named as possible duplicates. Free mail domains never identify a company. Nothing is merged.
        $domain = $this->profile->matchDomain ? $this->companyDomain((string) $booking['invitee_email']) : '';
        if ($domain !== '') {
            $found = $this->byDomain($domain);
            $leads = array_values(array_unique(array_column($found['contacts'], 'lead_id')));
            if (count($leads) === 1 && !$found['more']) {
                return ['lead_id' => $leads[0], 'match_rule' => self::MATCH_DOMAIN, 'match_candidates' => ''];
            }
            if ($leads !== []) {
                return ['match_rule' => 'ambiguous_' . self::MATCH_DOMAIN,
                    'match_candidates' => implode(',', array_slice($leads, 0, self::CANDIDATE_LIMIT))];
            }
        }
        // No person and no company domain found: leads with a similar name are possible duplicates, named
        // in the note. Only while the profile's review task option is on.
        $similar = $this->profile->task ? $this->similarLeads($this->first(self::answers($booking), $this->profile->leadName)) : [];
        return ['match_rule' => self::MATCH_NONE, 'match_candidates' => implode(',', $similar)];
    }

    /**
     * The domain of an e-mail address when it can identify a company: lower case, '' for a free mail
     * provider (built-in list and the profile's own list, each with its subdomains) or no valid domain.
     */
    public function companyDomain(string $email): string
    {
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(trim(substr($email, $at + 1)));
        if (!preg_match('/^(?=.{3,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/D', $domain)
            || preg_match(self::FREE_FAMILIES, $domain) === 1) {
            return '';
        }
        foreach ([...self::FREE_DOMAINS, ...$this->profile->freeDomains] as $free) {
            if ($domain === $free || str_ends_with($domain, '.' . $free)) {
                return '';
            }
        }
        return $domain;
    }

    /**
     * A company name for the duplicate comparison: lower case, legal form suffixes (AG, GmbH, SA,
     * Sàrl, Ltd …), punctuation and spacing left out.
     */
    public static function companyCore(string $name): string
    {
        $name = (string) preg_replace(self::LEGAL_FORMS, ' ', mb_strtolower($name));
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name));
    }

    /**
     * Contacts with an e-mail address at exactly this domain. Close has no domain search: the search
     * asks for the domain as words, and each address found is checked to end in "@domain" here, so a
     * different domain never matches; addresses Close does not find leave the step without a match.
     *
     * @return array{contacts: list<array{contact_id: string, lead_id: string}>, more: bool}
     */
    private function byDomain(string $domain): array
    {
        return $this->search(['type' => 'has_related', 'this_object_type' => 'contact', 'related_object_type' => 'contact_email',
            'related_query' => ['type' => 'field_condition',
                'field' => ['type' => 'regular_field', 'object_type' => 'contact_email', 'field_name' => 'email'],
                'condition' => ['type' => 'text', 'mode' => 'full_words', 'value' => $domain]]], 'emails',
            static function (array $contact) use ($domain): bool {
                foreach (is_array($contact['emails'] ?? null) ? $contact['emails'] : [] as $address) {
                    if (is_string($address['email'] ?? null) && str_ends_with(strtolower(trim($address['email'])), '@' . $domain)) {
                        return true;
                    }
                }
                return false;
            }, self::NAME_PAGE, self::NAME_LIMIT);
    }

    /**
     * Leads whose name equals the company apart from legal form, case, punctuation and spacing, at most
     * CANDIDATE_LIMIT.
     *
     * @return list<string> lead IDs
     */
    private function similarLeads(string $company): array
    {
        $core = self::companyCore($company);
        if ($core === '') {
            return [];
        }
        $found = $this->search(['type' => 'field_condition',
            'field' => ['type' => 'regular_field', 'object_type' => 'lead', 'field_name' => 'name'],
            'condition' => ['type' => 'text', 'mode' => 'full_words', 'value' => $core]], 'name',
            static fn (array $lead): bool => is_string($lead['name'] ?? null) && self::companyCore($lead['name']) === $core,
            self::NAME_PAGE, self::NAME_LIMIT, 'lead');
        return array_slice(array_values(array_unique(array_column($found['contacts'], 'lead_id'))), 0, self::CANDIDATE_LIMIT);
    }

    /** A telephone number in E.164 form ("+41991234567"), or '' when it is not an international number. */
    public static function e164(string $phone): string
    {
        $digits = (string) preg_replace('/[\s().\/-]/', '', trim($phone));
        return preg_match('/^(?:\+|00)([1-9][0-9]{6,14})$/D', $digits, $match) === 1 ? '+' . $match[1] : '';
    }

    /** A name or company for an exact comparison: lower case, spacing collapsed and trimmed. */
    public static function comparable(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    /** @return ?array{contacts: list<array{contact_id: string, lead_id: string}>, more: bool} */
    private function byEmail(string $email): ?array
    {
        return $this->search(['type' => 'has_related', 'this_object_type' => 'contact', 'related_object_type' => 'contact_email',
            'related_query' => ['type' => 'field_condition',
                'field' => ['type' => 'regular_field', 'object_type' => 'contact_email', 'field_name' => 'email'],
                'condition' => ['type' => 'text', 'mode' => 'exact_value', 'value' => $email]]], 'emails',
            static function (array $contact) use ($email): bool {
                foreach (is_array($contact['emails'] ?? null) ? $contact['emails'] : [] as $address) {
                    if (is_string($address['email'] ?? null) && strcasecmp(trim($address['email']), $email) === 0) {
                        return true;
                    }
                }
                return false;
            });
    }

    /** @return ?array{contacts: list<array{contact_id: string, lead_id: string}>, more: bool} */
    private function byPhone(string $phone): ?array
    {
        if ($phone === '') {
            return null;
        }
        return $this->search(['type' => 'has_related', 'this_object_type' => 'contact', 'related_object_type' => 'contact_phone',
            'related_query' => ['type' => 'field_condition',
                'field' => ['type' => 'regular_field', 'object_type' => 'contact_phone', 'field_name' => 'phone'],
                'condition' => ['type' => 'text', 'mode' => 'exact_value', 'value' => $phone]]], 'phones',
            static function (array $contact) use ($phone): bool {
                foreach (is_array($contact['phones'] ?? null) ? $contact['phones'] : [] as $number) {
                    if (is_string($number['phone'] ?? null) && self::e164($number['phone']) === $phone) {
                        return true;
                    }
                }
                return false;
            });
    }

    /**
     * Contacts with this first and last name whose lead has this company as its name. Without a name
     * or without a company the step does not apply. The work per booking is bounded: one search page
     * (NAME_PAGE contacts) and the company of at most NAME_LEADS leads. When Close has more contacts
     * with this name, or they belong to more leads than are read, the step does not ask further: `more`
     * is set, match() assigns MATCH_NAME_LIMIT and names the leads read as possible duplicates.
     *
     * @return ?array{contacts: list<array{contact_id: string, lead_id: string}>, more: bool}
     */
    private function byNameAndCompany(string $name, string $company): ?array
    {
        if (self::comparable($name) === '' || self::comparable($company) === '') {
            return null;
        }
        $named = $this->search(['type' => 'field_condition',
            'field' => ['type' => 'regular_field', 'object_type' => 'contact', 'field_name' => 'name'],
            'condition' => ['type' => 'text', 'mode' => 'full_words', 'value' => trim($name)]], 'name',
            static fn (array $contact): bool => is_string($contact['name'] ?? null) && self::comparable($contact['name']) === self::comparable($name),
            self::NAME_PAGE, self::NAME_PAGE);
        $companies = [];
        $contacts = [];
        $more = $named['more'];
        foreach ($named['contacts'] as $contact) {
            $lead = $contact['lead_id'];
            if (!isset($companies[$lead])) {
                if (count($companies) >= self::NAME_LEADS) {
                    // More leads with this name than are read: a match among them cannot be excluded.
                    $more = true;
                    continue;
                }
                $data = $this->request('GET', '/api/v1/lead/' . $lead . '/?_fields=id,name');
                if (($data['id'] ?? '') !== $lead) {
                    throw new DeliveryException('blocked', 'invalid_search');
                }
                $companies[$lead] = self::comparable(is_string($data['name'] ?? null) ? $data['name'] : '');
            }
            if ($companies[$lead] === self::comparable($company)) {
                $contacts[] = $contact;
            }
        }
        if ($more) {
            // Beyond the bound a match cannot be excluded and one found is not unique: ambiguous, with the
            // matches found, else the contacts with this name whose company was read, as possible duplicates.
            $read = array_values(array_filter($named['contacts'], static fn (array $contact): bool => isset($companies[$contact['lead_id']])));
            return ['contacts' => $contacts !== [] ? $contacts : $read, 'more' => true];
        }
        return ['contacts' => $contacts, 'more' => false];
    }

    /**
     * One contact search: the contacts $exact accepts, read in pages of $page up to $max contacts.
     * `more` says that Close has further results beyond those read.
     *
     * @param \Closure(array): bool $exact
     *
     * @return array{contacts: list<array{contact_id: string, lead_id: string}>, more: bool}
     */
    private function search(array $condition, string $field, \Closure $exact, int $page = self::CANDIDATE_LIMIT + 1,
        int $max = self::CANDIDATE_LIMIT + 1, string $object = 'contact'): array
    {
        $contacts = [];
        $read = 0;
        $cursor = null;
        do {
            // A lead search (possible duplicates) reads lead IDs and names; its results carry only lead_id.
            $payload = [
                'query' => ['type' => 'and', 'queries' => [['type' => 'object_type', 'object_type' => $object], $condition]],
                '_fields' => [$object => $object === 'lead' ? ['id', $field] : ['id', 'lead_id', $field]], '_limit' => min($page, $max - $read),
            ];
            if ($cursor !== null) {
                $payload['cursor'] = $cursor;
            }
            $response = $this->request('POST', '/api/v1/data/search/', $payload);
            if (!isset($response['data']) || !is_array($response['data']) || !array_key_exists('cursor', $response)
                || ($response['cursor'] !== null && !is_string($response['cursor']))) {
                throw new DeliveryException('blocked', 'invalid_search');
            }
            foreach ($response['data'] as $contact) {
                $read++;
                if (!is_array($contact) || !$exact($contact)) {
                    continue;
                }
                try {
                    $contacts[] = $object === 'lead' ? ['lead_id' => Settings::id((string) ($contact['id'] ?? ''), 'lead')]
                        : ['contact_id' => Settings::id((string) ($contact['id'] ?? ''), 'cont'),
                        'lead_id' => Settings::id((string) ($contact['lead_id'] ?? ''), 'lead')];
                } catch (\InvalidArgumentException $e) {
                    throw new DeliveryException('blocked', 'invalid_search');
                }
            }
            $cursor = $response['cursor'];
        } while ($cursor !== null && $response['data'] !== [] && $read < $max);
        return ['contacts' => $contacts, 'more' => $cursor !== null];
    }

    /** First and last name of the booking person, else the full name. */
    private static function personName(array $booking): string
    {
        $name = trim(trim((string) ($booking['invitee_first_name'] ?? '')) . ' ' . trim((string) ($booking['invitee_last_name'] ?? '')));
        return $name !== '' && trim((string) ($booking['invitee_first_name'] ?? '')) !== '' && trim((string) ($booking['invitee_last_name'] ?? '')) !== ''
            ? $name : trim((string) ($booking['invitee_name'] ?? ''));
    }

    /** Checks every mapped lead and contact field before personal data is sent. */
    public function validateLeadFields(): void
    {
        $this->resolveFillFields();
        $objects = array_fill_keys([...array_keys($this->profile->leadValues), ...array_values($this->profile->leadAnswers)], 'lead');
        foreach ($this->fillIds as $key => $id) {
            $objects[$id] = self::fillObject($key);
        }
        foreach ($objects as $id => $object) {
            if (isset($this->leadFields[$id])) {
                continue;
            }
            $field = $this->request('GET', '/api/v1/custom_field/' . $object . '/' . $id . '/');
            if (($field['id'] ?? '') !== $id) {
                throw new DeliveryException('blocked', $object . '_field');
            }
            $this->leadFields[$id] = !empty($field['accepts_multiple_values']);
            // A choices field accepts only its choices: other values are left out (leadValue()), not sent.
            $this->choices[$id] = ($field['type'] ?? '') === 'choices' && is_array($field['choices'] ?? null)
                ? array_values(array_map('strval', array_filter($field['choices'], 'is_scalar'))) : null;
        }
    }

    /**
     * The mapped fields of new leads and contacts that are also written to existing ones (fill(),
     * fillContact(), funnel()): campaign parameters, origin values, the funnel and the form answers.
     *
     * @return array<string, string> fill key => cf_ ID or exact field name; the fill key is a campaign
     *                               parameter, an origin key ('origin', 'referrer', 'landing'), 'funnel',
     *                               'answer_<question>' (lead field) or 'contact_<question>' (contact field)
     */
    private function fillFields(): array
    {
        $fields = $this->profile->utmFields + $this->profile->originFields
            + ($this->profile->funnelField !== '' ? ['funnel' => $this->profile->funnelField] : []);
        // Answers mapped to a contact field fill that field of the booking person's contact.
        foreach ($this->profile->answerFields as $question => $map) {
            $fields[($map['object'] === 'contact' ? 'contact_' : 'answer_') . $question] = $map['field'];
        }
        return $fields;
    }

    /** The Close object a fill key's field belongs to. */
    private static function fillObject(string $key): string
    {
        return str_starts_with($key, 'contact_') ? 'contact' : 'lead';
    }

    /**
     * The cf_ ID of every field of fillFields(). A configured name is looked up in the lead field
     * catalog (the same read right as a single field): exactly one field with that name, ignoring case
     * and spacing, is required. The resolved fields must differ from each other and from the other
     * lead mappings.
     */
    private function resolveFillFields(): void
    {
        $fields = $this->fillFields();
        if ($this->fillIds !== [] || $fields === []) {
            return;
        }
        $names = array_filter($fields, static fn (string $field): bool => !str_starts_with($field, 'cf_'));
        $catalogs = [];
        foreach (array_unique(array_map([self::class, 'fillObject'], array_keys($names))) as $object) {
            $catalog = [];
            $skip = 0;
            do {
                $page = $this->request('GET', '/api/v1/custom_field/' . $object . '/?_limit=100&_skip=' . $skip);
                if (!is_array($page['data'] ?? null)) {
                    throw new DeliveryException('blocked', $object . '_field');
                }
                foreach ($page['data'] as $field) {
                    if (is_array($field) && is_string($field['id'] ?? null) && is_string($field['name'] ?? null)) {
                        $catalog[self::comparable($field['name'])][] = $field['id'];
                    }
                }
                $skip += 100;
            } while (!empty($page['has_more']) && $page['data'] !== [] && $skip < 1000);
            if (!empty($page['has_more'])) {
                // Only the complete catalog proves that a name is unique.
                throw new DeliveryException('blocked', $object . '_field');
            }
            $catalogs[$object] = $catalog;
        }
        $ids = [];
        foreach ($fields as $parameter => $field) {
            $object = self::fillObject($parameter);
            if (isset($names[$parameter])) {
                $found = array_values(array_unique($catalogs[$object][self::comparable($field)] ?? []));
                if (count($found) !== 1) {
                    throw new DeliveryException('blocked', $object . '_field');
                }
                try {
                    $field = Settings::id($found[0], 'cf');
                } catch (\InvalidArgumentException $e) {
                    throw new DeliveryException('blocked', $object . '_field');
                }
            }
            $ids[$parameter] = $field;
        }
        // Answers of different questions may share a field (one question on several event types); every
        // other value needs its own field.
        $answers = array_filter($ids, static fn (string $key): bool => str_starts_with($key, 'answer_') || str_starts_with($key, 'contact_'),
            ARRAY_FILTER_USE_KEY);
        $own = array_diff_key($ids, $answers);
        if (count($own) !== count(array_unique($own)) || array_intersect($own, $answers)
            || array_intersect($ids, [...array_keys($this->profile->leadValues), ...array_values($this->profile->leadAnswers)])) {
            throw new DeliveryException('blocked', 'field_conflict');
        }
        $this->fillIds = $ids;
    }

    /**
     * The campaign parameters of the booking's origin ({@see Attribution::utm()}), all '' when the
     * profile does not transfer them or the booking has no origin record.
     *
     * @return array<string, string>
     */
    public function utm(array $booking): array
    {
        if (!$this->profile->utm) {
            return array_fill_keys(Profile::UTM, '');
        }
        return Attribution::utm(Attribution::decode($booking['attribution'] ?? null), $this->profile->utmFirst);
    }

    /**
     * The non-empty values of this booking for the mapped lead fields, keyed by fill key: the campaign
     * parameters, the origin values ('origin', 'referrer', 'landing') and the answers mapped to lead
     * fields ('answer_<question>', each a list of Close values, see answerValues()). The funnel is not
     * among them: it is written separately (funnel()), after the lead exists. Answers mapped to contact
     * fields are written by fillContact().
     *
     * @return array<string, string|list<string>>
     */
    private function fillValues(array $booking, ?\Closure $text = null): array
    {
        $this->resolveFillFields();
        $values = array_filter($this->utm($booking), static fn (string $value): bool => $value !== '');
        if ($this->profile->utm) {
            $origin = $this->origin($booking);
            $values += array_filter(['origin' => $this->originValue($origin['channel'], $text), 'referrer' => $origin['referrer'],
                'landing' => $origin['landing']], static fn (string $value): bool => $value !== '');
        }
        return array_intersect_key($values + $this->answerValues($booking, 'lead'), $this->fillIds);
    }

    /**
     * The mapped answers of one object ('lead' or 'contact'), keyed by fill key, each a list of the
     * configured Close values; only answered questions. Several questions sharing one field: the first
     * answered one (lowest ID) is used.
     *
     * @return array<string, list<string>>
     */
    private function answerValues(array $booking, string $object): array
    {
        $this->resolveFillFields();
        $answers = self::answers($booking);
        $values = [];
        $seen = [];
        foreach ($this->profile->answerFields as $question => $map) {
            if ($map['object'] !== $object) {
                continue;
            }
            $answer = $answers[$question] ?? null;
            $parts = array_values(array_filter(array_map(static fn ($part): string => trim((string) $part),
                is_array($answer) ? $answer : [$answer]), static fn (string $part): bool => $part !== ''));
            if ($parts === []) {
                continue;
            }
            $key = ($object === 'contact' ? 'contact_' : 'answer_') . $question;
            if (isset($seen[$this->fillIds[$key]])) {
                continue;
            }
            $seen[$this->fillIds[$key]] = true;
            // Each answer becomes its configured Close value, typically a fixed choice; unmapped answers stay as given.
            $values[$key] = array_map(static fn (string $part): string => $map['values'][$part] ?? $part, $parts);
        }
        return $values;
    }

    /**
     * The update of the booking person's existing contact (match() steps 1 to 3), or null when nothing
     * changes. The e-mail address and telephone number of the form are written only while the contact
     * has none, and the title follows the rule of the answers (contactDetails()). Like
     * the answers in fill(), a mapped contact field is filled when empty and a new non-empty answer
     * replaces its value in Close; an empty answer never clears it. The name and everything else of the
     * contact stay.
     */
    public function fillContact(string $contact, array $booking): ?array
    {
        $values = $this->answerValues($booking, 'contact');
        $contact = Settings::id($contact, 'cont');
        $current = $this->request('GET', '/api/v1/contact/' . $contact . '/');
        if (($current['id'] ?? '') !== $contact) {
            throw new DeliveryException('blocked', 'invalid_contact');
        }
        $payload = $this->contactDetails($current, $booking);
        foreach ($values as $key => $value) {
            $id = $this->fillIds[$key];
            $update = self::changed($current['custom.' . $id] ?? null, true);
            if (($value = $this->leadValue($id, $value)) !== null && $update($value)) {
                $payload['custom.' . $id] = $value;
                $this->recordChange($key, $current['custom.' . $id] ?? null, $value);
            }
        }
        return $payload === [] ? null : $payload;
    }

    /**
     * The e-mail address, telephone number and title of the form for the booking person's existing
     * contact. The address and the number are written only while the contact's list is empty: Close
     * replaces the whole list it receives, so a list with present entries is never sent, nor one the
     * contact as read does not carry. A present address or number is never replaced or joined by
     * another: when the form value differs from all of them (addresses compared in lower case, numbers
     * in E.164 form), it is recorded as differing and not applied, which needs no review. The title is
     * a form answer ("Contact title"): it fills an empty title, and a different one (ignoring case and
     * spacing) replaces the title and is recorded old → new.
     *
     * @return array<string, mixed>
     */
    private function contactDetails(array $current, array $booking): array
    {
        $payload = [];
        $fill = function (string $list, string $key, string $value, \Closure $normalise) use ($current, &$payload): void {
            if ($value === '' || !is_array($current[$list] ?? null)) {
                return;
            }
            if ($current[$list] === []) {
                $payload[$list] = [[$key => $value, 'type' => 'office']];
                $this->recordDetail($key, '', $value);
                return;
            }
            $present = [];
            foreach ($current[$list] as $entry) {
                if (is_array($entry) && is_string($entry[$key] ?? null) && trim($entry[$key]) !== '') {
                    $present[] = trim($entry[$key]);
                }
            }
            if (!in_array($normalise($value), array_map($normalise, $present), true)) {
                $this->recordDetail($key, implode(', ', $present), $value, true);
            }
        };
        $fill('emails', 'email', trim((string) $booking['invitee_email']), static fn (string $address): string => mb_strtolower($address));
        // Numbers compare in E.164 form, else by their digits.
        $fill('phones', 'phone', is_string($booking['invitee_phone'] ?? null) ? trim($booking['invitee_phone']) : '',
            static fn (string $number): string => self::e164($number) !== '' ? self::e164($number) : (string) preg_replace('/[^0-9+]/', '', $number));
        $title = $this->first(self::answers($booking), $this->profile->contactTitle);
        if ($title !== '' && array_key_exists('title', $current) && ($current['title'] === null || is_string($current['title']))) {
            $present = trim((string) $current['title']);
            if ($present === '' || self::comparable($present) !== self::comparable($title)) {
                $payload['title'] = $title;
                $this->recordDetail('title', $present, $title);
            }
        }
        return $payload;
    }

    /**
     * Notes a contact detail: a field filled (old '') or a title replaced, or, with $differs, an e-mail
     * address or telephone number of the form that differs from the contact's present ones (old) and was
     * not applied.
     */
    private function recordDetail(string $field, string $old, string $new, bool $differs = false): void
    {
        $this->changes[] = ['question' => 0, 'field' => $field, 'old' => $old, 'new' => $new] + ($differs ? ['differs' => true] : []);
    }

    /**
     * Whether the changes of an existing contact and lead need the review task: a present value was
     * replaced or kept although the form differs, or the changes can no longer be told (null). Filling
     * empty fields and a differing e-mail address or telephone number that was not applied need no
     * review.
     *
     * @param ?list<array{question: int, field?: string, old: string, new: string, kept?: true, differs?: true}> $changes
     */
    public static function review(?array $changes): bool
    {
        if ($changes === null) {
            return true;
        }
        foreach ($changes as $change) {
            if (!empty($change['kept']) || (($change['old'] ?? '') !== '' && empty($change['differs']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The origin of the booking ({@see Attribution::origin()}), from the campaign visit the profile
     * prefers; only read when the profile transfers the origin.
     *
     * @return array{channel: string, referrer: string, landing: string}
     */
    public function origin(array $booking): array
    {
        return Attribution::origin(Attribution::decode($booking['attribution'] ?? null), $this->profile->utmFirst);
    }

    /** The value of the origin lead field for a channel: the profile's own value, else the channel's translated name. */
    private function originValue(string $channel, ?\Closure $text): string
    {
        return $this->profile->originValues[$channel] ?? ($text !== null ? $text(self::ORIGIN_TEXTS[$channel]) : $channel);
    }

    /**
     * Notes a form answer written to an existing lead or contact: an empty field filled (old ''), a
     * present value replaced, or, with $kept, a present value that stays although the answer differs (a
     * lead found only by its company domain). Origin and campaign values are not noted; the note lists
     * them anyway.
     */
    private function recordChange(string $key, mixed $present, string|array $value, bool $kept = false): void
    {
        $old = self::flat($present);
        if (preg_match('/^(?:answer|contact|lead)_(\d+)$/D', $key, $match) === 1) {
            $this->changes[] = ['question' => (int) $match[1], 'old' => $old, 'new' => self::flat($value)] + ($kept ? ['kept' => true] : []);
        }
    }

    /**
     * The lines that name each filled field, «label: empty → new «…»», each replaced value, «label: old
     * «…» → new «…»» in the site's language, each differing e-mail address or telephone number,
     * «label: differs from «…», not applied «…»», and each kept value with the form value that was not
     * applied, long values shortened,
     * the one line that nothing was changed, or, without a record ($changes null), the one line that the
     * earlier values can no longer be told.
     *
     * @param ?list<array{question: int, field?: string, old: string, new: string, kept?: true, differs?: true}> $changes
     * @param array<int, string>                                                                               $labels  question ID => field label
     * @param \Closure(string): string                                                                         $text    translation of the component's language keys
     *
     * @return list<string>
     */
    public static function changeLines(?array $changes, array $labels, \Closure $text): array
    {
        if ($changes === null) {
            return [$text('COM_APPOINTMENTS_CLOSE_CHANGES_UNKNOWN')];
        }
        if ($changes === []) {
            return [$text('COM_APPOINTMENTS_CLOSE_CHANGES_NONE')];
        }
        $short = static fn (string $value): string => mb_strlen($value) > 120 ? rtrim(mb_substr($value, 0, 119)) . '…' : $value;
        $lines = [];
        foreach (array_slice($changes, 0, 30) as $change) {
            $field = (string) ($change['field'] ?? '');
            $label = isset(self::DETAIL_TEXTS[$field]) ? $text(self::DETAIL_TEXTS[$field])
                : trim((string) ($labels[$change['question']] ?? ''));
            // A kept value: the form value is a proposal (a lead found by its company domain only). A
            // differing e-mail address or telephone number was not applied, the contact keeps its own. An
            // empty old value: the field was filled.
            $key = !empty($change['kept']) ? 'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_KEPT'
                : (!empty($change['differs']) ? 'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_DIFFERS'
                : ($change['old'] === '' ? 'COM_APPOINTMENTS_CLOSE_CHANGE_LINE_FILLED' : 'COM_APPOINTMENTS_CLOSE_CHANGE_LINE'));
            $lines[] = sprintf($text($key), $label !== '' ? $label : '#' . $change['question'], $short($change['old']), $short($change['new']));
        }
        return $lines;
    }

    /**
     * Whether a value is written over the one present in Close: into an empty field always, over a
     * present value only for a form answer ($replace) and only when it differs. An empty answer never
     * reaches this point, so it never clears a value.
     *
     * @return \Closure(string|array): bool
     */
    private static function changed(mixed $present, bool $replace): \Closure
    {
        $empty = $present === null || $present === '' || $present === [];
        return static function (string|array $value) use ($present, $empty, $replace): bool {
            if ($empty) {
                return true;
            }
            if (!$replace) {
                return false;
            }
            $normalise = static function (mixed $value): array {
                $values = array_map('strval', is_array($value) ? $value : [$value]);
                sort($values);
                return $values;
            };
            return $normalise($present) !== $normalise($value);
        };
    }

    /** A lead read in full; Close leaves empty custom fields out, so only a full read shows them empty. */
    private function readLead(string $lead): array
    {
        $lead = Settings::id($lead, 'lead');
        $current = $this->request('GET', '/api/v1/lead/' . $lead . '/');
        if (($current['id'] ?? '') !== $lead) {
            throw new DeliveryException('blocked', 'invalid_lead');
        }
        return $current;
    }

    /**
     * The update of the mapped fields of an existing lead, or null when nothing changes. Origin and
     * campaign fields are filled only while empty, so the first known origin of a lead stays. A form
     * answer replaces a different value, an empty answer never clears one. Only these fields are sent,
     * each in dot notation (`custom.cf_…`), never a whole `custom` object. Close offers no conditional update: a value another
     * writer puts into the same field between this read and the write can be replaced (README).
     *
     * Without $replace (a lead found only by the company domain of a new person, match() step 4) form
     * answers too fill empty fields only: a present value that differs stays and is recorded as kept
     * ($changes), so the review task names the new answer as a proposal instead of writing it. The
     * 'Lead fields from answers' of new leads fill an existing lead's fields only while they are empty.
     * Every answer written is recorded ($changes), a filled field with an empty old value.
     */
    public function fill(string $lead, array $booking, ?\Closure $text = null, bool $replace = true): ?array
    {
        $values = $this->fillValues($booking, $text);
        // An unknown origin is set on new leads only: an existing lead keeps the field free for a known one.
        if (isset($values['origin']) && $this->origin($booking)['channel'] === 'unknown') {
            unset($values['origin']);
        }
        $answers = self::answers($booking);
        $leadAnswers = array_filter($this->profile->leadAnswers, static fn ($field, $question): bool
            => !in_array($answers[$question] ?? null, [null, '', []], true), ARRAY_FILTER_USE_BOTH);
        if ($values === [] && $leadAnswers === []) {
            return null;
        }
        $current = $this->readLead($lead);
        $payload = [];
        foreach ($values as $parameter => $value) {
            $id = $this->fillIds[$parameter];
            $present = $current['custom.' . $id] ?? null;
            $answer = str_starts_with($parameter, 'answer_');
            // Form answers are the person's latest statement: a new answer replaces the value in Close,
            // unless the lead was only found by its company domain ($replace false). Origin and campaign
            // values keep the first known value: only empty fields are filled.
            $update = self::changed($present, $answer && $replace);
            if (($value = $this->leadValue($id, $value)) === null) {
                continue;
            }
            if ($update($value)) {
                $payload['custom.' . $id] = $value;
                $this->recordChange($parameter, $present, $value);
            } elseif ($answer && self::changed($present, true)($value)) {
                $this->recordChange($parameter, $present, $value, true);
            }
        }
        // 'Lead fields from answers': only empty fields of the existing lead, a present value always stays.
        foreach ($leadAnswers as $question => $field) {
            $present = $current['custom.' . $field] ?? null;
            if (isset($payload['custom.' . $field]) || !in_array($present, [null, '', []], true)
                || ($value = $this->leadValue($field, $answers[$question])) === null) {
                continue;
            }
            $payload['custom.' . $field] = $value;
            $this->recordChange('lead_' . $question, $present, $value);
        }
        return $payload === [] ? null : $payload;
    }

    /**
     * The update that adds the profile's funnel value to a lead, or null when there is none or the
     * lead already carries it. A multi-value field (a choices field with multiple selection) gets the
     * value through Close's `custom.cf_….add` key, which adds this one value and never sends or replaces
     * the list, so a value another writer adds at the same time stays. A single-value field is set
     * only while it is empty. Nothing is ever removed. Only this one field is sent.
     */
    public function funnel(string $lead): ?array
    {
        if ($this->profile->funnelField === '') {
            return null;
        }
        $this->validateLeadFields();
        $id = $this->fillIds['funnel'];
        $value = $this->profile->funnelValue;
        $present = $this->readLead($lead)['custom.' . $id] ?? null;
        if ($this->leadFields[$id]) {
            $values = array_map('strval', is_array($present) ? $present : ($present === null ? [] : [$present]));
            return in_array($value, $values, true) ? null : ['custom.' . $id . '.add' => $value];
        }
        return $present === null || $present === '' || $present === [] ? ['custom.' . $id => $value] : null;
    }

    /** All mapped activity fields are deliberately single-valued text fields. */
    public function validateActivityFields(): void
    {
        if ($this->typeData === null) {
            $type = $this->request('GET', '/api/v1/custom_activity/' . $this->profile->type . '/');
            if (($type['id'] ?? '') !== $this->profile->type || !is_array($type['fields'] ?? null)) {
                throw new DeliveryException('blocked', 'type_identity');
            }
            $mapped = array_values(array_unique([...array_values($this->profile->fields), ...array_values($this->profile->activityAnswers)]));
            $found = [];
            foreach ($type['fields'] as $field) {
                $id = $field['id'] ?? '';
                if (!empty($field['required']) && !in_array($id, $mapped, true)) {
                    throw new DeliveryException('blocked', 'unmapped_required_field');
                }
                if (in_array($id, $mapped, true)) {
                    if (($field['type'] ?? '') !== 'text' || !empty($field['accepts_multiple_values'])) {
                        throw new DeliveryException('blocked', 'field_type');
                    }
                    $found[] = $id;
                }
            }
            if (array_diff($mapped, $found)) {
                throw new DeliveryException('blocked', 'field_mapping');
            }
            $this->typeData = $type;
        }
    }

    /**
     * A new lead with one contact. Only new leads receive the lead name from the form and the fixed
     * lead values. The 'Lead fields from answers', the mapped campaign and origin fields and the answers
     * mapped to lead fields are set here too; on existing leads fill() writes them (the 'Lead fields
     * from answers', origin and campaign values only where empty, mapped answers replace a different
     * value). The contact carries its title and
     * the answers mapped to contact fields (contact()). The funnel is added to new and existing leads
     * alike, before the booking's first note (funnel()).
     */
    public function lead(array $booking, ?\Closure $text = null): array
    {
        $this->assertBooking($booking);
        $answers = self::answers($booking);
        $payload = ['contacts' => [$this->contact($booking)]];
        // The lead is named like the company of the form, else like the person.
        $name = $this->first($answers, $this->profile->leadName);
        $payload['name'] = $name !== '' ? $name : mb_substr(trim($booking['invitee_name']), 0, 255);
        foreach ($this->profile->leadValues as $field => $value) {
            if (($value = $this->leadValue($field, $value)) !== null) {
                $payload['custom.' . $field] = $value;
            }
        }
        foreach ($this->profile->leadAnswers as $question => $field) {
            $answer = $answers[$question] ?? null;
            if ($answer === null || $answer === '' || $answer === []) {
                continue;
            }
            if (isset($payload['custom.' . $field])) {
                throw new DeliveryException('blocked', 'field_conflict');
            }
            if (($value = $this->leadValue($field, $answer)) !== null) {
                $payload['custom.' . $field] = $value;
            }
        }
        foreach ($this->fillValues($booking, $text) as $parameter => $value) {
            if (($value = $this->leadValue($this->fillIds[$parameter], $value)) !== null) {
                $payload['custom.' . $this->fillIds[$parameter]] = $value;
            }
        }
        return $payload;
    }

    /**
     * The booking person as a contact: name, e-mail address, telephone and the title from the form.
     * For a new lead, and as a new contact of the lead found by the company domain (with lead_id).
     */
    public function contact(array $booking, string $lead = ''): array
    {
        $this->assertBooking($booking);
        $contact = $lead !== '' ? ['lead_id' => Settings::id($lead, 'lead')] : [];
        $contact += ['name' => trim($booking['invitee_name']),
            'emails' => [['email' => trim($booking['invitee_email']), 'type' => 'office']]];
        if (is_string($booking['invitee_phone'] ?? null) && trim($booking['invitee_phone']) !== '') {
            $contact['phones'] = [['phone' => trim($booking['invitee_phone']), 'type' => 'office']];
        }
        if (($title = $this->first(self::answers($booking), $this->profile->contactTitle)) !== '') {
            $contact['title'] = $title;
        }
        foreach ($this->answerValues($booking, 'contact') as $key => $value) {
            if (($value = $this->leadValue($this->fillIds[$key], $value)) !== null) {
                $contact['custom.' . $this->fillIds[$key]] = $value;
            }
        }
        return $contact;
    }

    /**
     * The review task of a booking's first transfer, created only when a present value of the existing
     * lead or contact was replaced or kept (review(), Queue): "check the new booking" with the event
     * type, due now, on the booking's lead and contact, assigned to the profile's Close user (else the
     * key's user). The possible duplicates of the assignment are named with their lead names; a lead
     * that cannot be read is named by its ID. The last line is the booking UID, as in the note: it is
     * the marker that tells this booking's task from any other task on the same lead and contact
     * (taskMatches()), so it is never cut off.
     *
     * @param string                   $uid  UID of the booking
     * @param \Closure(string): string $text translation of the component's language keys
     */
    public function task(array $context, string $lead, string $contact, string $uid, \Closure $text): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $uid)) {
            throw new DeliveryException('blocked', 'booking_data');
        }
        $body = sprintf($text('COM_APPOINTMENTS_CLOSE_TASK_TEXT'), (string) ($context['event_title'] ?? ''));
        // The bounded name step is named as the reason, so the duplicates below are read with it.
        if (($context['match_rule'] ?? '') === self::MATCH_NAME_LIMIT) {
            $body .= "\n" . $text(self::MATCH_TEXTS[self::MATCH_NAME_LIMIT]);
        }
        $names = [];
        foreach (array_filter(explode(',', (string) ($context['match_candidates'] ?? ''))) as $candidate) {
            $candidate = Settings::id($candidate, 'lead');
            try {
                $data = $this->request('GET', '/api/v1/lead/' . $candidate . '/?_fields=id,name');
                $name = ($data['id'] ?? '') === $candidate && is_string($data['name'] ?? null) ? trim($data['name']) : '';
            } catch (DeliveryException $e) {
                if ($e->state !== 'blocked') {
                    throw $e;
                }
                $name = '';
            }
            $names[] = $name !== '' ? $name . ' (' . $candidate . ')' : $candidate;
        }
        if ($names !== []) {
            $body .= "\n" . sprintf($text(count($names) === 1 ? 'COM_APPOINTMENTS_CLOSE_TASK_DUPLICATE' : 'COM_APPOINTMENTS_CLOSE_TASK_DUPLICATES'),
                implode(', ', $names));
        }
        // The values of the existing lead and contact that new answers replaced, so they can be checked.
        if (array_key_exists('changes', $context)) {
            $body .= "\n" . implode("\n", self::changeLines($context['changes'], $context['labels'] ?? [], $text));
        }
        $marker = "\n" . $text('COM_APPOINTMENTS_CLOSE_NOTE_UID') . ': ' . $uid;
        $payload = ['_type' => 'lead', 'lead_id' => Settings::id($lead, 'lead'), 'contact_id' => Settings::id($contact, 'cont'),
            'text' => rtrim(mb_substr(trim($body), 0, max(0, 5000 - mb_strlen($marker)))) . $marker,
            'date' => gmdate('Y-m-d\TH:i:s\Z', time()), 'is_complete' => false];
        if ($this->profile->taskUser !== '') {
            $payload['assigned_to'] = $this->profile->taskUser;
        }
        return $payload;
    }

    /**
     * Is this task read from Close the review task of exactly this booking? Its own ID, the booking's
     * lead and contact, and the booking UID in its text (task()) as a value of its own, not as part of
     * a longer one: no letter, digit or underscore next to it. Lead and contact alone would also accept
     * the review task of another booking of the same person.
     */
    public static function taskMatches(array $remote, string $id, string $lead, string $contact, string $uid): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $uid) === 1 && ($remote['id'] ?? '') === $id
            && ($remote['lead_id'] ?? '') === $lead && ($remote['contact_id'] ?? '') === $contact
            && is_string($remote['text'] ?? null)
            && preg_match('/(?<![A-Za-z0-9_])' . $uid . '(?![A-Za-z0-9_])/', $remote['text']) === 1;
    }

    /**
     * The booking note: one note per booking, updated in place on every change.
     *
     * @param \Closure(string): string $text translation of the component's language keys
     */
    public function note(array $booking, array $context, \Closure $text): array
    {
        $this->assertBooking($booking);
        $state = self::STATES[(int) $booking['state']];
        $answers = self::answers($booking);
        $zone = new \DateTimeZone($context['timezone'] ?? 'UTC');
        $lines = [];
        $line = static function (string $key, string $value) use (&$lines, $text): void {
            if ($value !== '') {
                $lines[] = $text($key) . ': ' . $value;
            }
        };
        $line('COM_APPOINTMENTS_CLOSE_NOTE_STATUS', $text(['pending' => 'COM_APPOINTMENTS_CLOSE_NOTE_STATE_PENDING',
            'confirmed' => 'COM_APPOINTMENTS_CLOSE_NOTE_STATE_CONFIRMED', 'cancelled' => 'COM_APPOINTMENTS_CLOSE_NOTE_STATE_CANCELLED'][$state]));
        foreach (['COM_APPOINTMENTS_CLOSE_NOTE_START' => 'start_utc', 'COM_APPOINTMENTS_CLOSE_NOTE_END' => 'end_utc'] as $key => $source) {
            $line($key, self::time($booking[$source])->setTimezone($zone)->format('Y-m-d H:i') . ' (' . $zone->getName() . ')');
        }
        $line('COM_APPOINTMENTS_CLOSE_NOTE_EVENTTYPE', (string) ($context['event_title'] ?? ''));
        $line('COM_APPOINTMENTS_CLOSE_NOTE_NAME', trim($booking['invitee_name']));
        $line('COM_APPOINTMENTS_CLOSE_NOTE_EMAIL', trim($booking['invitee_email']));
        $line('COM_APPOINTMENTS_CLOSE_NOTE_PHONE', trim((string) ($booking['invitee_phone'] ?? '')));
        foreach ($this->noteQuestions($booking) as $question) {
            $answer = self::flat($answers[$question] ?? '');
            $label = trim((string) ($context['labels'][$question] ?? ''));
            if ($answer !== '') {
                $lines[] = ($label !== '' ? $label : '#' . $question) . ': ' . $answer;
            }
        }
        $line('COM_APPOINTMENTS_CLOSE_NOTE_CAMPAIGN', $this->profile->campaign);
        $line('COM_APPOINTMENTS_CLOSE_NOTE_SOURCE', $this->profile->source);
        // The origin of this booking, also when the lead already had another one: always all lines,
        // "–" where nothing is known, so every note can be read the same way.
        if ($this->profile->utm) {
            $origin = $this->origin($booking);
            $line('COM_APPOINTMENTS_CLOSE_NOTE_ORIGIN', $text(self::ORIGIN_TEXTS[$origin['channel']]));
            $line('COM_APPOINTMENTS_CLOSE_NOTE_REFERRER', $origin['referrer'] !== '' ? $origin['referrer'] : '–');
            $line('COM_APPOINTMENTS_CLOSE_NOTE_LANDING', $origin['landing'] !== '' ? $origin['landing'] : '–');
            foreach ($this->utm($booking) as $parameter => $value) {
                $line(self::UTM_TEXTS[$parameter], $value !== '' ? $value : '–');
            }
        }
        $line('COM_APPOINTMENTS_CLOSE_NOTE_NEW_CONTACT', $text(!empty($context['contact_created'])
            ? 'COM_APPOINTMENTS_CLOSE_NOTE_YES' : 'COM_APPOINTMENTS_CLOSE_NOTE_NO'));
        // How the booking was assigned (match()). The e-mail address and telephone number the booking
        // person used are the lines above. Transfers recorded before the matching steps have none.
        $rule = (string) ($context['match_rule'] ?? '');
        if (isset(self::MATCH_TEXTS[$rule])) {
            $line('COM_APPOINTMENTS_CLOSE_NOTE_MATCH', $text(self::MATCH_TEXTS[$rule]));
        }
        $line('COM_APPOINTMENTS_CLOSE_NOTE_DUPLICATES', str_replace(',', ', ', (string) ($context['match_candidates'] ?? '')));
        if (array_key_exists('changes', $context)) {
            $lines[] = $text('COM_APPOINTMENTS_CLOSE_NOTE_CHANGES') . ':';
            foreach (self::changeLines($context['changes'], $context['labels'] ?? [], $text) as $change) {
                $lines[] = '- ' . $change;
            }
        }
        $line('COM_APPOINTMENTS_CLOSE_NOTE_UID', (string) $booking['uid']);
        $line('COM_APPOINTMENTS_CLOSE_NOTE_SEQUENCE', (string) (int) $booking['sequence']);
        $title = sprintf($text($state === 'cancelled' ? 'COM_APPOINTMENTS_CLOSE_NOTE_TITLE_CANCELLED'
            : 'COM_APPOINTMENTS_CLOSE_NOTE_TITLE'), (string) ($context['event_title'] ?? ''));
        return ['title' => mb_substr(trim($title), 0, 255), 'note' => implode("\n", $lines)];
    }

    /**
     * The questions whose answers the note lists, in this order: with "all answers" every answer of the
     * booking form as stored, else the selected note answers followed by the answers mapped to lead and
     * contact fields and by the 'Lead fields from answers'. Every answer that can go into a Close field is
     * therefore in the note, also when its field refused the value (leadValue()).
     *
     * @return list<int>
     */
    public function noteQuestions(array $booking): array
    {
        if ($this->profile->noteAll) {
            return array_values(array_map('intval', array_filter(array_keys(self::answers($booking)),
                static fn ($question): bool => ctype_digit((string) $question) && (int) $question > 0)));
        }
        return array_values(array_unique(array_map('intval', [...$this->profile->noteAnswers,
            ...array_keys($this->profile->answerFields), ...array_keys($this->profile->leadAnswers)])));
    }

    /** Optional custom activity for plans that offer it. */
    public function activity(array $booking, array $context): array
    {
        $this->assertBooking($booking);
        $values = ['uid' => $booking['uid'], 'sequence' => (string) (int) $booking['sequence'],
            'state' => self::STATES[(int) $booking['state']], 'source' => $this->profile->source,
            'start' => self::time($booking['start_utc'])->format('Y-m-d\TH:i:s\Z'),
            'end' => self::time($booking['end_utc'])->format('Y-m-d\TH:i:s\Z'),
            'event_type' => (string) ($context['event_title'] ?? ''), 'campaign' => $this->profile->campaign,
            'contact_created' => !empty($context['contact_created']) ? 'yes' : 'no',
            // match(): email, phone, name_company, domain, none, ambiguous_<step> or ambiguous_name_limit, and the possible duplicates.
            'matched_by' => (string) ($context['match_rule'] ?? ''),
            'duplicates' => str_replace(',', ', ', (string) ($context['match_candidates'] ?? '')),
            'start_local' => self::time($booking['start_utc'])->setTimezone(new \DateTimeZone($context['timezone'] ?? 'UTC'))
                ->format('Y-m-d H:i T')];
        $payload = ['custom_activity_type_id' => $this->profile->type, 'status' => 'published'];
        foreach ($this->profile->fields as $name => $field) {
            $payload['custom.' . $field] = $values[$name];
        }
        $answers = self::answers($booking);
        foreach ($this->profile->activityAnswers as $question => $field) {
            $answer = self::flat($answers[$question] ?? '');
            if ($answer === '') {
                continue;
            }
            if (isset($payload['custom.' . $field])) {
                throw new DeliveryException('blocked', 'field_conflict');
            }
            $payload['custom.' . $field] = $answer;
        }
        return $payload;
    }

    private function assertBooking(array $booking): void
    {
        if (!filter_var($booking['invitee_email'] ?? '', FILTER_VALIDATE_EMAIL)
            || !is_string($booking['invitee_name'] ?? null) || trim($booking['invitee_name']) === ''
            || !preg_match('/^[a-f0-9]{64}$/D', (string) ($booking['uid'] ?? ''))
            || !isset(self::STATES[(int) ($booking['state'] ?? -1)]) || !is_numeric($booking['state'] ?? null)) {
            throw new DeliveryException('blocked', 'booking_data');
        }
        self::time($booking['start_utc'] ?? '');
        self::time($booking['end_utc'] ?? '');
    }

    /**
     * A value as its lead field takes it: a list for a multi-value field, else one text. A choices
     * field keeps only its choices; a value without any choice is left out (null) and recorded in
     * $skipped, so a refused choice never blocks the booking. The note still carries every answer.
     */
    private function leadValue(string $field, mixed $value): string|array|null
    {
        if (!isset($this->leadFields[$field])) {
            throw new DeliveryException('blocked', 'lead_field');
        }
        $choices = $this->choices[$field] ?? null;
        if ($this->leadFields[$field]) {
            $values = array_values(array_map('strval', (array) $value));
            $kept = $choices === null ? $values : array_values(array_intersect($values, $choices));
            $refused = count($kept) < count($values);
        } else {
            $kept = self::flat($value);
            $refused = $choices !== null && $kept !== '' && !in_array($kept, $choices, true);
            $kept = $refused ? '' : $kept;
        }
        if ($refused) {
            $this->skipped[] = $field;
        }
        return $kept === [] || $kept === '' ? null : $kept;
    }

    private function first(array $answers, array $questions): string
    {
        foreach ($questions as $question) {
            $answer = mb_substr(self::flat($answers[$question] ?? ''), 0, 255);
            if ($answer !== '') {
                return $answer;
            }
        }
        return '';
    }

    private static function answers(array $booking): array
    {
        try {
            $answers = json_decode((string) (($booking['custom_fields'] ?? '') ?: '{}'), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new DeliveryException('blocked', 'booking_answers');
        }
        if (!is_array($answers)) {
            throw new DeliveryException('blocked', 'booking_answers');
        }
        foreach ($answers as $answer) {
            if (is_array($answer)) {
                foreach ($answer as $part) {
                    if (!is_scalar($part)) {
                        throw new DeliveryException('blocked', 'booking_answers');
                    }
                }
            } elseif (!is_scalar($answer) && $answer !== null) {
                throw new DeliveryException('blocked', 'booking_answers');
            }
        }
        return $answers;
    }

    private static function flat(mixed $answer): string
    {
        return trim(is_array($answer) ? implode(', ', array_map('strval', $answer)) : (string) $answer);
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new DeliveryException('blocked', 'booking_time');
        }
        return $date;
    }
}
