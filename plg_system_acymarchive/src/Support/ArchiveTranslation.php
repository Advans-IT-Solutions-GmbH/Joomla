<?php
/**
 * @package     AcyMailing Archive Translations System Plugin
 * @subpackage  Support
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\AcymArchive\Support;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The two decisions of the plugin, free of Joomla and AcyMailing so the unit tests can cover every case.
 *
 * 1. requestedMailId(): is this request exactly the request AcyMailing's front entry would turn into
 *    ArchiveController::view() for one mail, made by a guest without a subscriber key? Only then the plugin
 *    looks any further. The task is resolved the way AcyMailing resolves it (task, else layout, empty means
 *    the default task), because a request AcyMailing would route elsewhere must stay AcyMailing's.
 * 2. allows(): may that guest see the mail? Only if it is a translation (a mail row with a parent and a
 *    language other than the parent's, of the parent's type), has no campaign of its own, and every campaign of
 *    its parent mail is visible, active and sent and holds no A/B test. That is AcyMailing's online-view rule for a guest, applied to the parent (where
 *    AcyMailing looks at one campaign row, the plugin requires all of them, so it is never less strict). An
 *    A/B test version also carries a parent, but keeps the parent's language, so it is refused. A mail with its own
 *    campaign is left to AcyMailing, so the plugin never overrides a decision AcyMailing can make itself.
 */
final class ArchiveTranslation
{
    /**
     * The mail id a guest asks to view online, or 0 when the request is anything else.
     *
     * @param   array<string, ?string>  $vars   Request variables as strings, null when the variable is not set:
     *                                          option, ctrl, view, task, layout, defaulttask, id, userid, format.
     *                                          ctrl, view, task, layout and defaulttask are already filtered as
     *                                          Joomla "cmd" (as AcyMailing reads them).
     * @param   bool                    $guest  Whether nobody is logged in.
     */
    public static function requestedMailId(array $vars, bool $guest): int
    {
        if (!$guest || ($vars['option'] ?? null) !== 'com_acym') {
            return 0;
        }

        // Only the HTML page. Any other document format stays with AcyMailing.
        $format = $vars['format'] ?? null;

        if ($format !== null && $format !== '' && $format !== 'html') {
            return 0;
        }

        // A subscriber key is AcyMailing's own way to open a mail online. The plugin never takes part in it.
        $userId = $vars['userid'] ?? null;

        if ($userId !== null && (!\is_scalar($userId) || trim((string) $userId) !== '')) {
            return 0;
        }

        // AcyMailing: ctrl, else view, then the class AcyMailing\FrontControllers\<ucfirst(ctrl)>Controller. The
        // autoloader finds that class only with this exact spelling, so "ARCHIVE" never reaches the archive view.
        $ctrl = $vars['ctrl'] ?? $vars['view'] ?? '';

        if (ucfirst((string) $ctrl) !== 'Archive') {
            return 0;
        }

        // AcyMailing: task, else layout; empty means defaulttask, and empty again means the controller's
        // default task "view". Only the exact public task "view" is the online view.
        $task = $vars['task'] ?? $vars['layout'] ?? '';

        if ($task === '') {
            $task = (string) ($vars['defaulttask'] ?? '');
        }

        if ($task === '') {
            $task = 'view';
        }

        if ($task !== 'view') {
            return 0;
        }

        return self::positiveInt($vars['id'] ?? null);
    }

    /**
     * Whether a guest may view the mail online.
     *
     * @param   ?array  $mail             The mail row: id, parent_id, language, parent_language, type,
     *                                    parent_type, and parent_found (1 when the parent mail row exists). Null when there is
     *                                    no such mail.
     * @param   int     $ownCampaigns     Number of campaigns that send this mail itself.
     * @param   array   $parentCampaigns  The campaigns of the parent mail, each with visible, active, sent and
     *                                    sending_params (JSON).
     */
    public static function allows(?array $mail, int $ownCampaigns, array $parentCampaigns): bool
    {
        if ($mail === null || $ownCampaigns !== 0 || $parentCampaigns === []) {
            return false;
        }

        $id       = self::positiveInt($mail['id'] ?? null);
        $parentId = self::positiveInt($mail['parent_id'] ?? null);

        if ($id === 0 || $parentId === 0 || $parentId === $id || (int) ($mail['parent_found'] ?? 0) !== 1) {
            return false;
        }

        // A translation has its own language. AcyMailing's A/B test versions are children of the same mail
        // but keep the parent's language; they are not translations and stay AcyMailing's decision.
        $language = strtolower(trim((string) ($mail['language'] ?? '')));

        if ($language === '' || $language === strtolower(trim((string) ($mail['parent_language'] ?? '')))) {
            return false;
        }

        // A translation is a copy of its parent and keeps its type (a newsletter stays a newsletter).
        if ((string) ($mail['type'] ?? '') !== (string) ($mail['parent_type'] ?? '')) {
            return false;
        }

        foreach ($parentCampaigns as $campaign) {
            if (!\is_array($campaign)) {
                return false;
            }

            foreach (['visible', 'active', 'sent'] as $flag) {
                if (!isset($campaign[$flag]) || (string) $campaign[$flag] !== '1') {
                    return false;
                }
            }

            // AcyMailing keeps the versions of an A/B test in the campaign's sending parameters ("abtest"). A
            // campaign has either A/B versions or translations, so its children are never shown when it has a test,
            // even if the parent's language changed later. Unreadable parameters count as a test.
            if (!self::withoutAbTest($campaign['sending_params'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** True when a campaign's sending parameters (JSON) hold no A/B test. */
    private static function withoutAbTest($params): bool
    {
        if ($params === null || (\is_string($params) && trim($params) === '')) {
            return true;
        }

        if (!\is_string($params)) {
            return false;
        }

        $decoded = json_decode($params, true);

        if ($decoded === null && strtolower(trim($params)) === 'null') {
            return true;
        }

        return \is_array($decoded) && empty($decoded['abtest']);
    }

    /** A decimal integer above zero, else 0. AcyMailing reads the id with Joomla's "int" filter. */
    private static function positiveInt($value): int
    {
        if (\is_int($value)) {
            return $value > 0 ? $value : 0;
        }

        // The first signed number anywhere in the value, as Joomla's "int" filter reads it ("501-alias" is 501,
        // "x501" and "+501" too). A number longer than an AcyMailing id can be is refused rather than cut, so the
        // plugin never looks up another mail than the one AcyMailing would.
        if (!\is_string($value) || preg_match('/([-+]?)([0-9]+)/', $value, $match) !== 1 || $match[1] === '-') {
            return 0;
        }

        $digits = ltrim($match[2], '0');

        if ($digits === '' || \strlen($digits) > 10) {
            return 0;
        }

        $number = (int) $digits;

        return $number <= 2147483647 ? $number : 0;
    }
}
