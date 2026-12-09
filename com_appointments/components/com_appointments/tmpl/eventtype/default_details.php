<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Advans\Component\Appointments\Administrator\Helper\BookingInput;
use Advans\Component\Appointments\Administrator\Helper\ConsentMode;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

defined('_JEXEC') or die;

/*
 * Step 2 of the booking page: the visitor's details for the chosen time, sent as one POST
 * form with the chosen time and time zone as hidden values. The information column shows
 * the chosen time and the way back to the times of its day.
 *
 * One field per row, each as wide as the form: first name, last name, e-mail, the telephone
 * for telephone appointments, the custom fields, the further guests, the captcha of the Global
 * Configuration (Default Captcha, when one is chosen) and, with a checkbox option of "Privacy",
 * the checkbox. Every required field carries the same mark after its
 * label (decorative: the control itself is required, and a required group of checkboxes
 * names the requirement in its legend for screen readers).
 *
 * A telephone field is one input group: the calling code before the number, as a choice
 * (select) or, with "Only the preselected calling code", as a fixed prefix with its flag.
 * The further guests are a text field of addresses separated by commas; the booking script
 * turns it into one chip per address (see booking.js), the server checks the list either way.
 */
$id = (int) $this->item->id;
$values = $this->inputData;
$value = fn (string $key) => $this->escape(is_scalar($values[$key] ?? '') ? (string) ($values[$key] ?? '') : '');
$errors = $this->errors;
$checkbox = ConsentMode::requiresCheckbox($this->consentMode);
// Focus the first invalid control in page order, not in the order the checks ran.
$order = array_merge(['first_name', 'last_name', 'email', 'phone'], array_map(static fn (array $field): string => 'field-' . (int) $field['id'], $this->fields), ['guests', 'consent']);
$firstError = current(array_intersect($order, array_keys($errors))) ?: null;
// Error wiring per field: the control is marked invalid and described by its message.
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' is-invalid' : '';
$aria = static function (string $key, string $describedBy = '') use ($errors, $firstError): string {
    $ids = trim($describedBy . (isset($errors[$key]) ? ' booking-' . $key . '-error' : ''));

    return (isset($errors[$key]) ? ' aria-invalid="true"' : '') . ($ids !== '' ? ' aria-describedby="' . $ids . '"' : '')
        . ($key === $firstError ? ' autofocus' : '');
};
$error = fn (string $key, mixed ...$args): string => isset($errors[$key])
    ? '<div id="booking-' . $key . '-error" class="invalid-feedback com-appointments-field-error">' . $this->escape($args === [] ? Text::_($errors[$key]) : Text::sprintf($errors[$key], ...$args)) . '</div>'
    : '';
$dialCode = function (mixed $raw): string {
    // A refused submission shows the visitor's own choice again, an explicitly empty one included;
    // the preselected code only applies to a field the visitor has not sent yet.
    if (is_array($raw) && array_key_exists('country', $raw)) {
        return is_string($raw['country']) ? $raw['country'] : '';
    }

    return $this->defaultDialCode;
};
$dialOptions = function (string $selected): string {
    $html = '<option value="">' . Text::_('COM_APPOINTMENTS_BOOKING_COUNTRY') . '</option>';

    foreach (BookingInput::DIAL_CODES as $code) {
        $html .= '<option value="' . $code . '"' . ($selected === $code ? ' selected' : '') . '>+' . $code . '</option>';
    }

    return $html;
};
/*
 * The calling code of a telephone field: a select of every code, or the fixed code as a prefix
 * with its flag and a hidden value. $country is the id of the select, $name its field name.
 */
$dialPrefix = function (string $country, string $name, string $selected, string $key, string $describedBy) use ($dialOptions, $invalid, $errors): string {
    if ($this->fixedDialCode !== '') {
        $flag = $this->dialFlag !== '' ? '<img class="com-appointments-tel-flag" src="' . $this->escape($this->dialFlag) . '" alt="" width="18" height="12">' : '';

        return '<span class="input-group-text com-appointments-tel-prefix" id="' . $country . '">' . $flag
            . '<span class="com-appointments-tel-code">+' . $this->escape($this->fixedDialCode) . '</span></span>'
            . '<input type="hidden" name="' . $name . '" value="' . $this->escape($this->fixedDialCode) . '">';
    }

    // A missing number is an error of the number alone: the (preselected) calling code stays unmarked.
    // An invalid number or one that does not fit its calling code marks both.
    $codeError = isset($errors[$key]) && $errors[$key] !== 'COM_APPOINTMENTS_BOOKING_ERROR_FIELD_REQUIRED';

    return '<label class="visually-hidden" for="' . $country . '">' . Text::_('COM_APPOINTMENTS_BOOKING_COUNTRY') . '</label>'
        . '<select class="form-select com-appointments-tel-country' . ($codeError ? $invalid($key) : '') . '" id="' . $country . '" name="' . $name . '" autocomplete="tel-country-code"'
        . ($codeError ? ' aria-invalid="true" aria-describedby="' . trim($describedBy . ' booking-' . $key . '-error') . '"' : '') . '>'
        . $dialOptions($selected) . '</select>';
};
$phone = is_array($values['phone'] ?? null) ? $values['phone'] : [];
$guestsOpen = $value('guests') !== '' || isset($errors['guests']);
$consentText = trim((string) $this->params->get('consent_text', '')) ?: Text::_('COM_APPOINTMENTS_BOOKING_CONSENT_TEXT');
$mark = '<span class="com-appointments-required" aria-hidden="true">*</span>';
$privacyAnchor = $this->privacyLink !== ''
    ? '<a class="com-appointments-privacy-link" href="' . $this->escape($this->privacyLink) . '" target="_blank" rel="noopener">' . Text::_('COM_APPOINTMENTS_BOOKING_PRIVACY_LINK') . '<span class="visually-hidden"> ' . Text::_('COM_APPOINTMENTS_BOOKING_NEW_WINDOW') . '</span></a>'
    : '';
$consentLabel = match ($this->consentMode) {
    ConsentMode::ACKNOWLEDGE => $privacyAnchor !== '' ? Text::sprintf('COM_APPOINTMENTS_BOOKING_ACKNOWLEDGE_LINK', $privacyAnchor) : Text::_('COM_APPOINTMENTS_BOOKING_ACKNOWLEDGE'),
    default => $privacyAnchor !== '' ? Text::sprintf('COM_APPOINTMENTS_BOOKING_CONSENT_LINK', $privacyAnchor) : Text::_('COM_APPOINTMENTS_BOOKING_CONSENT'),
};
$textField = function (string $key, string $label, string $type, string $autocomplete, int $maxlength) use ($value, $invalid, $aria, $error, $mark): string {
    return '<div class="com-appointments-field com-appointments-field-' . str_replace('_', '-', $key) . '">'
        . '<label class="form-label" for="booking-' . $key . '">' . Text::_($label) . $mark . '</label>'
        . '<input class="form-control' . $invalid($key) . '" id="booking-' . $key . '" type="' . $type . '" name="booking[' . $key . ']" maxlength="' . $maxlength . '" required autocomplete="' . $autocomplete . '" value="' . $value($key) . '"' . $aria($key) . '>'
        // The length message names the maximum of the field (BookingInput::NAME_PART_LENGTH, 255).
        . $error($key, $maxlength)
        . '</div>';
};
?>
<form id="appointment-details-form" method="post" action="<?php echo Route::_('index.php?option=com_appointments&task=booking.submit&id=' . $id); ?>" class="com-appointments-form com-appointments-booking" data-message-required="<?php echo $this->escape(Text::_('COM_APPOINTMENTS_BOOKING_ERROR_FIELD_REQUIRED')); ?>" data-message-email="<?php echo $this->escape(Text::_('COM_APPOINTMENTS_BOOKING_ERROR_EMAIL')); ?>">
    <section id="appointment-details" class="com-appointments-step com-appointments-step-details" aria-labelledby="appointment-step-title">
        <div class="com-appointments-fields">
            <?php echo $textField('first_name', 'COM_APPOINTMENTS_BOOKING_FIRST_NAME', 'text', 'given-name', BookingInput::NAME_PART_LENGTH); ?>
            <?php echo $textField('last_name', 'COM_APPOINTMENTS_BOOKING_LAST_NAME', 'text', 'family-name', BookingInput::NAME_PART_LENGTH); ?>
            <?php echo $textField('email', 'COM_APPOINTMENTS_BOOKING_EMAIL', 'email', 'email', 255); ?>
            <?php if ($this->phoneRequired) : ?>
                <div class="com-appointments-field com-appointments-field-phone">
                    <label class="form-label" for="booking-phone"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_PHONE') . $mark; ?></label>
                    <div class="input-group com-appointments-tel<?php echo $this->fixedDialCode !== '' ? ' com-appointments-tel-fixed' : ''; ?><?php echo $invalid('phone'); ?>">
                        <?php echo $dialPrefix('booking-phone-country', 'booking[phone][country]', $dialCode($phone), 'phone', ''); ?>
                        <input class="form-control com-appointments-tel-number<?php echo $invalid('phone'); ?>" id="booking-phone" type="tel" name="booking[phone][number]" maxlength="40" required autocomplete="tel-national" inputmode="tel" value="<?php echo $this->escape(is_string($phone['number'] ?? null) ? $phone['number'] : ''); ?>"<?php echo $aria('phone', ($this->fixedDialCode !== '' ? 'booking-phone-country ' : '') . 'booking-phone-desc'); ?>>
                    </div>
                    <div id="booking-phone-desc" class="form-text com-appointments-field-description"><?php echo Text::_($this->item->location_type === 'phone_host_calls'
                        ? ($this->fixedDialCode !== '' ? 'COM_APPOINTMENTS_BOOKING_PHONE_DESC_HOST_FIXED' : 'COM_APPOINTMENTS_BOOKING_PHONE_DESC_HOST')
                        : ($this->fixedDialCode !== '' ? 'COM_APPOINTMENTS_BOOKING_PHONE_DESC_INVITEE_FIXED' : 'COM_APPOINTMENTS_BOOKING_PHONE_DESC_INVITEE')); ?></div>
                    <?php echo $error('phone'); ?>
                </div>
            <?php endif; ?>
            <?php foreach ($this->fields as $field) : ?>
                <?php
                $fieldId = (int) $field['id'];
                $key = 'field-' . $fieldId;
                $name = 'booking[fields][' . $fieldId . ']';
                $raw = $values['fields'][$fieldId] ?? '';
                $textValue = $this->escape(is_scalar($raw) ? (string) $raw : '');
                $required = (int) $field['required'] === 1 ? ' required' : '';
                $options = json_decode((string) ($field['options'] ?? '[]'), true) ?: [];
                $fieldDescription = $field['description'] ? 'booking-desc-' . $fieldId : '';
                $descriptionHtml = $fieldDescription !== '' ? '<div id="' . $fieldDescription . '" class="form-text com-appointments-field-description">' . $this->escape($field['description']) . '</div>' : '';
                $labelText = $this->escape($field['label']) . ($required ? $mark : '');
                // A text field's own maximum (BookingInput::maxLength()) is named below the field;
                // the booking script turns the text into «N characters left» while typing.
                $maxLength = BookingInput::maxLength($field);
                $counter = (int) ($field['max_length'] ?? 0) > 0 && $maxLength > 0 ? 'booking-field-' . $fieldId . '-count' : '';
                $describedBy = trim($fieldDescription . ' ' . $counter);
                // The value of a prefill link this text field takes (company or title, see booking.js).
                $prefill = in_array($field['type'], ['text', 'textarea'], true) && in_array($field['prefill_key'] ?? '', ['company', 'title'], true)
                    ? ' data-appointments-prefill="' . $field['prefill_key'] . '"' : '';
                ?>
                <?php if (in_array($field['type'], ['radio', 'checkboxes'], true)) : ?>
                    <fieldset class="com-appointments-field com-appointments-field-group" id="booking-field-<?php echo $fieldId; ?>"<?php echo trim($fieldDescription . (isset($errors[$key]) ? ' booking-' . $key . '-error' : '')) !== '' ? ' aria-describedby="' . trim($fieldDescription . (isset($errors[$key]) ? ' booking-' . $key . '-error' : '')) . '"' : ''; ?>>
                        <legend class="form-label"><?php echo $labelText; ?><?php if ($required && $field['type'] === 'checkboxes') : ?><span class="visually-hidden"> <?php echo Text::_('COM_APPOINTMENTS_BOOKING_REQUIRED_CHOICE'); ?></span><?php endif; ?></legend>
                        <?php echo $descriptionHtml; ?>
                        <?php foreach (array_values($options) as $index => $choice) : ?>
                            <div class="form-check">
                                <input class="form-check-input<?php echo $invalid($key); ?>" id="booking-field-<?php echo $fieldId; ?>-<?php echo (int) $index; ?>" type="<?php echo $field['type'] === 'radio' ? 'radio' : 'checkbox'; ?>" name="<?php echo $name . ($field['type'] === 'checkboxes' ? '[]' : ''); ?>" value="<?php echo $this->escape($choice); ?>"<?php echo $field['type'] === 'radio' ? $required : ''; ?><?php echo (is_array($raw) ? in_array($choice, $raw, true) : $raw === $choice) ? ' checked' : ''; ?><?php echo isset($errors[$key]) ? ' aria-invalid="true"' : ''; ?><?php echo $index === 0 && $firstError === $key ? ' autofocus' : ''; ?>>
                                <label class="form-check-label" for="booking-field-<?php echo $fieldId; ?>-<?php echo (int) $index; ?>"><?php echo $this->escape($choice); ?></label>
                            </div>
                        <?php endforeach; ?>
                        <?php echo $error($key); ?>
                    </fieldset>
                <?php elseif ($field['type'] === 'checkbox') : ?>
                    <div class="com-appointments-field">
                        <div class="form-check">
                            <input class="form-check-input<?php echo $invalid($key); ?>" id="booking-field-<?php echo $fieldId; ?>" type="checkbox" name="<?php echo $name; ?>" value="1"<?php echo $required; ?><?php echo $raw === '1' ? ' checked' : ''; ?><?php echo $aria($key, $fieldDescription); ?>>
                            <label class="form-check-label" for="booking-field-<?php echo $fieldId; ?>"><?php echo $labelText; ?></label>
                            <?php echo $descriptionHtml; ?>
                            <?php echo $error($key); ?>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="com-appointments-field">
                        <label class="form-label" for="booking-field-<?php echo $fieldId; ?>"><?php echo $labelText; ?></label>
                        <?php if ($field['type'] === 'textarea') : ?>
                            <textarea class="form-control<?php echo $invalid($key); ?>" id="booking-field-<?php echo $fieldId; ?>" name="<?php echo $name; ?>" maxlength="<?php echo $maxLength; ?>"<?php echo $required; ?><?php echo $prefill; ?><?php echo $aria($key, $describedBy); ?>><?php echo $textValue; ?></textarea>
                        <?php elseif ($field['type'] === 'tel') : ?>
                            <div class="input-group com-appointments-tel<?php echo $this->fixedDialCode !== '' ? ' com-appointments-tel-fixed' : ''; ?><?php echo $invalid($key); ?>">
                                <?php echo $dialPrefix('booking-country-' . $fieldId, $name . '[country]', $dialCode($raw), $key, $fieldDescription); ?>
                                <input class="form-control com-appointments-tel-number<?php echo $invalid($key); ?>" id="booking-field-<?php echo $fieldId; ?>" type="tel" name="<?php echo $name; ?>[number]" maxlength="40" autocomplete="tel-national" inputmode="tel" value="<?php echo $this->escape(is_array($raw) && is_string($raw['number'] ?? null) ? $raw['number'] : ''); ?>"<?php echo $required; ?><?php echo $aria($key, trim(($this->fixedDialCode !== '' ? 'booking-country-' . $fieldId . ' ' : '') . $fieldDescription)); ?>>
                            </div>
                            <?php echo $descriptionHtml; ?>
                        <?php else : ?>
                            <?php $type = in_array($field['type'], ['text', 'number', 'email', 'url', 'date'], true) ? $field['type'] : 'text'; ?>
                            <input class="form-control<?php echo $invalid($key); ?>" id="booking-field-<?php echo $fieldId; ?>" type="<?php echo $type; ?>" name="<?php echo $name; ?>" maxlength="<?php echo $type === 'text' ? $maxLength : 255; ?>" value="<?php echo $textValue; ?>"<?php echo $type === 'number' ? ' step="any"' : ''; ?><?php echo $required; ?><?php echo $prefill; ?><?php echo $aria($key, $type === 'text' ? $describedBy : $fieldDescription); ?>>
                        <?php endif; ?>
                        <?php if ($field['type'] !== 'tel') : ?>
                            <?php echo $descriptionHtml; ?>
                        <?php endif; ?>
                        <?php if ($counter !== '') : ?>
                            <p id="<?php echo $counter; ?>" class="form-text com-appointments-field-count" data-appointments-count="<?php echo $maxLength; ?>" data-left="<?php echo $this->escape(Text::_('COM_APPOINTMENTS_BOOKING_FIELD_LEFT')); ?>"><?php echo Text::sprintf('COM_APPOINTMENTS_BOOKING_FIELD_MAX', $maxLength); ?></p>
                        <?php endif; ?>
                        <?php echo $error($key, $maxLength); ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($this->maxGuests > 0) : ?>
            <details class="com-appointments-guests"<?php echo $guestsOpen ? ' open' : ''; ?>>
                <summary class="com-appointments-guests-toggle"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_GUESTS_ADD'); ?></summary>
                <div class="com-appointments-field com-appointments-field-guests">
                    <label class="form-label" for="booking-guests"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_GUESTS'); ?></label>
                    <textarea class="form-control<?php echo $invalid('guests'); ?>" id="booking-guests" name="booking[guests]" maxlength="<?php echo max(3000, 256 * $this->maxGuests); ?>" rows="2" data-appointments-guests data-max="<?php echo $this->maxGuests; ?>" data-remove="<?php echo $this->escape(Text::_('COM_APPOINTMENTS_BOOKING_GUEST_REMOVE')); ?>" data-invalid="<?php echo $this->escape(Text::_('COM_APPOINTMENTS_BOOKING_GUEST_INVALID')); ?>" data-hint="<?php echo $this->escape(Text::sprintf('COM_APPOINTMENTS_BOOKING_GUESTS_HINT_JS', $this->maxGuests)); ?>"<?php echo $aria('guests', 'booking-guests-hint'); ?>><?php echo $value('guests'); ?></textarea>
                    <div id="booking-guests-hint" class="form-text com-appointments-field-description"><?php echo Text::sprintf('COM_APPOINTMENTS_BOOKING_GUESTS_HINT', $this->maxGuests); ?></div>
                    <?php echo $error('guests', $this->maxGuests); ?>
                </div>
            </details>
        <?php endif; ?>
        <?php if ($this->captchaHtml !== null) : ?>
            <?php // The Default Captcha of the Global Configuration. The group is named by its visible
                  // label, so assistive technology announces the widget as this form's security check. ?>
            <div class="com-appointments-field com-appointments-captcha" role="group" aria-labelledby="booking-captcha-label" data-appointments-captcha>
                <div id="booking-captcha-label" class="form-label"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_CAPTCHA_LABEL'); ?></div>
                <?php if ($this->captchaHtml === '') : ?>
                    <p class="com-appointments-captcha-unavailable" role="alert"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_CAPTCHA_UNAVAILABLE'); ?></p>
                <?php else : ?>
                    <?php echo $this->captchaHtml; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="com-appointments-honeypot" aria-hidden="true">
            <label for="booking-website"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_WEBSITE'); ?></label>
            <input id="booking-website" name="website" tabindex="-1" autocomplete="off">
        </div>
        <?php if ($checkbox) : ?>
            <div class="com-appointments-field com-appointments-privacy">
                <div class="form-check com-appointments-consent">
                    <input class="form-check-input<?php echo $invalid('consent'); ?>" id="booking-consent" type="checkbox" name="consent" value="1" required<?php echo $aria('consent', 'booking-consent-text'); ?>>
                    <label class="form-check-label" for="booking-consent"><?php echo $consentLabel . $mark; ?></label>
                    <?php echo $error('consent'); ?>
                </div>
                <p id="booking-consent-text" class="form-text com-appointments-consent-text"><?php echo $this->escape($consentText); ?> <?php echo Text::_('COM_APPOINTMENTS_BOOKING_ERASURE_NOTICE'); ?></p>
            </div>
        <?php endif; ?>
        <input type="hidden" name="booking[start]" value="<?php echo $this->escape($this->selected->format('Y-m-d H:i:s')); ?>">
        <input type="hidden" name="booking[timezone]" value="<?php echo $this->escape($this->zone->getName()); ?>">
        <input type="hidden" name="booking[clock]" value="<?php echo $this->escape($this->clock); ?>">
        <?php if ($checkbox) : ?>
            <input type="hidden" name="consent_version" value="<?php echo $this->escape($this->consentVersion); ?>">
        <?php endif; ?>
        <input type="hidden" name="rendered_at" value="<?php echo $this->renderedAt; ?>">
        <input type="hidden" name="form_signature" value="<?php echo $this->formSignature; ?>">
        <?php echo HTMLHelper::_('form.token'); ?>
        <div class="com-appointments-actions">
            <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_APPOINTMENTS_BOOKING_SUBMIT'); ?></button>
        </div>
    </section>
</form>
