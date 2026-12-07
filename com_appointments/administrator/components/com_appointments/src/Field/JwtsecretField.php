<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Component\Appointments\Administrator\Field;

use Advans\Component\Appointments\Administrator\Helper\KeyProvider;
use Advans\Component\Appointments\Administrator\Helper\OptionSecretCipher;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

defined('_JEXEC') or die;

/**
 * The Jitsi JWT signing secret in the component options: a masked, always empty input plus the
 * status of the stored secret, like the Close API key of an event type (ClosekeyField). The stored
 * secret is never rendered. An empty submit keeps it, a new value replaces it, the checkbox deletes
 * it. filter() turns the submitted value into the value to store, sealed with a key derived from the
 * site secret (OptionSecretCipher); the delete checkbox is no form field, so it is never stored. The
 * field name contains "secret", so Joomla's debug console redacts the submitted value as well.
 */
class JwtsecretField extends FormField
{
    protected $type = 'Jwtsecret';

    /** The option this field stores, also the subkey of its seal. */
    public const OPTION = 'conference_jitsi_jwt_secret';

    /** Request key of the delete checkbox, next to the field in the same form control. */
    public const DELETE = 'conference_jitsi_jwt_secret_delete';

    /** Bytes kept free in the parameter column for what the filters of the other options may add. */
    private const RESERVE = 1024;

    protected function getInput()
    {
        $stored = self::stored();

        if ($stored === '') {
            $state = '<div class="alert alert-info">' . Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_NONE') . '</div>';
        } elseif ((self::cipher()?->reveal(self::OPTION, $stored) ?? '') !== '') {
            $state = '<div class="alert alert-success">' . Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_STORED') . '</div>';
        } else {
            $state = '<div class="alert alert-warning">' . Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_UNREADABLE') . '</div>';
        }

        $id = htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8');
        // The value attribute is always empty: the stored secret never reaches the browser.
        $html = '<div class="com-appointments-jwt-secret" id="' . $id . '-state" role="status">' . $state . '</div>'
            . '<input type="password" name="' . htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8') . '" id="' . $id . '" value=""'
            . ' class="form-control" autocomplete="new-password" spellcheck="false" autocapitalize="off" autocorrect="off"'
            . ' maxlength="' . OptionSecretCipher::MAX_LENGTH . '" aria-describedby="' . $id . '-state ' . $id . '-desc">';

        if ($stored !== '') {
            $html .= '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="'
                . htmlspecialchars($this->formControl, ENT_QUOTES, 'UTF-8') . '[' . self::DELETE . ']" id="' . $id . '_delete" value="1">'
                . '<label class="form-check-label" for="' . $id . '_delete">' . Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_DELETE') . '</label></div>';
        }

        return $html;
    }

    /**
     * The value to store for the submitted form (OptionSecretCipher::store()): the checkbox deletes, a
     * new value replaces, an empty submit keeps. A new value that cannot be sealed (too long, or a site
     * without site secret, never on a working Joomla site) keeps the stored value and tells the operator.
     * So does a sealed value with which the submitted options would no longer fit their database
     * column (OptionSecretCipher::choose()): a long clear secret from before sealing grows when the
     * empty submit seals it, and the database would refuse the save or cut the parameters off. When
     * the options would not fit with the stored value either, the new one is kept if they fit with
     * it; a save that fits in no way is refused by validate().
     */
    public function filter($value, $group = null, ?Registry $input = null)
    {
        $stored = self::stored();
        $delete = (string) ($input?->get(self::DELETE, '') ?? '') === '1';

        if ($delete) {
            return '';
        }

        $cipher = self::cipher();

        try {
            if ($cipher === null) {
                throw new \InvalidArgumentException('No site secret to seal the option with.');
            }

            $sealed = $cipher->store(self::OPTION, is_string($value) ? $value : '', false, $stored);
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_NOT_SAVED'), 'warning');

            return $stored;
        }

        $kept = $sealed === $stored ? $sealed
            : OptionSecretCipher::choose(self::parameters($input, ''), self::OPTION, $sealed, $stored, self::RESERVE);

        if ($kept !== $sealed) {
            Factory::getApplication()->enqueueMessage(Text::_('COM_APPOINTMENTS_CONFERENCE_JWT_SECRET_TOO_LARGE'), 'warning');
        }

        return $kept;
    }

    /**
     * Refuses a save whose options would not fit their database column, whichever value filter()
     * kept for the secret: the form is shown again with a message and nothing is written, instead
     * of a save the database refuses or cuts off. $value and $input are the filtered values, as
     * they would be stored.
     */
    public function validate($value, $group = null, ?Registry $input = null)
    {
        $valid = parent::validate($value, $group, $input);

        if ($valid === true && !OptionSecretCipher::fits(self::parameters($input, is_string($value) ? $value : ''))) {
            return new \UnexpectedValueException(Text::_('COM_APPOINTMENTS_CONFERENCE_OPTIONS_TOO_LARGE'));
        }

        return $valid;
    }

    /**
     * The parameters this submit stores, with $value for the secret: every submitted option. The
     * permissions and the delete checkbox are submitted with the options but are not stored with
     * them. The other values are taken as submitted, before their own filters: what a filter may
     * add to a value (a scheme before an address) is covered by RESERVE.
     *
     * @return  array<string, mixed>
     */
    private static function parameters(?Registry $input, string $value): array
    {
        $parameters = $input?->toArray() ?? [];
        unset($parameters['rules'], $parameters[self::DELETE]);
        $parameters[self::OPTION] = $value;

        return $parameters;
    }

    private static function stored(): string
    {
        return (string) ComponentHelper::getParams('com_appointments')->get(self::OPTION, '');
    }

    private static function cipher(): ?OptionSecretCipher
    {
        try {
            return new OptionSecretCipher(new KeyProvider((string) Factory::getApplication()->get('secret', '')));
        } catch (\Throwable $e) {
            return null;
        }
    }
}
