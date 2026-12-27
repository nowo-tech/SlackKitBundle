<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\CredentialHealthRow;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackAppConfig;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;
use Nowo\SlackKitBundle\Tests\Support\Fake;
use Nowo\SlackKitBundle\Tests\Support\RecordingHealthStore;
use Nowo\SlackKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;

use function array_map;
use function array_unique;
use function class_implements;
use function count;
use function json_encode;

final class SlackCredentialHealthReporterTest extends TestCase
{
    private const WORKSPACE = 'slack.installation.default.t00000000';

    private RecordingHealthStore $store;
    private InMemoryInstallationStore $installations;
    private AppConfig $appConfig;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store         = new RecordingHealthStore();
        $this->installations = new InMemoryInstallationStore();
        $this->appConfig     = new AppConfig(new SlackAppConfig(SlackAppConfig::SOURCE_DB, Fake::APP_ID, Fake::CLIENT_ID, SlackSecret::clientSecret(Fake::CLIENT_SECRET)));
        $this->logger        = new RecordingLogger();
    }

    public function testItIsAContractReporterOfKitSlack(): void
    {
        self::assertContains(CredentialHealthReporterInterface::class, (array) class_implements(SlackCredentialHealthReporter::class));
        self::assertSame('slack-kit', $this->reporter()->kit());
    }

    public function testANewInstanceReportsTheClientSecretAndAnUnconfiguredBotToken(): void
    {
        $this->appConfig->config = new SlackAppConfig();
        $reports                 = $this->reports();

        self::assertSame(['slack.client_secret.default', 'slack.bot_token.default'], array_keys($reports));
        foreach ($reports as $report) {
            self::assertSame(CredentialSource::None, $report->source);
            self::assertSame(CredentialStatus::Unknown, $report->status);
            self::assertNull($report->tenantKey);
            self::assertNull($report->lastSuccessAt);
        }
        self::assertSame(CredentialKind::ClientSecret, $reports['slack.client_secret.default']->kind);
        self::assertSame(CredentialKind::OAuthToken, $reports['slack.bot_token.default']->kind);
        self::assertSame(['Slack app client secret', 'Slack bot token'], [$reports['slack.client_secret.default']->label, $reports['slack.bot_token.default']->label]);
        self::assertNull($reports['slack.bot_token.default']->manageRoute);
    }

    /**
     * @return iterable<string, array{SlackAppConfig, CredentialSource, CredentialStatus}>
     */
    public static function appConfigs(): iterable
    {
        yield 'db' => [new SlackAppConfig(SlackAppConfig::SOURCE_DB, Fake::APP_ID, Fake::CLIENT_ID, SlackSecret::clientSecret(Fake::CLIENT_SECRET)), CredentialSource::Db, CredentialStatus::Ok];
        yield 'db, incomplete' => [new SlackAppConfig(SlackAppConfig::SOURCE_DB, incomplete: true), CredentialSource::Db, CredentialStatus::Unknown];
        yield 'env (fallback)' => [new SlackAppConfig(SlackAppConfig::SOURCE_ENV, Fake::APP_ID, Fake::CLIENT_ID, SlackSecret::clientSecret(Fake::CLIENT_SECRET)), CredentialSource::Env, CredentialStatus::Warning];
        yield 'none' => [new SlackAppConfig(), CredentialSource::None, CredentialStatus::Unknown];
        yield 'unreadable section' => [new SlackAppConfig(SlackAppConfig::SOURCE_NONE, incomplete: true), CredentialSource::None, CredentialStatus::Unknown];
    }

    #[DataProvider('appConfigs')]
    public function testTheClientSecretSourceAndStatusComeFromTheAppCredentials(SlackAppConfig $config, CredentialSource $source, CredentialStatus $status): void
    {
        $this->appConfig->config = $config;
        $report                  = $this->reports()['slack.client_secret.default'];

        self::assertSame([$source, $status], [$report->source, $report->status]);
        self::assertSame('Slack app client secret', $report->label, 'no app id, client id or secret in the label');
    }

    public function testAnInvalidClientRefusalFailsTheClientSecretUntilAnExchangeSucceeds(): void
    {
        $this->store->rows = [new CredentialHealthRow('slack.client_secret.default', lastSuccessAt: Fake::NOW - 100, lastFailureAt: Fake::NOW, failureCategory: 'auth', failureCode: 'invalid_client')];
        $report            = $this->reports()['slack.client_secret.default'];
        self::assertSame([CredentialStatus::Failing, FailureCategory::Auth, 'invalid_client', Fake::NOW, Fake::NOW - 100], [
            $report->status, $report->lastFailureCategory, $report->lastFailureCode, $report->lastFailureAt?->getTimestamp(), $report->lastSuccessAt?->getTimestamp(),
        ]);

        $this->store->rows = [new CredentialHealthRow('slack.client_secret.default', lastSuccessAt: Fake::NOW, lastFailureAt: Fake::NOW - 100, failureCategory: 'auth', failureCode: 'invalid_client')];
        self::assertSame(CredentialStatus::Ok, $this->reports()['slack.client_secret.default']->status, 'a later exchange worked');

        $this->appConfig->config = new SlackAppConfig(SlackAppConfig::SOURCE_DB, incomplete: true);
        $report                  = $this->reports()['slack.client_secret.default'];
        self::assertSame([CredentialStatus::Unknown, null, null], [$report->status, $report->lastSuccessAt, $report->lastFailureAt], 'incomplete: no outcome shown');
    }

    public function testTheInstanceBotTokenIsConfiguredWhenTheStoreHasItAndCarriesItsOutcomes(): void
    {
        $this->installations->save(new SlackInstallation(SlackInstallationKey::default(), SlackSecret::botToken(Fake::TOKEN)));
        $report = $this->reports()['slack.bot_token.default'];
        self::assertSame([CredentialSource::Db, CredentialStatus::Unknown], [$report->source, $report->status], 'stored, never used');

        $this->store->rows = [new CredentialHealthRow('slack.bot_token.default', lastSuccessAt: Fake::NOW - 60)];
        $report            = $this->reports()['slack.bot_token.default'];
        self::assertSame(CredentialStatus::Ok, $report->status);
        self::assertSame(Fake::NOW - 60, $report->lastSuccessAt?->getTimestamp());
        self::assertSame('UTC', $report->lastSuccessAt->getTimezone()->getName());
    }

    public function testARevokedInstanceInstallationIsRevokedWithItsStoreDate(): void
    {
        $this->installations->save(new SlackInstallation(SlackInstallationKey::default(), SlackSecret::botToken(Fake::TOKEN), revokedAt: new DateTimeImmutable('@' . (Fake::NOW - 5))));
        $report = $this->reports()['slack.bot_token.default'];

        self::assertSame([CredentialStatus::Revoked, Fake::NOW - 5], [$report->status, $report->revokedAt?->getTimestamp()]);
    }

    public function testAWorkspaceInstallationOfTheDefaultKeyIsNotTheInstanceToken(): void
    {
        $this->installations->save(new SlackInstallation(new SlackInstallationKey('default', SlackTeamId::fromString(Fake::TEAM)), SlackSecret::botToken(Fake::TOKEN), SlackTeamId::fromString(Fake::TEAM)));

        self::assertSame(CredentialSource::None, $this->reports()['slack.bot_token.default']->source);
    }

    public function testEveryRecordedWorkspaceIsReportedFromOneReadWithoutATenantKey(): void
    {
        $this->store->rows = [
            new CredentialHealthRow('slack.bot_token.default', lastSuccessAt: Fake::NOW),
            new CredentialHealthRow('slack.bot_token.other_app', lastSuccessAt: Fake::NOW),
            new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW - 10, lastFailureAt: Fake::NOW, failureCategory: 'auth', failureStatusClass: '2xx', failureCode: 'invalid_auth'),
            new CredentialHealthRow('slack.installation.default.t00000001', lastSuccessAt: Fake::NOW, lastFailureAt: Fake::NOW - 1, failureCategory: 'auth', failureStatusClass: '2xx', failureCode: 'invalid_auth'),
            new CredentialHealthRow('other.kit.row', lastSuccessAt: Fake::NOW),
        ];
        $reports = $this->reports();

        self::assertSame(1, $this->store->reads, 'one read of the outcome table per report() call');
        self::assertSame(['slack.client_secret.default', 'slack.bot_token.other_app', self::WORKSPACE, 'slack.installation.default.t00000001', 'slack.bot_token.default'], array_keys($reports));
        foreach ($reports as $report) {
            self::assertNull($report->tenantKey, 'the host maps a workspace to its organisations through its own bindings');
            self::assertSame('slack-kit', $report->kit);
            self::assertSame('slack', $report->provider);
        }
        $failing = $reports[self::WORKSPACE];
        self::assertSame([CredentialStatus::Failing, FailureCategory::Auth, '2xx', 'invalid_auth', 'Slack workspace bot token'], [$failing->status, $failing->lastFailureCategory, $failing->lastFailureStatusClass, $failing->lastFailureCode, $failing->label]);
        self::assertTrue($failing->lastOutcomeFailed());
        self::assertSame(CredentialStatus::Ok, $reports['slack.installation.default.t00000001']->status, 'recovered');
        self::assertSame('Slack bot token', $reports['slack.bot_token.other_app']->label);
    }

    /**
     * @return iterable<string, array{CredentialHealthRow, CredentialStatus}>
     */
    public static function rows(): iterable
    {
        $now = Fake::NOW;
        yield 'revoked' => [new CredentialHealthRow(self::WORKSPACE, lastFailureAt: $now, failureCategory: 'revoked', failureCode: 'token_revoked', revokedAt: $now, revokedCode: 'token_revoked'), CredentialStatus::Revoked];
        yield 'revoked category without a revocation (failing)' => [new CredentialHealthRow(self::WORKSPACE, lastFailureAt: $now, failureCategory: 'revoked'), CredentialStatus::Failing];
        yield 'expired, failure newer' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 10, lastFailureAt: $now, failureCategory: 'expired', failureCode: 'token_expired'), CredentialStatus::Expired];
        yield 'expired then a success' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now, lastFailureAt: $now - 10, failureCategory: 'expired'), CredentialStatus::Ok];
        yield 'tie: failure wins' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now, lastFailureAt: $now, failureCategory: 'auth'), CredentialStatus::Failing];
        yield 'quota' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 10, lastFailureAt: $now, failureCategory: 'quota', failureStatusClass: '4xx', failureCode: 'ratelimited'), CredentialStatus::Failing];
        yield 'one transport failure' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 10, lastFailureAt: $now, failureCategory: 'transport', transportFailures: 1), CredentialStatus::Ok];
        yield 'three transport failures' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 10, lastFailureAt: $now, failureCategory: 'transport', transportFailures: 3), CredentialStatus::Failing];
        yield 'missing scope (other)' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 10, lastFailureAt: $now, failureCategory: 'other', failureCode: 'missing_scope'), CredentialStatus::Ok];
        yield 'last success 8 days ago' => [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: $now - 8 * 86_400), CredentialStatus::Unknown];
        yield 'only a transport failure' => [new CredentialHealthRow(self::WORKSPACE, lastFailureAt: $now, failureCategory: 'transport', transportFailures: 1), CredentialStatus::Unknown];
    }

    #[DataProvider('rows')]
    public function testStatusFollowsTheContractSemantics(CredentialHealthRow $row, CredentialStatus $status): void
    {
        $this->store->rows = [$row];

        self::assertSame($status, $this->reports()[self::WORKSPACE]->status);
    }

    public function testStoredValuesOutsideTheAllowListsAreDropped(): void
    {
        $this->store->rows = [new CredentialHealthRow(self::WORKSPACE, lastFailureAt: Fake::NOW, failureCategory: 'surprise', failureStatusClass: '9xx', failureCode: 'Some free text')];
        $report            = $this->reports()[self::WORKSPACE];

        self::assertSame([FailureCategory::Other, null, null], [$report->lastFailureCategory, $report->lastFailureStatusClass, $report->lastFailureCode]);

        $this->store->rows = [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW, failureCategory: 'auth', failureCode: 'invalid_auth')];
        $report            = $this->reports()[self::WORKSPACE];
        self::assertSame([null, null, null], [$report->lastFailureAt, $report->lastFailureCategory, $report->lastFailureCode], 'no failure date: no failure fields');
    }

    public function testARowTheContractRefusesIsSkippedAndLoggedWithoutItsKey(): void
    {
        $secretShaped      = 'slack.installation.default.t0123456789abcdef0123456789';
        $this->store->rows = [new CredentialHealthRow($secretShaped, lastSuccessAt: Fake::NOW), new CredentialHealthRow('slack.bot_token.0123456789abcdef0123456789', lastSuccessAt: Fake::NOW)];
        $reports           = $this->reports();

        self::assertArrayNotHasKey($secretShaped, $reports);
        self::assertCount(2, $reports);
        $logged = (string) json_encode($this->logger->records);
        self::assertStringContainsString('installation', $logged);
        self::assertStringContainsString('bot_token', $logged);
        self::assertStringNotContainsString('0123456789', $logged);
    }

    public function testTheManageRouteAndItsParametersAreOnEveryReport(): void
    {
        $this->store->rows = [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW)];
        $reports           = $this->reports(new SlackCredentialHealthReporter($this->store, $this->appConfig, $this->installations, new MockClock('@' . Fake::NOW), 'default', 'nowo_instance_settings_section', ['section' => 'slack'], $this->logger));

        foreach ($reports as $report) {
            self::assertSame(['nowo_instance_settings_section', ['section' => 'slack']], [$report->manageRoute, $report->manageRouteParameters]);
        }
    }

    public function testEveryReportIsUniqueAndTheReporterKeepsNoStateBetweenCalls(): void
    {
        $reporter = $this->reporter();
        $first    = $this->reports($reporter);
        self::assertCount(count($first), array_unique(array_map(static fn (CredentialHealthReport $r): string => $r->identity(), $first)));

        $this->store->rows       = [new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW)];
        $this->appConfig->config = new SlackAppConfig();
        $second                  = $this->reports($reporter);
        self::assertArrayHasKey(self::WORKSPACE, $second, 'a new row shows on the next call (nothing memoised)');
        self::assertSame(CredentialSource::None, $second['slack.client_secret.default']->source);

        // Worker mode: only readonly constructor dependencies, no mutable property.
        $class = new ReflectionClass(SlackCredentialHealthReporter::class);
        self::assertTrue($class->isReadOnly());
        self::assertTrue($class->isFinal());
    }

    public function testStatusOfAnUnconfiguredSource(): void
    {
        self::assertSame(CredentialStatus::Unknown, SlackCredentialHealthReporter::status(CredentialSource::None, new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW), null, Fake::NOW, new DateTimeImmutable('@' . Fake::NOW)));
        self::assertSame(CredentialStatus::Warning, SlackCredentialHealthReporter::status(CredentialSource::Env, new CredentialHealthRow(self::WORKSPACE, lastSuccessAt: Fake::NOW), null, null, new DateTimeImmutable('@' . Fake::NOW)));
    }

    private function reporter(): SlackCredentialHealthReporter
    {
        return new SlackCredentialHealthReporter($this->store, $this->appConfig, $this->installations, new MockClock('@' . Fake::NOW), logger: $this->logger);
    }

    /**
     * @return array<string, CredentialHealthReport>
     */
    private function reports(?SlackCredentialHealthReporter $reporter = null): array
    {
        $reports = [];
        foreach (($reporter ?? $this->reporter())->report() as $report) {
            self::assertInstanceOf(CredentialHealthReport::class, $report, 'built (and validated) by the contract constructor');
            $reports[$report->key] = $report;
        }

        return $reports;
    }
}

/**
 * App credentials provider with a mutable answer.
 */
final class AppConfig implements SlackAppConfigProviderInterface
{
    public function __construct(public SlackAppConfig $config)
    {
    }

    public function current(): SlackAppConfig
    {
        return $this->config;
    }

    public function isOAuthReady(): bool
    {
        return $this->config->isOAuthReady();
    }

    public function source(): string
    {
        return $this->config->source;
    }

    public function clientId(): ?string
    {
        return $this->config->clientId;
    }

    public function clientSecret(): ?SlackSecret
    {
        return $this->config->clientSecret;
    }
}
