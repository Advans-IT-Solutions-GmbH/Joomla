<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Table;

use Advans\Component\Appointments\Administrator\Helper\BookingInput;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;

defined('_JEXEC') or die;

class FieldTable extends Table
{
    /** The values of a prefill link a custom field may take ('' for none), see README «Prefill link». */
    public const PREFILL_KEYS = ['', 'company', 'title'];

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__appointments_fields', 'id', $db);
    }

    public function check(): bool
    {
        $this->label = trim((string) $this->label);

        if ($this->label === '' || (int) $this->eventtype_id < 1
            || !in_array($this->type, ['text', 'textarea', 'number', 'tel', 'email', 'url', 'radio', 'checkboxes', 'checkbox', 'date'], true)) {
            $this->setError(Text::_('COM_APPOINTMENTS_FIELD_ERROR_REQUIRED'));

            return false;
        }

        // «Maximum characters»: 0 keeps the type's limit, otherwise 1 up to that limit. Only text
        // fields have one; for every other type the value is reset to 0.
        $limit = BookingInput::TEXT_LENGTH[$this->type] ?? 0;
        $maxLength = filter_var($this->max_length ?? 0, FILTER_VALIDATE_INT);

        if ($limit > 0 && ($maxLength === false || $maxLength < 0 || $maxLength > $limit)) {
            $this->setError(Text::sprintf('COM_APPOINTMENTS_FIELD_ERROR_MAX_LENGTH', $limit));

            return false;
        }

        $this->max_length = $limit > 0 ? $maxLength : 0;

        // «Prefill link»: the value «company» or «title» of a prefill link, for a text or textarea
        // field only, one field per value and event type. Other types are reset to none.
        $prefill = (string) ($this->prefill_key ?? '');

        if (!in_array($prefill, self::PREFILL_KEYS, true)) {
            $this->setError(Text::_('COM_APPOINTMENTS_FIELD_ERROR_PREFILL'));

            return false;
        }

        $prefill = in_array($this->type, ['text', 'textarea'], true) ? $prefill : '';

        $taken = $prefill !== '' ? $this->prefillTaken($prefill) : 0;

        if ($taken > 0) {
            $this->setError(Text::sprintf('COM_APPOINTMENTS_FIELD_ERROR_PREFILL_TAKEN', $taken));

            return false;
        }

        $this->prefill_key = $prefill;

        $options = json_decode((string) $this->options, true);

        if (!is_array($options) || !array_is_list($options)
            || count(array_filter($options, static fn ($value) => !is_string($value) || trim($value) === '')) > 0
            || (in_array($this->type, ['radio', 'checkboxes'], true) && $options === [])) {
            $this->setError(Text::_('COM_APPOINTMENTS_FIELD_ERROR_OPTIONS'));

            return false;
        }

        return true;
    }

    /**
     * Stores the field. One field per event type holds a value of a prefill link, and check() tells
     * the operator so, but two saves at the same moment both pass check(). A store that makes this
     * field a holder (a value on a field that is not in the trash) therefore locks the row of its
     * event type, tests again under that lock and writes in the same transaction, so only one of
     * two such saves stores the value. A field that already holds its value in the database (a
     * change of its order or label) makes no new holder and is stored without the test.
     *
     * Only the row of the event type is locked. The fields are read without a lock, after that lock
     * was taken and as the first plain reads of the transaction, so they show what other saves have
     * committed. A locking read of the fields would lock ranges of their index: two saves for
     * different event types could then each hold a range the other inserts into, and one of them
     * would fail without any conflict.
     */
    public function store($updateNulls = false)
    {
        $prefill = (string) ($this->prefill_key ?? '');

        if ($prefill === '' || (int) $this->published < 0) {
            return parent::store($updateNulls);
        }

        $db = $this->getDatabase();
        $db->transactionStart();

        try {
            if ($this->lockEventTypes([(int) $this->eventtype_id]) === []) {
                $db->transactionRollback();
                $this->setError(Text::_('COM_APPOINTMENTS_FIELD_ERROR_REQUIRED'));

                return false;
            }

            $taken = $this->holdsPrefill($prefill) ? 0 : $this->prefillTaken($prefill);

            if ($taken > 0) {
                $db->transactionRollback();
                $this->setError(Text::sprintf('COM_APPOINTMENTS_FIELD_ERROR_PREFILL_TAKEN', $taken));

                return false;
            }

            if (!parent::store($updateNulls)) {
                $db->transactionRollback();

                return false;
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        return true;
    }

    /**
     * Publishes, unpublishes or trashes fields from the list. Taking a field out of the trash makes
     * it a holder of its prefill value again, without check(): when another field of the event type
     * took the value meanwhile, or two fields of one request share it, nothing is changed and the
     * operator is told which field holds the value. The rows of the event types of the selected
     * fields are locked for the test and the write, in the order of their IDs like everywhere else,
     * so a save at the same moment cannot slip in between and bookings and fields of other event
     * types are not held up. Ranges of fields are not locked (see store()), only the rows of the
     * selected fields by their IDs. These are read again under the locks: when one of them
     * moved to another event type meanwhile, the locks are taken anew for the event types found, and
     * after two such rounds for all of them. A move into the trash needs no test.
     *
     * @throws \RuntimeException When a field would take a prefill value another field holds. The list
     *                           controller shows the message; a returned false would be reported
     *                           there as a success for «unpublish».
     */
    public function publish($pks = null, $state = 1, $userId = 0)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($pks ?? [])), static fn (int $id): bool => $id > 0)));

        if ($ids === [] && (int) $this->id > 0) {
            $ids = [(int) $this->id];
        }

        if ((int) $state < 0 || $ids === []) {
            return parent::publish($pks, $state, $userId);
        }

        $db = $this->getDatabase();
        // Read before the transaction: inside it, the first plain read must come after the locks.
        // $ids are from here on the fields that exist.
        $eventtypes = $this->eventTypesOf($ids, false);

        if ($ids === []) {
            return parent::publish($pks, $state, $userId);
        }

        $db->transactionStart();

        try {
            for ($round = 0; ; $round++) {
                $this->lockEventTypes($round < 2 ? $eventtypes : null);
                // The rows of the selected fields are locked by their IDs until the write: a save that
                // moves one of them to another event type waits, so the event types found here are
                // the ones the fields are restored in.
                $current = $this->eventTypesOf($ids, true);

                if ($round === 2 || array_diff($current, $eventtypes) === []) {
                    break;
                }

                $db->transactionRollback();
                $db->transactionStart();
                $eventtypes = $current;
            }

            $rows = [];

            if ($ids === []) {
                $db->transactionRollback();

                return parent::publish($pks, $state, $userId);
            }

            if ($current !== []) {
                $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
                $query->select($db->quoteName(['id', 'eventtype_id', 'prefill_key', 'published']))->from($db->quoteName('#__appointments_fields'))
                    ->where($db->quoteName('eventtype_id') . ' IN (' . implode(',', $current) . ')')
                    ->where($db->quoteName('prefill_key') . ' <> ' . $db->quote(''))
                    ->order($db->quoteName('id'));
                $rows = $db->setQuery($query)->loadAssocList() ?: [];
            }

            $holders = [];
            $restored = [];

            foreach ($rows as $row) {
                $slot = (int) $row['eventtype_id'] . ':' . $row['prefill_key'];

                if ((int) $row['published'] >= 0) {
                    $holders[$slot] ??= (int) $row['id'];
                } elseif (in_array((int) $row['id'], $ids, true)) {
                    $restored[] = [$slot, (int) $row['id']];
                }
            }

            foreach ($restored as [$slot, $id]) {
                if (isset($holders[$slot])) {
                    throw new \RuntimeException(Text::sprintf('COM_APPOINTMENTS_FIELD_ERROR_PREFILL_TAKEN', $holders[$slot]));
                }

                $holders[$slot] = $id;
            }

            if (!parent::publish($pks, $state, $userId)) {
                $db->transactionRollback();

                return false;
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        return true;
    }

    /**
     * The ID of another field of the same event type that already takes this value of a prefill link,
     * 0 for none. A field in the trash (published -2) no longer counts.
     */
    private function prefillTaken(string $prefill): int
    {
        $db = $this->getDatabase();
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName('id'))->from($db->quoteName('#__appointments_fields'))
            ->where($db->quoteName('eventtype_id') . ' = ' . (int) $this->eventtype_id)
            ->where($db->quoteName('prefill_key') . ' = ' . $db->quote($prefill))
            ->where($db->quoteName('id') . ' <> ' . (int) $this->id)
            ->where($db->quoteName('published') . ' >= 0')
            ->order($db->quoteName('id'))
            ->setLimit(1);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * Whether the stored row of this field already holds this prefill value for the same event type
     * and is not in the trash. Read under the lock of store().
     */
    private function holdsPrefill(string $prefill): bool
    {
        if ((int) $this->id < 1) {
            return false;
        }

        $db = $this->getDatabase();
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName('id'))->from($db->quoteName('#__appointments_fields'))
            ->where($db->quoteName('id') . ' = ' . (int) $this->id)
            ->where($db->quoteName('eventtype_id') . ' = ' . (int) $this->eventtype_id)
            ->where($db->quoteName('prefill_key') . ' = ' . $db->quote($prefill))
            ->where($db->quoteName('published') . ' >= 0');

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    /**
     * The IDs of the event types the given fields belong to, in ascending order. $ids is narrowed
     * to the fields that exist. $lock locks their rows by their IDs until the transaction ends.
     *
     * @param   int[]  $ids  IDs of fields, at least one.
     *
     * @return  int[]
     */
    private function eventTypesOf(array &$ids, bool $lock): array
    {
        $db = $this->getDatabase();
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName(['id', 'eventtype_id']))->from($db->quoteName('#__appointments_fields'))
            ->where($db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')')
            ->order($db->quoteName('id'));
        $rows = $db->setQuery($lock ? (string) $query . ' FOR UPDATE' : $query)->loadAssocList() ?: [];
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $eventtypes = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['eventtype_id'], $rows)));
        sort($eventtypes);

        return $eventtypes;
    }

    /**
     * Locks the rows of the given event types, or of all of them (null), until the transaction ends,
     * in the order of their IDs. Every writer of a prefill value takes this lock first, which is what
     * makes «one field per value and event type» hold for writes at the same moment.
     *
     * @param   int[]|null  $ids  IDs of event types, null for all.
     *
     * @return  int[]  The IDs of the locked rows: empty when none of the event types exists.
     */
    private function lockEventTypes(?array $ids = null): array
    {
        $ids = $ids === null ? null : array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0);

        if ($ids === []) {
            return [];
        }

        $db = $this->getDatabase();
        $query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
        $query->select($db->quoteName('id'))->from($db->quoteName('#__appointments_eventtypes'))->order($db->quoteName('id'));

        if ($ids !== null) {
            $query->where($db->quoteName('id') . ' IN (' . implode(',', $ids) . ')');
        }

        return array_map('intval', $db->setQuery((string) $query . ' FOR UPDATE')->loadColumn() ?: []);
    }
}
