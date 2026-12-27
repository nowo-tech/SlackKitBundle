<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use DateTimeImmutable;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\CredentialHealthContract\InvalidCredentialHealthReport;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Settings\SlackAppConfig;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function in_array;
use function preg_match;
use function str_starts_with;

/**
 * SlackKit's credential health reporter (1.14, nowo-tech/credential-health-contract): one report per credential, for
 * the host's credential health page and hourly check.
 *
 * - `slack.client_secret.<default app>` (client secret): source db / env / none from the app credentials provider,
 *   failing after an OAuth install Slack refused with `invalid_client` (until an exchange succeeds);
 * - `slack.bot_token.<default app>` (OAuth token): the instance installation (settings section), source db when a token
 *   is stored or an outcome was recorded, else none;
 * - `slack.installation.<app>.<team>` (OAuth token): every other credential with a recorded outcome (the workspaces
 *   of a multi-installation store, once a call used them).
 *
 * Every report has tenantKey null: an installation can be bound to several owner scopes in the host's binding store,
 * so the host maps a workspace row to its organisations itself (the workspace id is in the key). One query on the
 * outcome table per call, plus the app credentials and instance installation reads the kit already does;
 * no outbound call, nothing memoised, no filtering by user or request. A row the contract refuses is skipped and logged
 * with its key prefix only. Labels are constant words.
 */
final readonly class SlackCredentialHealthReporter implements CredentialHealthReporterInterface
{
    /** Codes a report may carry; anything else stored becomes null. */
    public const CODES = ['invalid_auth', 'not_authed', 'token_revoked', 'account_inactive', 'token_expired', 'ratelimited', 'missing_scope', 'transport_error', 'invalid_client'];

    /** Consecutive transport failures from which a credential is failing. */
    public const TRANSPORT_FAILURES_FAILING = 3;

    /** Days within which one success makes a credential ok. */
    public const OK_WITHIN_DAYS = 7;

    /** Label of the client secret. */
    public const LABEL_CLIENT_SECRET = 'Slack app client secret';

    /** Label of the instance bot token. */
    public const LABEL_BOT_TOKEN = 'Slack bot token';

    /** Label of a workspace bot token. */
    public const LABEL_INSTALLATION = 'Slack workspace bot token';

    /**
     * @param CredentialHealthStoreInterface $store outcome store
     * @param SlackAppConfigProviderInterface $appConfig default app credentials (db / env / none)
     * @param SlackInstallationStoreInterface $installations installation store (the instance installation only)
     * @param ClockInterface $clock clock
     * @param string $defaultApp `default_app`
     * @param string|null $manageRoute route of the page where a person fixes the credential (`health.manage_route`)
     * @param array<string, int|string> $manageRouteParameters its parameters (`health.manage_route_parameters`)
     * @param LoggerInterface $logger PSR-3 logger (skipped rows: key prefix only)
     */
    public function __construct(
        private CredentialHealthStoreInterface $store,
        private SlackAppConfigProviderInterface $appConfig,
        private SlackInstallationStoreInterface $installations,
        private ClockInterface $clock,
        private string $defaultApp = SlackInstallationKey::DEFAULT_APP,
        private ?string $manageRoute = null,
        private array $manageRouteParameters = [],
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * `slack-kit`.
     */
    public function kit(): string
    {
        return CredentialHealthKeys::KIT;
    }

    /**
     * Every credential SlackKit holds, configured or not.
     *
     * @return iterable<CredentialHealthReport>
     */
    public function report(): iterable
    {
        $now = DateTimeImmutable::createFromInterface($this->clock->now());

        $rows = [];
        foreach ($this->store->rows() as $row) {
            $rows[$row->key] = $row;
        }
        $clientSecretKey = CredentialHealthKeys::clientSecret($this->defaultApp);
        yield $this->clientSecret($this->appConfig->current(), $rows[$clientSecretKey] ?? null);

        $botTokenKey = CredentialHealthKeys::botToken($this->defaultApp);
        $botTokenRow = $rows[$botTokenKey] ?? null;
        foreach ($rows as $key => $row) {
            if ($key === $botTokenKey || (!str_starts_with($key, CredentialHealthKeys::INSTALLATION_PREFIX) && !str_starts_with($key, CredentialHealthKeys::BOT_TOKEN_PREFIX))) {
                continue;
            }
            $report = $this->tokenReport($key, str_starts_with($key, CredentialHealthKeys::INSTALLATION_PREFIX) ? self::LABEL_INSTALLATION : self::LABEL_BOT_TOKEN, $row, null, $now);
            if ($report instanceof CredentialHealthReport) {
                yield $report;
            }
        }

        $installation = $this->installations->find(new SlackInstallationKey($this->defaultApp));
        $instance     = $installation instanceof SlackInstallation && !$installation->key->team instanceof SlackTeamId ? $installation : null;
        $report       = $this->tokenReport($botTokenKey, self::LABEL_BOT_TOKEN, $botTokenRow, $instance, $now);
        if ($report instanceof CredentialHealthReport) {
            yield $report;
        }
    }

    /**
     * The status a credential's raw fields give (contract "Status semantics").
     */
    public static function status(CredentialSource $source, ?CredentialHealthRow $row, ?FailureCategory $category, ?int $revokedAt, DateTimeImmutable $now): CredentialStatus
    {
        if ($source === CredentialSource::None) {
            return CredentialStatus::Unknown;
        }
        if ($revokedAt !== null) {
            return CredentialStatus::Revoked;
        }
        $failedLast = $row instanceof CredentialHealthRow && $row->lastFailureAt !== null
            && ($row->lastSuccessAt === null || $row->lastFailureAt >= $row->lastSuccessAt);
        if ($failedLast && $category === FailureCategory::Expired) {
            return CredentialStatus::Expired;
        }
        if ($failedLast && ($category?->needsAction() === true || $category === FailureCategory::Quota || $row->transportFailures >= self::TRANSPORT_FAILURES_FAILING)) {
            return CredentialStatus::Failing;
        }
        if ($source === CredentialSource::Env) {
            return CredentialStatus::Warning;
        }
        if ($row instanceof CredentialHealthRow && $row->lastSuccessAt !== null && $row->lastSuccessAt > $now->getTimestamp() - self::OK_WITHIN_DAYS * 86_400) {
            return CredentialStatus::Ok;
        }

        return CredentialStatus::Unknown;
    }

    private function clientSecret(SlackAppConfig $config, ?CredentialHealthRow $row): CredentialHealthReport
    {
        $source  = CredentialSource::tryFrom($config->source) ?? CredentialSource::None;
        $known   = $source !== CredentialSource::None && !$config->incomplete;
        $row     = $known ? $row : null;
        $failure = $row instanceof CredentialHealthRow && $row->lastFailureAt !== null;
        $failing = $failure && ($row->lastSuccessAt === null || $row->lastFailureAt >= $row->lastSuccessAt);

        return new CredentialHealthReport(
            key: CredentialHealthKeys::clientSecret($this->defaultApp),
            kit: CredentialHealthKeys::KIT,
            provider: CredentialHealthKeys::PROVIDER,
            kind: CredentialKind::ClientSecret,
            tenantKey: null,
            source: $source,
            status: match (true) {
                !$known                           => CredentialStatus::Unknown,
                $failing                          => CredentialStatus::Failing,
                $source === CredentialSource::Env => CredentialStatus::Warning,
                default                           => CredentialStatus::Ok,
            },
            label: self::LABEL_CLIENT_SECRET,
            lastSuccessAt: self::date($row?->lastSuccessAt),
            lastFailureAt: $failure ? self::date($row->lastFailureAt) : null,
            lastFailureCategory: $failure ? FailureCategory::Auth : null,
            lastFailureCode: $failure ? CredentialHealthRecorder::INVALID_CLIENT : null,
            manageRoute: $this->manageRoute,
            manageRouteParameters: $this->manageRoute !== null ? $this->manageRouteParameters : [],
        );
    }

    private function tokenReport(string $key, string $label, ?CredentialHealthRow $row, ?SlackInstallation $instance, DateTimeImmutable $now): ?CredentialHealthReport
    {
        $source    = $row instanceof CredentialHealthRow || $instance instanceof SlackInstallation ? CredentialSource::Db : CredentialSource::None;
        $category  = $row?->lastFailureAt !== null ? (FailureCategory::tryFrom((string) $row->failureCategory) ?? FailureCategory::Other) : null;
        $revokedAt = $row->revokedAt ?? $instance?->revokedAt?->getTimestamp();
        $failure   = $category instanceof FailureCategory && $row instanceof CredentialHealthRow;

        try {
            return new CredentialHealthReport(
                key: $key,
                kit: CredentialHealthKeys::KIT,
                provider: CredentialHealthKeys::PROVIDER,
                kind: CredentialKind::OAuthToken,
                tenantKey: null,
                source: $source,
                status: self::status($source, $row, $category, $revokedAt, $now),
                label: $label,
                lastSuccessAt: $source !== CredentialSource::None ? self::date($row?->lastSuccessAt) : null,
                lastFailureAt: $failure ? self::date($row->lastFailureAt) : null,
                lastFailureCategory: $failure ? $category : null,
                lastFailureStatusClass: $failure && $row->failureStatusClass !== null && preg_match(CredentialHealthReport::STATUS_CLASS_PATTERN, $row->failureStatusClass) === 1 ? $row->failureStatusClass : null,
                lastFailureCode: $failure && in_array($row->failureCode, self::CODES, true) ? $row->failureCode : null,
                revokedAt: $source !== CredentialSource::None ? self::date($revokedAt) : null,
                manageRoute: $this->manageRoute,
                manageRouteParameters: $this->manageRoute !== null ? $this->manageRouteParameters : [],
            );
        } catch (InvalidCredentialHealthReport) {
            // Fixed message and the key family only: the refused value is never logged.
            $this->logger->warning('Slack credential skipped from the credential health report ({family}).', ['family' => str_starts_with($key, CredentialHealthKeys::INSTALLATION_PREFIX) ? 'installation' : 'bot_token']);

            return null;
        }
    }

    private static function date(?int $timestamp): ?DateTimeImmutable
    {
        return $timestamp !== null ? new DateTimeImmutable('@' . $timestamp) : null;
    }
}
