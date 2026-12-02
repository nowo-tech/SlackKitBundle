<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Settings;

use DateTimeImmutable;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\FakeInstanceSettings;
use Nowo\SlackKitBundle\Tests\Support\HostInstallationStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use Nowo\SlackKitBundle\Tests\Support\SectionBackedHostStore;
use PHPUnit\Framework\TestCase;

use function json_encode;

final class SlackSettingsSectionInstallationTest extends TestCase
{
    public function testReadsTheDefaultInstallationFromTheSectionOnEveryCall(): void
    {
        $settings = $this->settings();
        $section  = new SlackSettingsSectionInstallation($settings);

        $installation = $section->find(SlackInstallationKey::default());
        self::assertInstanceOf(SlackInstallation::class, $installation);
        self::assertSame(Fake::TOKEN, $installation->botToken->reveal());
        self::assertSame(Fake::TEAM, $installation->teamId?->value);
        self::assertSame(Fake::SIGNING_SECRET, $section->findSigningSecret(SlackInstallationKey::DEFAULT_APP)?->reveal());
        self::assertNull($section->findSigningSecret('other_app'));
        self::assertNull($installation->teamName, 'no team_name stored yet');
        $settings->values['slack.team_name'] = 'Acme workspace';
        self::assertSame('Acme workspace', $section->find(SlackInstallationKey::default())?->teamName);

        // Worker mode: nothing memoised, a new token is read on the next call.
        $settings->secrets['slack.bot_token'] = Fake::OTHER_TOKEN;
        self::assertSame(Fake::OTHER_TOKEN, $section->find(SlackInstallationKey::default())?->botToken->reveal());
    }

    public function testHandlesOnlyTheDefaultAppAndTheSectionWorkspace(): void
    {
        $section = new SlackSettingsSectionInstallation($this->settings());

        self::assertTrue($section->handles(SlackInstallationKey::default()));
        self::assertTrue($section->handles(new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM))));
        self::assertFalse($section->handles(new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::OTHER_TEAM))));
        self::assertFalse($section->handles(new SlackInstallationKey('other_app')));

        // Audit ZHG-M1: a section with a workspace id but no (usable) token never claims that workspace.
        $team = new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM));
        foreach ([[], ['slack.bot_token' => 'xoxp-user-token-not-real']] as $secrets) {
            $tokenless = new SlackSettingsSectionInstallation(new FakeInstanceSettings(['slack.team_id' => Fake::TEAM], $secrets));
            self::assertFalse($tokenless->handles($team));
            self::assertTrue($tokenless->handles(SlackInstallationKey::default()), 'the key without a workspace stays the section\'s');
        }

        $noTeam = new SlackSettingsSectionInstallation(new FakeInstanceSettings([], ['slack.bot_token' => Fake::TOKEN]));
        self::assertTrue($noTeam->handles(SlackInstallationKey::default()));
        self::assertFalse($noTeam->handles(new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM))));
    }

    public function testSaveStoresTheWorkspaceOfTheSectionInstallationOnly(): void
    {
        $settings = new FakeInstanceSettings([], ['slack.bot_token' => Fake::TOKEN]);
        $section  = new SlackSettingsSectionInstallation($settings, 'slack', 'default');
        $read     = $section->find(SlackInstallationKey::default());
        self::assertInstanceOf(SlackInstallation::class, $read);

        self::assertTrue($section->save($read->withWorkspace(SlackTeamId::fromString(Fake::TEAM), Fake::USER)->withTeamName('Acme workspace')));
        self::assertSame(Fake::TEAM, $settings->values['slack.team_id']);
        self::assertSame('Acme workspace', $settings->values['slack.team_name']);

        $granted = new SlackInstallation(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)), SlackSecret::botToken(Fake::OTHER_TOKEN), SlackTeamId::fromString(Fake::OTHER_TEAM));
        self::assertFalse($section->save($granted), 'an "Add to Slack" grant belongs to the host storage');
        self::assertFalse($section->save($read->withKey(new SlackInstallationKey('other_app'))));
        self::assertSame(Fake::TEAM, $settings->values['slack.team_id']);
        self::assertSame(Fake::TOKEN, $settings->secrets['slack.bot_token']);
    }

    public function testRevocationOfTheDefaultInstallationIsRefusedAndLoggedWithoutSecrets(): void
    {
        $settings = $this->settings();
        $logger   = new RecordingLogger();
        $section  = new SlackSettingsSectionInstallation($settings, logger: $logger);
        $key      = new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::TEAM));

        self::assertTrue($section->markRevoked($key, new DateTimeImmutable('@1')));
        self::assertTrue($section->markRevoked($key, new DateTimeImmutable('@2')), 'idempotent');
        self::assertSame(Fake::TOKEN, $settings->secrets['slack.bot_token'], 'the section is never cleared silently');
        self::assertSame(Fake::SIGNING_SECRET, $settings->secrets['slack.signing_secret']);
        self::assertCount(2, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(['app' => 'default', 'team' => Fake::TEAM, 'revoked_at' => '1970-01-01T00:00:01+00:00'], $logger->records[0]['context']);
        $logged = (string) json_encode($logger->records);
        self::assertStringNotContainsString(Fake::TOKEN, $logged);
        self::assertStringNotContainsString(Fake::SIGNING_SECRET, $logged);

        self::assertFalse($section->markRevoked(new SlackInstallationKey(SlackInstallationKey::DEFAULT_APP, SlackTeamId::fromString(Fake::OTHER_TEAM)), new DateTimeImmutable('@3')));
        self::assertCount(2, $logger->records);
        self::assertTrue((new SlackSettingsSectionInstallation($settings))->markRevoked(SlackInstallationKey::default(), new DateTimeImmutable('@4')), 'no logger');
    }

    public function testTheDocumentedHostStorePatternRoutesTheDefaultInstallationToTheSection(): void
    {
        $settings = $this->settings();
        $rows     = new HostInstallationStore();
        $store    = new SectionBackedHostStore(new SlackSettingsSectionInstallation($settings), $rows);
        $other    = new SlackInstallation(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::OTHER_TEAM)), SlackSecret::botToken(Fake::OTHER_TOKEN), SlackTeamId::fromString(Fake::OTHER_TEAM));
        $store->save($other);

        self::assertSame(Fake::TOKEN, $store->find(SlackInstallationKey::default())?->botToken->reveal());
        self::assertSame(Fake::OTHER_TOKEN, $store->find($other->key)?->botToken->reveal());
        self::assertSame(Fake::SIGNING_SECRET, $store->findSigningSecret('default')?->reveal());

        $store->markRevoked($other->key, new DateTimeImmutable('@1'));
        $store->markRevoked(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM)), new DateTimeImmutable('@1'));
        self::assertTrue($store->find($other->key)?->isRevoked());
        self::assertFalse($store->find(SlackInstallationKey::default())?->isRevoked());
    }

    public function testATokenlessSectionLetsTheHostRowAnswerForItsWorkspace(): void
    {
        $settings = new FakeInstanceSettings(['slack.team_id' => Fake::TEAM], ['slack.signing_secret' => Fake::SIGNING_SECRET]);
        $rows     = new HostInstallationStore();
        $store    = new SectionBackedHostStore(new SlackSettingsSectionInstallation($settings), $rows);
        $row      = new SlackInstallation(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM)), SlackSecret::botToken(Fake::OTHER_TOKEN), SlackTeamId::fromString(Fake::TEAM));
        $store->save($row);

        self::assertSame(Fake::OTHER_TOKEN, $store->find($row->key)?->botToken->reveal(), 'the host row, not the empty section');
        self::assertNull($store->find(SlackInstallationKey::default()));
        $store->markRevoked($row->key, new DateTimeImmutable('@1'));
        self::assertTrue($store->find($row->key)?->isRevoked(), 'revoked in the host storage');
    }

    private function settings(): FakeInstanceSettings
    {
        return new FakeInstanceSettings(
            ['slack.team_id' => Fake::TEAM],
            ['slack.bot_token' => Fake::TOKEN, 'slack.signing_secret' => Fake::SIGNING_SECRET],
        );
    }
}
