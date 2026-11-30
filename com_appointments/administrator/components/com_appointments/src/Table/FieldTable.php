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
}
