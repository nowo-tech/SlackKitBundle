<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\Section\SectionActionContext;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Settings\SlackSettingsNoticeProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackSettingsSection;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

final class SlackSettingsSectionTest extends TestCase
{
    public function testHostNoticesFollowTheBuiltInOnes(): void
    {
        $provider = new class implements SlackSettingsNoticeProviderInterface {
            public function getNotices(): iterable
            {
                yield new TranslatableMessage('host.notice');
            }
        };
        $section = new SlackSettingsSection('slack', Fake::store(), [$provider]);
        $notices = iterator_to_array($section->getNotices(new SectionActionContext('slack', Request::create('/'))), false);

        self::assertCount(1, $notices);
        self::assertSame('host.notice', $notices[0]->getMessage());
    }

    public function testHostStoreNoticeOnlyOnceCredentialsAreStored(): void
    {
        $context = new SectionActionContext('slack', Request::create('/'));
        $host    = new SlackSettingsSection('slack', Fake::store(), hostStore: true);
        $notices = array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), iterator_to_array($host->getNotices($context), false));
        self::assertSame(['settings.slack.notice_host_store'], $notices);

        $empty   = new SlackSettingsSection('slack', new InMemoryInstallationStore(), hostStore: true);
        $notices = array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), iterator_to_array($empty->getNotices($context), false));
        self::assertSame(['settings.slack.notice_off'], $notices);

        $own = new SlackSettingsSection('slack', Fake::store());
        self::assertSame([], iterator_to_array($own->getNotices($context), false), '1.7 behaviour without a host store');
    }
}
