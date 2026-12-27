<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\Section\SectionActionContext;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackSettingsNoticeProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackSettingsSection;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\RecordingInstanceSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    /**
     * 1.13: the app credentials fields (client secret write-only, never revealable) and the source notice, which never
     * carries a value.
     */
    public function testAppCredentialsFieldsAndSourceNotice(): void
    {
        $fields = [];
        foreach ((new SlackSettingsSection('slack', Fake::store()))->getFields() as $field) {
            $fields[$field->name] = $field;
        }
        self::assertFalse($fields['app_id']->secret);
        self::assertFalse($fields['client_id']->secret);
        self::assertTrue($fields['client_secret']->secret, 'encrypted');
        self::assertFalse($fields['client_secret']->revealable, 'write-only: no reveal action');

        $context  = new SectionActionContext('slack', Request::create('/'));
        $settings = new FakeInstanceSettings();
        $section  = new SlackSettingsSection('slack', Fake::store(), appConfig: new SlackAppConfigProvider($settings, 'slack', Fake::APP_ID, Fake::CLIENT_ID, Fake::CLIENT_SECRET));
        $notice   = static fn (): array => array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), iterator_to_array($section->getNotices($context), false));
        self::assertSame(['settings.slack.notice_app_source_env'], $notice());

        $settings->values['slack.app_id'] = 'A0DBDBDB01';
        self::assertSame(['settings.slack.notice_app_source_incomplete'], $notice());

        $settings->values['slack.client_id']      = '3333333333.4444444444';
        $settings->secrets['slack.client_secret'] = 'dbclientsecretnotreal00000000000';
        self::assertSame(['settings.slack.notice_app_source_db'], $notice());
        foreach ($section->getNotices($context) as $message) {
            self::assertSame([], $message->getParameters(), 'no value in any notice');
        }

        $none = new SlackSettingsSection('slack', Fake::store(), appConfig: new SlackAppConfigProvider(new FakeInstanceSettings()));
        self::assertSame(['settings.slack.notice_app_source_none'], array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), iterator_to_array($none->getNotices($context), false)));

        $unreadable = new SlackSettingsSection('slack', Fake::store(), appConfig: new SlackAppConfigProvider(new RecordingInstanceSettings(failWith: new RuntimeException('x'))));
        self::assertSame(['settings.slack.notice_app_source_unreadable'], array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), iterator_to_array($unreadable->getNotices($context), false)));
    }
}
