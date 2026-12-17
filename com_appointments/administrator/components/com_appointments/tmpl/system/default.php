<?php
/**
 * @package     Appointments Component
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

defined('_JEXEC') or die;
?>
<p><?php echo Text::_('COM_APPOINTMENTS_SYSTEM_DESC'); ?></p>
<form action="<?php echo Route::_('index.php?option=com_appointments&view=system'); ?>" method="post">
    <input type="hidden" name="probe" value="1">
    <?php echo HTMLHelper::_('form.token'); ?>
    <p><button class="btn btn-secondary" type="submit"><?php echo Text::_('COM_APPOINTMENTS_TEAM_F_SYSTEM_PROBE_RUN'); ?></button></p>
</form>
<div class="table-responsive">
<table class="table">
    <caption><?php echo Text::_('COM_APPOINTMENTS_SYSTEM_TITLE'); ?></caption>
    <thead><tr><th scope="col"><?php echo Text::_('COM_APPOINTMENTS_SYSTEM_CHECK'); ?></th><th scope="col"><?php echo Text::_('JSTATUS'); ?></th><th scope="col"><?php echo Text::_('COM_APPOINTMENTS_SYSTEM_VALUE'); ?></th></tr></thead>
    <tbody>
        <?php foreach ($this->checks as $check) : ?>
            <tr><th scope="row"><?php echo Text::_($check['label']); ?></th>
                <?php $error = !$check['ok'] && ($check['severity'] ?? '') === 'error'; ?>
                <td class="<?php echo $check['ok'] ? 'text-success' : ($error ? 'text-danger fw-bold' : 'text-warning'); ?>"><?php echo Text::_($check['ok'] ? 'COM_APPOINTMENTS_SYSTEM_OK' : ($error ? 'COM_APPOINTMENTS_SYSTEM_ERROR' : 'COM_APPOINTMENTS_SYSTEM_ATTENTION')); ?></td>
                <td><?php echo $this->escape((string) $check['value']); ?>
                    <?php if (!$check['ok'] && !empty($check['remedy'])) : ?>
                        <br><small><?php echo Text::_($check['remedy']); ?></small>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if ($this->serverKey !== null) : ?>
<section class="com-appointments-server-key" aria-labelledby="com-appointments-server-key-title">
    <h2 id="com-appointments-server-key-title"><?php echo Text::_('COM_APPOINTMENTS_SERVER_KEY_TITLE'); ?></h2>
    <?php if ($this->serverKey['changing']) : ?>
        <p><?php echo Text::sprintf('COM_APPOINTMENTS_SERVER_KEY_CHANGING_DESC', HTMLHelper::_('date', $this->serverKey['since'], Text::_('DATE_FORMAT_LC5'))); ?></p>
        <?php if ($this->serverKey['feeds'] > 0) : ?>
            <p><?php echo Text::sprintf('COM_APPOINTMENTS_SERVER_KEY_CHANGING_FEEDS', $this->serverKey['feeds']); ?></p>
        <?php endif; ?>
    <?php else : ?>
        <p><?php echo Text::_($this->serverKey['own'] ? 'COM_APPOINTMENTS_SERVER_KEY_OWN_DESC' : 'COM_APPOINTMENTS_SERVER_KEY_SITE_DESC'); ?></p>
        <p><?php echo Text::_('COM_APPOINTMENTS_SERVER_KEY_EFFECT'); ?></p>
    <?php endif; ?>
    <?php if ($this->serverKey['obstacles'] !== []) : ?>
        <div class="alert alert-warning">
            <p><?php echo Text::_('COM_APPOINTMENTS_SERVER_KEY_ERROR_NOT_READY'); ?></p>
            <ul>
                <?php foreach ($this->serverKey['obstacles'] as $obstacle) : ?>
                    <li><?php echo Text::_($obstacle); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php else : ?>
        <form action="<?php echo Route::_('index.php?option=com_appointments'); ?>" method="post">
            <input type="hidden" name="task" value="serverkey.<?php echo $this->serverKey['changing'] ? 'finish' : 'start'; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="confirm" value="1" id="com-appointments-server-key-confirm" required>
                <label class="form-check-label" for="com-appointments-server-key-confirm"><?php echo Text::_($this->serverKey['changing'] ? 'COM_APPOINTMENTS_SERVER_KEY_CONFIRM_FINISH' : 'COM_APPOINTMENTS_SERVER_KEY_CONFIRM_START'); ?></label>
            </div>
            <button class="btn btn-primary" type="submit"><?php echo Text::_($this->serverKey['changing'] ? 'COM_APPOINTMENTS_SERVER_KEY_FINISH' : ($this->serverKey['own'] ? 'COM_APPOINTMENTS_SERVER_KEY_CHANGE' : 'COM_APPOINTMENTS_SERVER_KEY_START')); ?></button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
