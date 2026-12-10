<?php
/**
 * @package     AcyMailing Archive Translations System Plugin Tests
 * @copyright   (C) 2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Advans\Plugin\System\AcymArchive\Tests\Unit;

use Advans\Plugin\System\AcymArchive\Support\ArchiveTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArchiveTranslationTest extends TestCase
{
    /** The variables AcyMailing's SEF router produces for /component/acym/archive/<id>-<alias>. */
    private static function sef(array $override = []): array
    {
        return array_merge([
            'option'      => 'com_acym',
            'ctrl'        => 'archive',
            'view'        => null,
            'task'        => 'view',
            'layout'      => null,
            'defaulttask' => null,
            'id'          => '501',
            'userid'      => null,
            'format'      => null,
        ], $override);
    }

    private static function translation(array $override = []): array
    {
        return array_merge(['id' => '501', 'parent_id' => '500', 'language' => 'en-GB', 'parent_language' => 'de-DE', 'parent_found' => '1'], $override);
    }

    private static function published(array $override = []): array
    {
        return array_merge(['visible' => '1', 'active' => '1', 'sent' => '1'], $override);
    }

    public function testSefRequestOfAGuestNamesTheMail(): void
    {
        $this->assertSame(501, ArchiveTranslation::requestedMailId(self::sef(), true));
    }

    public function testLoggedInUserIsLeftToAcyMailing(): void
    {
        $this->assertSame(0, ArchiveTranslation::requestedMailId(self::sef(), false));
    }

    public static function requestsTheGuestMayAskFor(): array
    {
        return [
            'non-SEF ctrl and task'               => [['ctrl' => 'archive', 'task' => 'view'], 501],
            'view instead of ctrl'                => [['ctrl' => null, 'view' => 'archive'], 501],
            'controller name with a capital'      => [['ctrl' => 'Archive'], 501],
            'id after other characters'           => [['id' => 'x501'], 501],
            'id with a plus sign'                 => [['id' => '+501'], 501],
            'id with leading zeros'               => [['id' => '000501'], 501],
            'id with trailing text'               => [['id' => '501abc'], 501],
            'layout instead of task'              => [['task' => null, 'layout' => 'view'], 501],
            'no task: default task view'          => [['task' => null], 501],
            'empty task: default task view'       => [['task' => ''], 501],
            'empty task and empty defaulttask'    => [['task' => '', 'defaulttask' => ''], 501],
            'id with alias'                       => [['id' => '501-synthetic-newsletter'], 501],
            'format html'                         => [['format' => 'html'], 501],
            'empty format'                        => [['format' => ''], 501],
            'empty subscriber key'                => [['userid' => ''], 501],
            'blank subscriber key'                => [['userid' => '  '], 501],
        ];
    }

    #[DataProvider('requestsTheGuestMayAskFor')]
    public function testRequestsResolvedLikeAcyMailing(array $override, int $expected): void
    {
        $this->assertSame($expected, ArchiveTranslation::requestedMailId(self::sef($override), true));
    }

    public static function requestsLeftToAcyMailing(): array
    {
        return [
            'another component'                   => [['option' => 'com_content']],
            'component in capitals'               => [['option' => 'COM_ACYM']],
            'no component'                        => [['option' => null]],
            'another controller'                  => [['ctrl' => 'frontusers']],
            'controller in capitals'              => [['ctrl' => 'ARCHIVE']],
            'controller in mixed case'            => [['ctrl' => 'aRCHIVE']],
            'no controller name at all'           => [['ctrl' => null, 'view' => null]],
            'subscriber key as array'             => [['userid' => ['1-abc']]],
            'id as array'                         => [['id' => ['501']]],
            'empty ctrl wins over view'           => [['ctrl' => '', 'view' => 'archive']],
            'listing'                             => [['task' => 'listing']],
            'show archive'                        => [['task' => 'showArchive']],
            'task in capitals is not public'      => [['task' => 'VIEW']],
            'task wins over layout'               => [['task' => 'listing', 'layout' => 'view']],
            'empty task, default task listing'    => [['task' => '', 'defaulttask' => 'listing']],
            'no id'                               => [['id' => null]],
            'empty id'                            => [['id' => '']],
            'zero id'                             => [['id' => '0']],
            'negative id'                         => [['id' => '-501']],
            'id not a number'                     => [['id' => 'abc']],
            'id of zeros only'                    => [['id' => '000']],
            'id beyond the integer range'         => [['id' => '99999999999']],
            'id with eleven digits'               => [['id' => '12345678901']],
            'id just beyond the integer range'    => [['id' => '2147483648']],
            'subscriber key'                      => [['userid' => '12-abcdef']],
            'subscriber key without separator'    => [['userid' => 'x']],
            'raw document'                        => [['format' => 'raw']],
            'json document'                       => [['format' => 'json']],
            'feed document'                       => [['format' => 'feed']],
        ];
    }

    #[DataProvider('requestsLeftToAcyMailing')]
    public function testOtherRequestsAreLeftToAcyMailing(array $override): void
    {
        $this->assertSame(0, ArchiveTranslation::requestedMailId(self::sef($override), true));
    }

    public function testTranslationOfAPublishedCampaignIsAllowed(): void
    {
        $this->assertTrue(ArchiveTranslation::allows(self::translation(), 0, [self::published()]));
    }

    public function testOrdinarySendingParametersAreAccepted(): void
    {
        foreach (['', '[]', '{}', 'null', '{"abtest":[]}', '{"segment":{"invert":"exclude"}}'] as $params) {
            $this->assertTrue(ArchiveTranslation::allows(self::translation(), 0, [self::published(['sending_params' => $params])]), $params);
        }
    }

    public function testIntegerValuesFromTheDatabaseDriverAreAccepted(): void
    {
        $this->assertTrue(ArchiveTranslation::allows(
            ['id' => 501, 'parent_id' => 500, 'language' => 'fr-FR', 'parent_found' => 1],
            0,
            [['visible' => 1, 'active' => 1, 'sent' => 1]]
        ));
    }

    public static function campaignsThatAreNotPublic(): array
    {
        return [
            'hidden'                          => [[self::published(['visible' => '0'])]],
            'inactive'                        => [[self::published(['active' => '0'])]],
            'not sent (draft)'                => [[self::published(['active' => '0', 'sent' => '0'])]],
            'sent flag missing'               => [[['visible' => '1', 'active' => '1']]],
            'flag null'                       => [[self::published(['sent' => null])]],
            'flag other than one'             => [[self::published(['visible' => '2'])]],
            'one of two campaigns not public' => [[self::published(), self::published(['sent' => '0'])]],
            'no campaign (notification mail)' => [[]],
            'malformed campaign'              => [['1']],
            'parent campaign has an A/B test' => [[self::published(['sending_params' => '{"abtest":{"B":501}}'])]],
            'unreadable sending parameters'   => [[self::published(['sending_params' => '{not json'])]],
            'sending parameters not text'     => [[self::published(['sending_params' => ['abtest' => []]])]],
        ];
    }

    #[DataProvider('campaignsThatAreNotPublic')]
    public function testParentCampaignMustBeVisibleActiveAndSent(array $campaigns): void
    {
        $this->assertFalse(ArchiveTranslation::allows(self::translation(), 0, $campaigns));
    }

    public static function mailsThatAreNotTranslations(): array
    {
        return [
            'no such mail'               => [null],
            'top-level mail'             => [self::translation(['parent_id' => null])],
            'parent id zero'             => [self::translation(['parent_id' => '0'])],
            'parent id negative'         => [self::translation(['parent_id' => '-1'])],
            'parent row missing'         => [self::translation(['parent_found' => '0'])],
            'mail is its own parent'     => [self::translation(['parent_id' => '501'])],
            'no language'                => [self::translation(['language' => ''])],
            'blank language'             => [self::translation(['language' => ' '])],
            'language null'              => [self::translation(['language' => null])],
            'A/B version, parent language' => [self::translation(['language' => 'de-DE'])],
            'same language, other case'  => [self::translation(['language' => 'DE-de'])],
            'other type than the parent' => [self::translation(['type' => 'notification', 'parent_type' => 'standard'])],
            'mail id missing'            => [self::translation(['id' => null])],
        ];
    }

    #[DataProvider('mailsThatAreNotTranslations')]
    public function testOnlyTranslationsAreAllowed(?array $mail): void
    {
        $this->assertFalse(ArchiveTranslation::allows($mail, 0, [self::published()]));
    }

    public function testMailWithItsOwnCampaignIsLeftToAcyMailing(): void
    {
        $this->assertFalse(ArchiveTranslation::allows(self::translation(), 1, [self::published()]));
    }
}
