<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use Nowo\InstanceSettingsBundle\Exception\InvalidSettingValueException;
use Nowo\InstanceSettingsBundle\Section\SectionActionContext;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackSettingsNoticeProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackSettingsSection;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\RecordingInstanceSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;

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

    private const APP_ID        = 'A0DBDBDB01';
    private const CLIENT_ID     = '3333333333.4444444444';
    private const CLIENT_SECRET = 'dbclientsecretnotreal00000000000';

    /**
     * 1.13.1: saves that leave the three app credentials all stored or all removed, or that do not change them, pass
     * unchanged.
     *
     * @param array<string, mixed> $values
     * @param array<string, bool|float|int|string|null> $current
     */
    #[DataProvider('acceptedSaves')]
    public function testSavesLeavingAllOrNoneStoredPass(array $values, array $current, bool $secretStored): void
    {
        $settings = new FakeInstanceSettings([], $secretStored ? ['slack.client_secret' => self::CLIENT_SECRET] : []);
        $section  = new SlackSettingsSection('slack', Fake::store(), settings: $settings);

        self::assertSame($values, $section->filterValues($values, $current));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|float|int|string|null>, 2: bool}>
     */
    public static function acceptedSaves(): iterable
    {
        $none   = ['app_id' => null, 'client_id' => null];
        $stored = ['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID];

        yield 'all three entered' => [['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET], $none, false];
        yield 'blank secret keeps the stored one' => [['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID], $stored, true];
        yield 'plain fields changed, stored secret kept' => [['app_id' => 'A0OTHER01', 'client_id' => '1.2'], $stored, true];
        yield 'new secret only' => [['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET], $stored, true];
        yield 'all three cleared' => [['app_id' => '', 'client_id' => '  ', 'client_secret' => null], $stored, true];
        yield 'nothing stored, nothing entered' => [['app_id' => null, 'client_id' => null, 'bot_token' => 'x'], $none, false];
        yield 'other fields only (API)' => [['team_id' => 'T0000001'], $none, false];
        yield 'legacy partial set left untouched' => [['app_id' => self::APP_ID, 'client_id' => null, 'team_id' => 'T0000001'], ['app_id' => self::APP_ID, 'client_id' => null], false];
        yield 'legacy partial set, keys left out' => [['bot_token' => 'x'], ['app_id' => self::APP_ID, 'client_id' => null], true];
    }

    /**
     * 1.13.1: a save that would leave one or two of the three stored is refused, with the error on each missing field.
     *
     * @param array<string, mixed> $values
     * @param array<string, bool|float|int|string|null> $current
     * @param list<string> $missing
     */
    #[DataProvider('partialSaves')]
    public function testASaveLeavingAPartialSetIsRefused(array $values, array $current, bool $secretStored, array $missing): void
    {
        $settings = new FakeInstanceSettings([], $secretStored ? ['slack.client_secret' => self::CLIENT_SECRET] : []);
        $section  = new SlackSettingsSection('slack', Fake::store(), settings: $settings);

        try {
            $section->filterValues($values, $current);
            self::fail('a partial set must be refused');
        } catch (InvalidSettingValueException $e) {
            self::assertSame('slack', $e->section);
            self::assertSame($missing, array_keys($e->violations));
            foreach ($e->violations as $messages) {
                self::assertSame(['Enter the Slack app id, client id and client secret together, or clear all three. Nothing was saved.'], $messages);
            }
            self::assertStringNotContainsString(self::CLIENT_SECRET, $e->getMessage(), 'never a value');
            self::assertStringNotContainsString(self::CLIENT_SECRET, $e->getTraceAsString(), 'SensitiveParameter');
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|float|int|string|null>, 2: bool, 3: list<string>}>
     */
    public static function partialSaves(): iterable
    {
        $none   = ['app_id' => null, 'client_id' => null];
        $stored = ['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID];

        yield 'app id alone' => [['app_id' => self::APP_ID, 'client_id' => null], $none, false, ['client_id', 'client_secret']];
        yield 'client id and secret without app id' => [['app_id' => null, 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET], $none, false, ['app_id']];
        yield 'secret alone (API)' => [['client_secret' => self::CLIENT_SECRET], $none, false, ['app_id', 'client_id']];
        yield 'plain fields without a stored secret' => [['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID], $none, false, ['client_secret']];
        yield 'one plain field cleared' => [['app_id' => self::APP_ID, 'client_id' => ''], $stored, true, ['client_id']];
        yield 'secret cleared only' => [['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID, 'client_secret' => null], $stored, true, ['client_secret']];
        yield 'plain fields cleared, secret kept' => [['app_id' => null, 'client_id' => null], $stored, true, ['app_id', 'client_id']];
        yield 'legacy partial set changed but still partial' => [['app_id' => 'A0OTHER01', 'client_id' => null], ['app_id' => self::APP_ID, 'client_id' => null], false, ['client_id', 'client_secret']];
    }

    public function testThePartialSetErrorIsTranslatedAndWithoutInstanceSettingsABlankSecretIsNotStored(): void
    {
        $translator = new class implements TranslatorInterface {
            use TranslatorTrait;

            /** @var list<array{string, string|null}> */
            public array $calls = [];

            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                $this->calls[] = [(string) $id, $domain];

                return 'translated';
            }
        };
        $section = new SlackSettingsSection('slack', Fake::store(), translator: $translator);

        try {
            $section->filterValues(['app_id' => self::APP_ID, 'client_id' => self::CLIENT_ID], ['app_id' => null, 'client_id' => null]);
            self::fail('without Instance Settings a blank secret is not stored');
        } catch (InvalidSettingValueException $e) {
            self::assertSame(['client_secret' => ['translated']], $e->violations);
        }
        self::assertSame([[SlackSettingsSection::PARTIAL_APP_CREDENTIALS_ERROR, 'NowoSlackKitBundle']], $translator->calls);
    }
}
