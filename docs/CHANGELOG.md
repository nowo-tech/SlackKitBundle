# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## Table of contents

- [[Unreleased]](#unreleased)
- [[1.14.3] - 2026-12-30](#1143---2026-12-30)
  - [Fixed](#fixed)
- [[1.14.2] - 2026-12-28](#1142---2026-12-28)
  - [Fixed](#fixed-1)
  - [Changed](#changed)
- [[1.14.1] - 2026-12-27](#1141---2026-12-27)
  - [Fixed](#fixed-2)
- [[1.14.0] - 2026-12-27](#1140---2026-12-27)
  - [Added (credential health)](#added-credential-health)
- [[1.13.1] - 2026-12-27](#1131---2026-12-27)
  - [Fixed](#fixed-3)
  - [Security](#security)
  - [Documentation](#documentation)
- [[1.13.0] - 2026-12-27](#1130---2026-12-27)
  - [Added](#added)
  - [Changed](#changed-1)
  - [Security](#security-1)
- [[1.12.1] - 2026-12-19](#1121---2026-12-19)
  - [Fixed](#fixed-4)
  - [Changed](#changed-2)
- [[1.12.0] - 2026-12-19](#1120---2026-12-19)
  - [Added](#added-1)
- [[1.11.0] - 2026-12-16](#1110---2026-12-16)
  - [Added](#added-2)
- [[1.10.0] - 2026-12-14](#1100---2026-12-14)
  - [Added](#added-3)
  - [Changed](#changed-3)
- [[1.9.0] - 2026-12-14](#190---2026-12-14)
  - [Added](#added-4)
- [[1.8.0] - 2026-12-02](#180---2026-12-02)
  - [Added](#added-5)
  - [Pre-tag audit ZHG](#pre-tag-audit-zhg)
  - [Fixed](#fixed-5)
  - [Changed](#changed-4)
- [[1.7.0] - 2026-11-20](#170---2026-11-20)
  - [Added](#added-6)
- [[1.6.1] - 2026-11-19](#161---2026-11-19)
  - [Fixed](#fixed-6)
- [[1.6.0] - 2026-11-19](#160---2026-11-19)
  - [Added](#added-7)
  - [Changed](#changed-5)
  - [Fixed](#fixed-7)
- [[1.5.1] - 2026-11-17](#151---2026-11-17)
  - [Tests](#tests)
  - [Documentation](#documentation-1)
- [[1.5.0] - 2026-11-17](#150---2026-11-17)
  - [Changed](#changed-6)
  - [Demo](#demo)
- [[1.4.0] - 2026-11-15](#140---2026-11-15)
  - [Added (spec 237, T000b: identities per workspace, link from a click)](#added-spec-237-t000b-identities-per-workspace-link-from-a-click)
  - [Changed](#changed-7)
  - [Security](#security-2)
- [[1.3.0] - 2026-11-14](#130---2026-11-14)
  - [Added (spec 237, T000a: several workspaces)](#added-spec-237-t000a-several-workspaces)
  - [Added (spec 237, T000c: message updates)](#added-spec-237-t000c-message-updates)
  - [Changed](#changed-8)
  - [Security](#security-3)
- [[1.2.1] - 2026-11-12](#121---2026-11-12)
  - [Fixed](#fixed-8)
  - [Changed](#changed-9)
- [[1.2.0] - 2026-11-10](#120---2026-11-10)
  - [Added](#added-8)
  - [Documentation](#documentation-2)
- [[1.1.0] - 2026-11-08](#110---2026-11-08)
  - [Added](#added-9)
- [[1.0.1] - 2026-11-05](#101---2026-11-05)
  - [Documentation](#documentation-3)
- [[1.0.0] - 2026-11-05](#100---2026-11-05)
  - [Added](#added-10)
  - [Security (REQ-SEC-004 audit, appendix FS)](#security-req-sec-004-audit-appendix-fs)
  - [Interim decisions (aligned with symfony-beacon 1.122.1)](#interim-decisions-aligned-with-symfony-beacon-11221)
  - [Notes / deviations from contract v1.1](#notes--deviations-from-contract-v11)

## [Unreleased]

### Documentation

- How a host application adds its own fields to the Slack settings page with InstanceSettings 1.28
  `attached_sections` ([USAGE.md](USAGE.md#your-own-fields-on-the-slack-settings-page-instancesettings-128)).

### Tests

- Functional test of that recipe (shown and saved under its own key, permission of the attached section, environment
  lock), skipped below instance-settings 1.28. The development lock moves to instance-settings 1.28.0; `require-dev`
  and `conflict` are unchanged.
- The replay guard test no longer builds an empty `CombinedStore`, which Symfony 7.4.28, 8.1.16 and 8.2.3 refuse.

## [1.14.3] - 2026-12-30

### Fixed

- The container compiles when credential health is on in several bundles. The extension registered
  `CredentialHealthReporterInterface` (of nowo-tech/credential-health-contract) for autoconfiguration, and Symfony
  accepts that from one extension only (`merge() does not support merging autoconfiguration for the same
  class/interface`). A compiler pass now does it, and adds the tag only when it is missing. Autoconfigured reporters
  get the tag as before.
- Credential health: on MySQL / MariaDB the dedicated session commits the outcomes also when an init command of the
  application (`SET autocommit=0`) turns the server session's autocommit off, and the report never reads an old
  snapshot. An explicit `health.connection` with autocommit off is not written on (logged): no row lock stays behind.
- Credential health: with a primary / replica connection the separate session is a plain connection to the primary, so
  an outcome is read where it is written, never on a replica that lags.
- Credential health: the session check compares the native connections, then the session ids read on them, and runs nothing through the
  configured DBAL connection, whose state and errors stay the application's. An id that cannot be read counts as not
  checked.
- Credential health: a dedicated session that is not checked and has a transaction open is left alone; the outcome is
  not written (logged). The same for an explicit `health.connection` inside a transaction begun by an SQL statement.

[1.14.3]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.14.3

## [1.14.2] - 2026-12-28

### Fixed

- The dedicated health connection always commits its writes, whatever the host's auto_commit setting.
- Credential health: when the configured connection was not connected yet as the separate session was opened, the
  session ids are now compared on the first write after it connects (and again after a reconnect of either
  connection); a matching id is read a second time before it counts. Until the check, each MySQL / MariaDB write sets
  `innodb_lock_wait_timeout` to 2 s for that write only and restores the previous value afterwards. If the separate
  session turns out to be the configured connection's session, the outcome is not written and a `warning` is logged
  (then `debug`); the host gets no exception, and the report reads under the shared-connection rules.

### Changed

- Credential health: the warning logged when clearing the client secret's outcome fails, after the app credentials
  were saved, now reads `Slack client secret health outcome could not be cleared after the app credentials changed`
  (it said `could not be recorded`).
- Documentation: on PHP-FPM the separate health session is opened per request that records an outcome (count it in
  `max_connections` and poolers per concurrent request, not per process). With DAMA's static driver (8 and later)
  in tests, the separate session is DAMA's static session: outcomes written before the test's connection is opened
  join the DAMA transaction, later ones are refused with a `warning`; set `health.enabled: false` in `when@test`.
  Behind PgBouncer in transaction pooling, ProxySQL or a primary / replica connection, session ids can coincide.

[1.14.2]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.14.2

## [1.14.1] - 2026-12-27

### Fixed

- Credential health: health writes always use a separate database session, also with persistent connections
  (`persistent: true`, `PDO::ATTR_PERSISTENT`, a mysqli `p:` host, primary / replica parameters included). When the
  configured connection is already open, the separate session is checked to report another server session id; if it
  does not, the shared-connection rules apply (no write inside a transaction).
- Credential health: on MySQL / MariaDB the separate session waits at most 2 s for a row lock
  (`innodb_lock_wait_timeout`), as PostgreSQL already did with `lock_timeout`.
- Credential health: a write skipped because a shared `health.connection` is inside a transaction is logged at
  `notice` once per process, then at `debug`.
- Credential health: saving new app credentials in the Slack settings section clears the client secret's recorded
  outcome (an `invalid_client` for the old secret no longer shows the new one as failing).
- Credential health: an `app_uninstalled` / `tokens_revoked` event is recorded for the report even when a
  `SlackInstallationRevokedEvent` listener throws.

[1.14.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.14.1

## [1.14.0] - 2026-12-27

### Added (credential health)

- Credential health ([nowo-tech/credential-health-contract](https://github.com/nowo-tech/credential-health-contract)
  0.1, Symfony Beacon spec 331 wave 2): `Health\SlackCredentialHealthReporter` (kit `slack-kit`) reports the default app's
  client secret (`slack.client_secret.<app>`, source db / env / none), the instance bot token
  (`slack.bot_token.<app>`) and every workspace bot token with a recorded call (`slack.installation.<app>.<team>`),
  with status, last success, last failure (category, HTTP status class, Slack code) and revocation; one query, no
  outbound call, no tenant key (installations are shared through the host's bindings). Registered with the contract
  tag when `health.enabled` (default `true`).
- The Web API client records the outcome of each call that used a bot token (`Health\CredentialHealthRecorder`):
  `invalid_auth` / `not_authed` → auth, `token_revoked` / `account_inactive` → revoked, `token_expired` → expired,
  `ratelimited` and HTTP 429 → quota, `missing_scope` → other, no answer or HTTP 5xx → transport. Outcome changes are
  written at once, the same outcome at most once a minute per credential (plain read, decision in PHP, then a
  conditional update or insert; no locking read). A recording failure is logged and never breaks the call.
- `CredentialRevokedEvent` (contract) is dispatched once per transition when Slack answers `token_revoked` or
  `account_inactive`, or sends an `app_uninstalled` / `tokens_revoked` event, after the revocation is stored, when an
  event dispatcher is available (a failing listener is logged). A success clears the revocation only when its call
  started after it. A single `invalid_auth` is not a revocation.
- The "Add to Slack" callback records `invalid_client` against the default app's client secret (`failing` until an
  exchange succeeds).
- Table `slack_kit_credential_health` on a DBAL connection (`health.connection`, default
  `doctrine.dbal.default_connection`; without one nothing is recorded), added to the ORM schema for
  `doctrine:migrations:diff`. Writes use a dedicated session of the default connection's database (never a host
  transaction; PostgreSQL `lock_timeout` 2 s); an explicit `health.connection` is used as is and skipped while in a
  transaction. Options `health.enabled`, `health.connection`, `health.table`, `health.manage_route`,
  `health.manage_route_parameters`. See UPGRADING for the deploy order and the DDL.
- CI: the store and process-race tests (including races inside overlapping host transactions) run on MySQL 8.4,
  MariaDB 11.4 and PostgreSQL 16 / 17, with DBAL 3 and 4.

[1.14.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.14.0

## [1.13.1] - 2026-12-27

### Fixed

- **Slack app credentials are saved all together or not at all**: a save of the Slack settings section that would
  leave one or two of `app_id`, `client_id` and `client_secret` stored is refused. Nothing is saved, and the form
  shows the error on each missing field (the API and import refuse the save with `InvalidSettingValueException`). A
  blank client secret keeps the stored one; to go back to the environment, clear all three. A save that does not
  change any of the three is not affected, so a partial set stored by 1.13.0 does not block other changes; it stays
  "not configured" and the ingress keeps refusing the default installation's requests until it is completed or
  cleared.

### Security

- The configured client secret is kept by `SlackAppConfigProvider` as a `SlackSecret` from the start, so a dump of the
  provider (`var_dump()`, `print_r()`, VarDumper, the profiler) no longer shows it.

### Documentation

- The `apps.*.app_id` / `client_secret` configuration help and the `SlackAppRegistry` docblock mention that the Slack
  settings section overrides the default app's credentials.

[1.13.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.13.1

## [1.13.0] - 2026-12-27

### Added

- **Slack app credentials in the database** (owner decision via Symfony Beacon, 2026-12-27): the default app's
  `app_id` and `client_id` (plain) and `client_secret` (encrypted, **write-only**: never echoed back, no reveal
  action) are new fields of the Slack settings section (`slack`, or `credentials.settings_section`). They resolve
  `db_then_env` **as a unit**: when any of the three is stored in the section, all three come from the section and an
  incomplete set means "not configured" ("Add to Slack" off), never completed from the configuration; when none is
  stored, `apps.<default_app>.app_id / client_id / client_secret` (the `%env()%` values) apply exactly as before. See
  [CONFIGURATION](CONFIGURATION.md#app-credentials-in-the-slack-settings-section-113).
- **`Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface`** (public service, default
  `SlackAppConfigProvider`): `current(): SlackAppConfig`, `isOAuthReady()`, `source()` (`db` / `env` / `none`),
  `clientId()` and the server-side `clientSecret(): ?SlackSecret` for host OAuth flows (e.g. a user-token OAuth).
  Resolved on every call (nothing memoised or compiled into the container): a saved value applies to the next use in
  FPM and in FrankenPHP worker mode without a restart. Value object `SlackAppConfig` (`source`, `appId`, `clientId`,
  `clientSecret`, `incomplete`, `isOAuthReady()`).
- **`SlackAppRegistry::config(string $app): SlackAppConfig`**: one read of an app's credentials; `appId()`,
  `clientId()`, `clientSecret()` and `canInstall()` delegate to it, so "Add to Slack" (`canInstall`, the Twig action,
  `start` and `callback`) follows a saved change without a restart and uses one snapshot per request.
- **Source notice** in the Slack settings section: where the app credentials come from (this section, the
  environment, not configured, incomplete or unreadable), never a value.
- `SlackSecret::tryClientSecret()`; `SlackKitSettings::SOURCE_SETTINGS_SECTION` (`settings_section`): the source of
  `apps.<name>.app_id`, `client_id` and `client_secret` in `SlackKitSettings::SETTINGS` (no longer env-only).

### Changed

- **Ingress `api_app_id` check**: for an installation that records no app id, the expected app id is the resolved
  credentials' one (the section's when stored). While the section holds an **incomplete** set (or cannot be read) the
  check **fails closed** (403 `App mismatch`, log reason `app_credentials`) instead of being skipped or using the
  configured app id. Installations that record their own app id (every "Add to Slack" installation) are unaffected.

- **Demo e2e**: the Playwright image of `demo/symfony8` (`make test-e2e`, `make demo-screenshots`) is aligned with
  `@playwright/test` 1.65.1 (`mcr.microsoft.com/playwright:v1.65.1-jammy`); the settings screenshot shows the new
  fields.

### Security

- The stored client secret is an Instance Settings secret: encrypted at rest, rendered empty in the form ("leave
  blank to keep"), never revealable, and audited as `{changed: true}` in `SettingsChangedEvent::$changes` (the
  plain `app_id` / `client_id` as `{from, to}`). A section that cannot be read never falls back to the environment
  (the section may hold another app's credentials) and its warning carries the exception class only.

[1.13.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.13.0

## [1.12.1] - 2026-12-19

### Fixed

- **Logs:** every logged exception class (event, action and unfurl handler failures, the instance-settings read
  warning and the redacted transport message) is cut at the first NUL byte, so an anonymous exception class no longer
  writes the path of its defining file.

### Changed

- **Docs:** the CONFIGURATION rule on the framework client now says that the profiler (debug) shows the
  `Authorization` header and that the HttpClient logger writes the method and URL, never a header, at `info` level in
  production too. The counting-decorator text notes that the decorator also sees the OAuth exchange and must never
  record `$options`.

[1.12.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.12.1

## [1.12.0] - 2026-12-19

### Added

- **`http_client`** (Symfony Beacon spec 223 E): optional service id of the HttpClient of the Web API calls
  (`https://slack.com/api/…`), e.g. a scoped client or one decorated to count outbound calls. Default `null` keeps
  the framework `http_client`. Incoming webhooks, `response_url` replies and the OAuth exchange always stay on the
  logger-free `nowo_slack_kit.webhook_http_client` (decorate it to count them). Every call still sets its own URL,
  `max_redirects: 0`, timeouts, TLS verification and response cap. See [CONFIGURATION](CONFIGURATION.md#http_client).
- Every outbound call now sets `verify_peer` and `verify_host` to `true` itself, so a client with TLS verification
  off by default cannot turn it off for Slack calls.

[1.12.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.12.0

## [1.11.0] - 2026-12-16

### Added

- Link unfurling (SK-UNFURL), opt-in: with `ingress.link_unfurl_resolver` set to a service implementing
  `Nowo\SlackKitBundle\Unfurl\SlackLinkUnfurlResolverInterface::unfurl(string $teamId, string $slackUserId, list<string> $urls): array<string, SlackUnfurlCard>`,
  verified `link_shared` events on the existing Events API route are unfurled with `chat.unfurl` using the bot token
  of the event's workspace. Only the URLs the host returns a card for are unfurled; no card, no Slack call. Runs in
  the Messenger worker with `ingress.async: true`, inline otherwise (`chat.unfurl` capped at 2 seconds). Resolver
  failures, Slack refusals and `429` rate limits (remembered per workspace with `Retry-After`) are logged without URLs
  or tokens and the unfurl is dropped.
- `Unfurl\SlackUnfurlCard` (title, excerpt, optional `https:` link, footer and `https:` thumbnail): every field
  cleaned and length-limited, text escaped for Slack mrkdwn (`&`, `<`, `>`) so a crafted title cannot produce
  `<!channel>`, mentions or links.
- `Unfurl\SlackUnfurlApiInterface` (`chat.unfurl`), implemented by `SlackApiClient` and aliased publicly;
  `Unfurl\SlackUnfurlTarget` (posted message or `unfurl_id` + `source`).
- Pre-tag audit ZLM folded in: any failure of the unfurl step (cache, installation store, resolver, Slack) is caught
  and logged with its class and reason code only, so the event is never answered 500 and its listeners never run
  twice; inline (`ingress.async: false`) the resolver has a 0.8-second budget (`LinkUnfurler::INLINE_RESOLVER_BUDGET`)
  after which the unfurl is skipped; card fields also lose Unicode format characters (bidi overrides, zero-width
  characters, BOM); URL, timestamp, `unfurl_id` and `source` checks no longer accept a trailing newline. Docs: the
  3-second answer of inline mode (`ingress.async: true` recommended in production), resolving the
  `(teamId, slackUserId)` pair (Slack Connect / Enterprise Grid), cards visible to external organisations in Slack
  Connect channels.
- Documentation: Slack app manifest additions (`links:read`, `links:write`, `link_shared`, `unfurl_domains`) in USAGE,
  INSTALLATION and CONFIGURATION; SECURITY section "Link unfurling (1.11)".

[1.11.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.11.0

## [1.10.0] - 2026-12-14

### Added

- Runtime settings through a provider port (REQ-RUNTIME-004): `Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface::current(): SlackKitConfig`
  serves `default_locale`, `api.timeout`, `api.max_duration`, `api.max_response_bytes`, `rate_limit.max_retry_after`,
  `rate_limit.max_attempts`, `channels.cache_ttl` and `channels.max_pages`. The Slack clients, the channel directory,
  the Messenger retry middleware, the interactions router and the account linkers ask it on every use, so a value
  saved in the database applies to the next use without a cache clear or a worker restart. `SlackKitConfig` clamps
  every value to the configuration ranges (a provider is never trusted).
- `ConfiguredSlackKitConfigProvider` (default: the bundle configuration, the 1.9 behaviour) and, with the new env-only
  `runtime_settings.source: instance_settings`, `InstanceSettingsSlackKitConfigProvider` and the `slack_kit` Instance
  Settings section (7 languages). It reads only the runtime keys, falls back field by field to the configuration and,
  on a store error, to the whole configuration (the log carries the exception class only). A host can alias the port
  to its own provider instead.
- `SlackKitSettings::SETTINGS` / `settings()` / `runtimeKeys()`: every configuration setting with its type, default,
  secret flag, env-only flag and source; docs/CONFIGURATION.md has the same table. Security controls, wiring switches,
  rate limiters, token lifetimes and `kernel.secret` are env-only and never read from the database.
- `SlackApiClient::USER_AGENT` (the default `User-Agent`, unchanged).
- `conflict` with `nowo-tech/instance-settings-bundle` < 1.25 (the version the runtime settings provider and section
  are tested with).
- The configured `default_locale` is passed through unchanged, as in 1.9 (`en_US.UTF-8` keeps working); only a locale
  from the database must match `SlackKitConfig::LOCALE_PATTERN`. `credentials.settings_section: slack_kit` with
  `runtime_settings.source: instance_settings` fails the build (pre-tag audit ZJP).
- Each consumer takes an optional trailing `?SlackKitConfigProviderInterface $settings` constructor argument; without
  it the configured values apply as before (no BC break).

### Changed

- Dependency updates (2026-12) and the code/test fixes the new tool versions require; no runtime change.
- composer.lock refreshed within the existing constraints (dev tooling and transitive packages).

[1.10.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.10.0

## [1.9.0] - 2026-12-14

### Added

- Channel picker of a bound workspace (Symfony Beacon spec 275, T001): `SlackChannelDirectoryInterface::postableChannels(SlackOwnerScope, SlackInstallationKey, bool $refresh = false)`
  returns `list<SlackChannel>` (`id`, `name`, `isPrivate`, `isMember`): public channels and the private channels the
  bot is in, archived excluded, sorted by name, through `conversations.list` with cursor pagination
  (`channels.max_pages`). The scope must be bound to the workspace (`SlackApiException('not_bound')` otherwise, before
  any Slack call); the list is cached per (scope, workspace) for `channels.cache_ttl` seconds (default 120) with
  `refresh` and `forget()`. Registered when `installations.binding_store` is set. Needs the bot scopes
  `channels:read` and `groups:read`.
- `SlackChannelListerInterface::listChannels(SlackInstallationKey, ?string $cursor, int $limit)` (one page,
  `SlackChannelPage`), implemented by `SlackApiClient`; `conversations.list` is sent form-encoded.
- `SlackChannelListerInterface` is always registered (next to `SlackApiClientInterface`) and documented as the
  low-level reader without scope or binding checks. The channel cache key is a SHA-256 of (scope, workspace). A list
  cut at `channels.max_pages` is cached as it is and logged as a warning.
- `nowo_slack_kit.channels` configuration (`cache_ttl`, `max_pages`, `cache_pool`).
- `Blocks::staticSelect(string $actionId, array $options, ?string $placeholder = null, ?array $initialOption = null)`
  and `Blocks::option(string $text, string $value, ?string $description = null)` (Symfony Beacon spec 275 T001 /
  T006, the Assign dropdown): options carry `nsk1` values (at most 150 characters, signed for the select's
  `action_id`); a choice is routed to the handler of that `action_id` like a button click, with the option's data.
  Tampered, foreign-workspace, other-key, other-action and unsigned option values are refused; select values are never
  legacy values. `ButtonValueCodec::actionValue(array $action)` reads `value` or `selected_option.value`
  (also used by `UnverifiedPayloadPeek`). Limits `Blocks::MAX_OPTIONS` (100), `MAX_OPTION_TEXT` (75),
  `MAX_OPTION_DESCRIPTION` (75), `MAX_OPTION_VALUE` (150), `MAX_PLACEHOLDER_TEXT` (150).
- Tests that a root post and a thread reply (`SlackMessage::$threadTs`) return their `PostedMessage` (`channel`, `ts`)
  and that `updateMessage()` edits by channel and `ts` without `thread_ts`; USAGE section on threads and `ts`.

[1.9.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.9.0

## [1.8.0] - 2026-12-02

### Added

- `credentials.settings_section: true` (1.8, Symfony Beacon spec 237 T001; default off): a host installation store
  (`credentials.store: <service id>`) keeps the InstanceSettings **Slack** section (`bot_token` and `signing_secret`
  encrypted and write-only, `team_id`, `allow_email_lookup`) and *Test connection* as its **default installation**.
  Requires `nowo-tech/instance-settings-bundle` (the build fails without it); refused with the `instance_settings`
  and `memory` stores. A section name (the 1.7 meaning) and `false` keep the 1.7 wiring unchanged.
- `Settings\SlackSettingsSectionInstallation` (public service, autowirable): what the host store delegates the
  default installation to — `handles()`, `find()`, `findSigningSecret()`, `save()` (the workspace id *Test connection*
  finds) and `markRevoked()`, which **refuses** to clear the section on `app_uninstalled` / `tokens_revoked`: it logs a
  warning on the `slack` channel (never a secret) and the credentials stay until an administrator removes the bot
  token in the section. Nothing is memoised (FrankenPHP worker mode).
- `settings.slack.notice_host_store` (7 locales): with a host store, the section says that an uninstall does not
  clear its credentials.
- Workspace name of the default installation (Beacon, spec 237 T001): every successful *Test connection* stores the
  `team` name `auth.test` returns in the section's new read-only `team_name` field (a failed test leaves it
  unchanged), and `InstanceSettingsInstallationStore` (also read through `SlackSettingsSectionInstallation`) returns it
  as `SlackInstallation::$teamName`. A section saved before 1.8 has no `team_name`: `teamName` stays null until the
  next successful test. `SlackInstallation::withTeamName()`; `settings.slack.team_name` / `team_name_help`
  (7 locales).

### Pre-tag audit ZHG

- ZHG-M1: `SlackSettingsSectionInstallation::handles()` claims a key that names a workspace only while the section
  holds a well-formed bot token (the key without a workspace stays the section's). A section with a workspace id and
  no token no longer shadows the host's own installation of that workspace, so "remove the bot token" really hands the
  workspace back to the host storage.
- ZHG-L1: "Add to Slack" is refused (`install.refused.default_installation`, 7 locales) when the workspace's existing
  installation is the default one (stored without a workspace, such as the settings section of a host store).
- ZHG-I1/I2/I3: UPGRADING notes the new build error for `settings_section: true` with the `instance_settings` or
  `memory` store; USAGE documents that the default installation is never marked revoked (the revocation event repeats
  and the workspace check passes until the token is removed); SECURITY names the exception as the contract's "revoked
  is never usable" guarantee and USAGE notes the effect on the contract test case.

### Fixed

- ZHG-L2 (since 1.0, no GHSA): the settings section and *Test connection* used the app `default` instead of the
  configured `default_app`, so a host with another `default_app` saw "not configured" and no *Test connection*. They
  now use `new SlackInstallationKey(<default_app>)`.
- ZHG-L3 (since 1.0, no GHSA): *Test connection* reported success when the bot token belonged to another workspace than
  the saved `team_id`. It now flashes a warning (`flash.test_team_mismatch`, 7 locales) and changes nothing (no
  workspace id or name written).

### Changed

- PHP 8.6: `composer.json` allows PHP below 8.7 (was below 8.6). CI adds a forward-compatibility workflow with a
  PHP 8.6 cell and a Symfony 8.2 cell (both stable, no allowed failures).
- demo: the demo runs inside UiKit's demo platform shell (`@NowoUiKit/demo_platform/layout.html.twig`, UiKit ^2.60): shared top bar, aside navigation and section cards, no demo masthead markup; the Web Debug Toolbar and the CDN hot-reload scripts are off in the demo and its README screenshots. Demo only, no release.
- Demo: Symfony 8.2.

[1.8.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.8.0

## [1.7.0] - 2026-11-20

### Added

- `Api\IncomingWebhookClientInterface` (REQ-ARCH-001): `IncomingWebhookClient` implements it and the container aliases it (public) to the class. Hosts should type-hint the interface; the class id keeps working. No BC break.

[1.7.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.7.0

## [1.6.1] - 2026-11-19

### Fixed

- `ReplayGuard`: the run-time in-memory SQLite check no longer breaks every Slack request if Symfony Lock renames or hides the private `PdoStore::$dsn` / `DoctrineDbalStore::$conn` properties; an unreadable property now means "cannot tell" and the store is trusted as configured (the build-time DSN check still refuses `:memory:` DSNs).

[1.6.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.6.1

## [1.6.0] - 2026-11-19

### Added

- `docs/CONCURRENCY.md` (REQ-RUNTIME-003): the write paths, every lock with its TTL and release, the lock store × cache pool matrix for one and several servers, the rule-6 answers, the host options and the residual risks.
- `LinkResult::Busy` (`link.result.busy`, 7 locales): a link request that loses the (workspace, member) or (account, workspace) lock to another request in flight. The account and link-from-click forms answer it with their usual `303` + flash, plus `X-Conflict-Code: CONFLICT_001` and `Retry-After: 1`; nothing was written and the link token is not burned, so a retry is safe.
- Race tests with real OS processes (`symfony/process`): the request-signature replay check, the Events API `event_id` claim and the "Add to Slack" state claim let exactly one of four processes win on a shared `FlockStore` and on a shared expiring `PdoStore`; a store per server lets each server win once (documented multi-server risk).
- CI: a "Demo lock" job checks that the demo's `composer.lock` satisfies the bundle's requirements.

### Changed

- A lost link lock answers `LinkResult::Busy` instead of `LinkResult::Unavailable` (`AccountLinker::claim()` / `findByEmail()`, `ClickLinker::confirm()`).
- The link locks are created with `autoRelease: false` and released only in `finally`; a failed release is logged and the lock expires after its TTL, the answer is kept.

### Fixed

- An unreachable replay lock store no longer ends a Slack request with an uncaught `LockAcquiringException` (500): the interactions and events endpoints fail closed with `503` + `Retry-After: 5`, without handling the request.
- An unreachable lock store no longer ends the "Add to Slack" callback with a 500: the state is spent, the code is never exchanged, nothing is installed, and the flash `install.flash.unavailable` asks to start again.
- An unreachable lock store no longer ends a typed claim, an e-mail lookup or a link-from-click confirmation with a 500: they answer `LinkResult::Unavailable` with nothing written.
- A failed release of the `event_id` claim after a failed handler no longer replaces the `500 Event handling failed` answer with an exception; it is logged.
- A raw store exception from the `exists()` check that `Lock::release()` runs after `delete()` (a `PDOException` or `RedisException`, not wrapped by symfony/lock) no longer turns a saved link or a failed event's answer into a 500: every release failure is caught, logged by class only, and the answer is kept (audit UR-1).
- An in-memory SQLite lock store (`sqlite::memory:`, `sqlite:///:memory:`, a `PdoStore` DSN or a DBAL connection with `memory: true` / path `:memory:`) is refused outside debug and test like the other process-local stores (audit UR-2).
- The request-signature claim lasts `2 × max_skew_seconds + 1` seconds, so it also covers the last whole second of the accepted window (audit UR-3).

[1.6.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.6.0

## [1.5.1] - 2026-11-17

### Tests

- Compiled-kernel test (`MessengerHandlerTest`): with `ingress.async: true`, `EventsHandler` (`#[AsMessageHandler]`) is tagged `messenger.message_handler` exactly once; with `ingress.async: false` (default) no handler is registered (audit SE follow-up).

### Documentation

- UPGRADING: note the `twig/extra-bundle` and `twig/string-extra` requirements added in 1.5.0.
- CHANGELOG: the duplicate `### Changed` heading of 1.5.0 is merged.

[1.5.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.5.1

## [1.5.0] - 2026-11-17

### Changed

- `EventsHandler` carries `#[AsMessageHandler]` and is registered through autoconfiguration (only with `ingress.async: true`) instead of an explicit `messenger.message_handler` tag (REQ-MSG-001); the handler is registered exactly as before.
- `twig/extra-bundle` and `twig/string-extra` are required: the bundle ships a Twig template (REQ-TWIG-004).
- README: FrankenPHP Friendly Worker Mode banner (REQ-DOCS-017) and the measured PHP coverage (REQ-TEST-007)
- Spec Kit: the 41 `src/` files added since the baseline review are mapped in `code-inventory.md` (REQ-SPECKIT-001 / REQ-SPECKIT-003)

### Demo

- The demo shell is UiKit's admin layout with UiKit's default theme (REQ-DEMO-014): the Bootstrap 5 / Bootstrap Icons CDN shell, the token override and the bridge layout are gone; the instance settings pages render in the same shell.
- The demo forms are FormKit forms (`App\Form\DemoActionType`, profile `demo`, REQ-DEMO-015); the demo requires `nowo-tech/ui-kit-bundle` `^2.53` and `nowo-tech/form-kit-bundle` `^2.23`; README WebP screenshots recaptured (REQ-DEMO-013). No bundle runtime change.

[1.5.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.5.0

## [1.4.0] - 2026-11-15

Target: **1.4.0** (minor; no breaking change, see [UPGRADING.md](UPGRADING.md#to-140)). Symfony Beacon spec 237,
task T000b.

### Added (spec 237, T000b: identities per workspace, link from a click)

- Several Slack identities per account, one per workspace: the port `SlackIdentityLinksInterface` (extends
  `SlackIdentityStoreInterface` with `linksOf()`, `removeLinkIn()`, `accountLabel()`) and its contract test case
  `SlackIdentityLinksContractTestCase`.
- **Link from a click** (`linking.from_click`, off by default): an unlinked clicker of a Slack-signed click gets an
  ephemeral "Link my account" button with a signed, single-use link (10 minutes; workspace, member, installation).
  The page (`GET {ui.prefix}/account/slack/link/{token}`, UiKit confirm page, sign-in required) shows the workspace and
  the member's Slack display name; *Confirm* (`POST`, CSRF) links the identity **only when the member's e-mail, read
  through that installation, is a verified e-mail of the account** (host port `SlackVerifiedEmailCheckerInterface`,
  value `SlackVerifiedEmailCheck`), unless the installation opts in to `allowUnverifiedLinkConfirm`; the member then
  gets a DM "linked to <account> — not you? Unlink". `ClickLinkerInterface` (public alias) for hosts with their own
  pages; `SlackIdentityLinkedEvent`.
- Per-workspace unlink: `POST {ui.prefix}/account/slack/unlink/{team}` (CSRF), Twig `nowo_slack_kit_identities()`;
  `SlackAccountUnlinkedEvent::$teamId`.
- `SlackUserDirectoryInterface::userProfile()` (`users.info`, public alias) and `SlackUserProfile`;
  `SlackInstallation::$allowUnverifiedLinkConfirm`; `SlackLink::SOURCE_CLICK`; `LinkResult` cases `Linked`,
  `LinkExpired`, `EmailMismatch`, `EmailUnavailable`, `AlreadyLinkedInWorkspace`; translations in 7 locales.
- Audit PZ round 2: confirmations run under (workspace, member) and (account, workspace) locks and re-read inside
  them; `saveLink()` refuses a pair held by another account (`SlackIdentityConflictException`, contract test); the
  token is claimed after the checks; ASCII-only e-mail checks; `is_email_confirmed: false` refused
  (`LinkResult::EmailUnconfirmed`, `SlackUserProfile::$emailConfirmed`); sanitised plain-text DM label; the page no
  longer counts against the per-account limit. The 1.2 claim / e-mail lookup / confirm flows share the member lock
  and map a store conflict to `InUse` (R2-D1); the confirmation locks live `api.max_duration` + 10 s and the DM is sent
  after they are released.
- The "Link my account" offer names the configured link lifetime (`linking.from_click.ttl`, in minutes or seconds),
  pluralised in the 7 locales.

### Changed

- `ActorResolver` refuses a click whose workspace is not the installation's (one identity per workspace).
- A click refused for a missing actor answers with the "Link my account" offer when link-from-click is on (same 403
  body).

### Security

- Links are offered only for clicks signed by Slack through a configured app: never for resolver-verified or own-app
  clicks, nor legacy values. A verified identity of another account is never taken; an unverified claim yields only to
  an e-mail-proven link. Tokens use their own HKDF key, live at most 10 minutes and are claimed once with a lock.
  No e-mail, token or secret reaches the bundle's logs.

[1.4.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.4.0

## [1.3.0] - 2026-11-14

Target: **1.3.0** (minor; no breaking change, see [UPGRADING.md](UPGRADING.md#to-130)). Symfony Beacon spec 237
"Slack multi-workspace with identity", tasks T000a and T000c (T000b, identities per workspace and link from a click,
follows in 1.4.0).

### Added (spec 237, T000a: several workspaces)

- Installations keyed by **(app, enterprise?, workspace)**: `SlackInstallationKey` gains an optional
  `SlackEnterpriseId` (`key()` is `app:team` or `app:enterprise:team`), `workspaceKey()`, `sameWorkspace()` and
  `admits()`. `SlackInstallation` gains optional OAuth fields: enterprise, Slack app id, workspace name, granted scopes,
  installer, install time, refresh token and expiry (token rotation), revocation reason and the signing secret of a
  workspace's **own app** (FR-004), plus `storageKey()`, `withKey()`, `revoked()`, `withWorkspace()`, `hasScope()`,
  `isTokenExpired()`.
- Owner-scope **bindings**: `SlackOwnerScope` (host type + opaque id), `SlackInstallationBinding`, the port
  `SlackInstallationBindingStoreInterface` (`installations.binding_store`), `InMemoryInstallationBindingStore`
  (tests and demos) and the contract test cases `SlackInstallationBindingStoreContractTestCase` and
  `SlackMultiInstallationStoreContractTestCase`.
- **"Add to Slack"** (OAuth v2, `installations.oauth`, off by default): `POST <ui.prefix>/install/{app}/{type}/{id}`
  (CSRF) and `GET <ui.prefix>/install/callback`; the host authoriser port `SlackInstallAuthorizerInterface`
  (`SlackInstallAttempt`) decides who may install for a scope, at the start and again on the way back; signed,
  single-use state bound to the session and the account (10 minutes); grant checks (bot token, same Slack app,
  workspace install, required scopes, no token rotation); re-installing updates the token; `SlackOAuthClientInterface`
  (`oauth.v2.access`), `SlackInstallationCompletedEvent`; `apps.<name>.client_id` / `client_secret` (`%env()%` only);
  Twig `nowo_slack_kit_install_action()` and `nowo_slack_kit_install_redirect_url()`; translations in 7 locales.
- Own-app installations: a click or event whose app secret does not match is verified with the own-app secret of the
  installation named by its (unverified) workspace id, then checked against that installation's Slack app id.
- `SlackInstallationRevokedEvent::$bindings`: the bindings of the revoked installation (FR-006).
- Own-app trust (audit PZ-M1): `SlackInteraction::$verifiedByOwnApp` and `SlackInteractionReceivedEvent::$verifiedByOwnApp`;
  own-app clicks resolve no actor unless `installations.own_app_actors: true`; the optional host port
  `SlackActorFilterInterface` (`installations.actor_filter`, `SlackActorCandidate` with the installation key and trust
  source) has the last word on who may act; `ActorResolver::resolve()` takes the installation key.
- "Add to Slack" shows one translated message per refusal reason (`install.refused.*`, 7 locales; audit PZ-L1) and
  refuses a workspace with an active own-app installation (`own_app_installed`, PZ-L2).

### Added (spec 237, T000c: message updates)

- `MessageUpdate::withoutSpentButtons()`: the clicked message without its spent buttons (or every interactive
  element) plus a context line such as "Assigned to Ana"; `SlackInteractionReply::withSpentButtons()` uses it for a
  `chat.update` replacement.
- `SlackInteraction::$message` (`SlackOriginalMessage`, the clicked message from the verified payload) and
  `SlackInteraction::$responseUrl` (a redacted `SlackSecret` of kind `response_url`, `hooks.slack.com/actions` only).
- `SlackInteractionReply::viaResponseUrl()`: ephemeral answers, replacements and deletions through the click's
  `response_url` (no bot token; also for clicks verified by a host resolver); `ResponseUrlClientInterface` (public
  alias) with `SlackResponseUrlReply`.
- `SlackSecret` kinds `refresh_token`, `client_secret` and `response_url`.

### Changed

- The Web API client refuses a store answer whose workspace (or enterprise) is not the key's (`not_installed`) and an
  expired rotating token (`token_expired`), and remembers rate limits per workspace installation.
- `app_uninstalled` / `tokens_revoked` revoke an active installation **once**: a second revocation event for the same
  installation no longer dispatches `SlackInstallationRevokedEvent`, and `tokens_revoked` counts only when it names
  the installation's bot (when the installation knows its bot user id).
- The ingress checks the payload's enterprise against the installation's, and `api_app_id` against the installation's
  own Slack app id when it records one (else `apps.<name>.app_id` as before).
- `SlackInstallation` refuses a token of another kind than a bot token (it only ever worked with one).
- `composer test-coverage-100` now enforces **100%** (its name said 100, its script said 99). The CI coverage job already runs it, so the gate is 100% in CI too; the suite is at 100%.

### Security

- Cross-workspace isolation is enforced at every layer: an installation is found only by its own workspace key, the
  API client double-checks the store's answer, button values stay bound to their workspace, actors resolve only from a
  link of the click's workspace, and replies use the click's own installation. Covered by unit tests and a FrankenPHP
  worker test (one kernel, no resetter, two workspaces alternating).
- Own-app clicks never accept legacy unsigned button values (audit PZ-M2); `installations.own_app_actors: true`
  fails the build without `installations.actor_filter` (PZ-L6); `SlackEventReceivedEvent::$verifiedByOwnApp` and
  `HandleSlackEvent::$verifiedByOwnApp` flag own-app-signed Events API callbacks (PZ-L7). Own-app clicks never
  confirm an account link (PZ-L8). `HandleSlackEvent` messages queued by 1.2 still unserialise after the upgrade,
  through PHP `unserialize()` and Messenger's `PhpSerializer` (PZ-L9).
- An own-app installation without its Slack app id is never tried, and an own-app request must carry that app id
  (PZ-L5); one HMAC runs whether or not a workspace has an own-app secret (PZ-L4).
- The OAuth code, state, client secret and tokens never reach a log, an exception message or the session in clear
  (the session keeps the state's record with an account hash only).

[1.3.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.3.0

## [1.2.1] - 2026-11-12

Target: **1.2.1** (patch).

### Fixed

- Worker state (REQ-RUNTIME-002): the `memory` installation store (`credentials.store: memory`, tests and demos)
  kept the installations saved or revoked during a request until `kernel.reset`. A workspace-less lookup returns the
  app's first installation, so a later request for another workspace could get the previous workspace's installation
  (bot token). The new `InMemoryInstallationStoreBoundaryListener`, registered with the `memory` store, restores the
  initial state at the main `kernel.request`, `kernel.terminate`, Messenger received / handled / failed, and
  `console.terminate` of the outermost command only, outside any Messenger message or HTTP request (a depth counter
  plus in-flight message and request flags keep a command run in-process from another command, a message handler or
  a controller from clearing the outer unit). The store stays `ResetInterface` / `kernel.reset`; the boundary
  never builds it (`IGNORE_ON_UNINITIALIZED_REFERENCE`). Precondition: only where the services resetter does not run
  between units: a host that removes, replaces or bypasses `services_resetter` (or drives `http_kernel` directly),
  Messenger consumers started with `--no-reset`, and long-running console commands; with the stock kernel
  (`FRANKENPHP_RESET_KERNEL=false` included) `kernel.reset` already restored it before each request. The default
  `instance_settings` store and host stores are not affected. Affected: 1.0.0 to 1.2.0 with `store: memory` only.

### Changed

- `credentials.store: memory` is tests and demos only, never in production: the container build now fails with a
  `LogicException` when it is used with `kernel.debug` false outside the `test` env (as the replay lock store check
  already does). See UPGRADING.
- Worker test: `MemoryStoreWorkerTest` sends 1,000 requests through `http_kernel` (no services resetter) for two
  workspaces in alternation, each installing the app for its own workspace, and checks that no request sees the
  other's installation, the Messenger and nested console boundaries, and flat memory. Worker audit refreshed.

[1.2.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.2.1

## [1.2.0] - 2026-11-10

Target: 1.2.0 (DDD P2). See [UPGRADING](UPGRADING.md#to-120).

### Added

- `Nowo\SlackKitBundle\Interaction\ButtonValueCodecInterface` (`sign()`, `signUntil()`, `verify()`) and
  `Nowo\SlackKitBundle\Linking\AccountLinkerInterface` (`linkOf()`, `canFindByEmail()`, `claim()`, `findByEmail()`,
  `sendConfirmation()`, `confirm()`, `unlink()`), implemented by `ButtonValueCodec` / `AccountLinker` (still
  `final readonly`) and registered as public aliases of them. The interaction router, the account linker, the account
  link controller, the Twig extension and the *Confirm* handler now reference the interface ids.

### Documentation

- USAGE: new section "Using it from a DDD / hexagonal application" (where the bundle sits in a hexagonal host, the ports, events and DTOs to build an anti-corruption layer on, and the known limitations).

[1.2.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.2.0

## [1.1.0] - 2026-11-08

`linking.rate_limiter_cache_pool` chooses the cache pool of the linking limiters, and a pool that would switch the limits off (`NullAdapter`, or `ArrayAdapter` outside debug/test) fails the build (Beacon C9). Audit: Appendix IL and Delta IL, Pass.

### Added

- `linking.rate_limiter_cache_pool` (default `cache.app`): cache pool service id behind the four linking rate
  limiters, so a host can use `cache.rate_limiter` or a persistent pool in tests instead of redefining
  `nowo_slack_kit.linking.*.storage` services. The default keeps today's storage.
- `LinkingLimiterPoolPass` (audit IL-L2): the linking limiters' pool may not be a `NullAdapter` (any environment) or an
  `ArrayAdapter` (outside debug and test), since either one silently switches the claim, e-mail lookup and
  confirmation limits off. Applies to the default `cache.app` too.

[1.1.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.1.0

## [1.0.1] - 2026-11-05

Documentation only: lock DSN env fallback and the replay lock store in tests.

### Documentation

- Lock DSN fallback: `%env(default:REDIS_URL:SLACK_KIT_LOCK_DSN)%` does not work, because Symfony's `default:` env
  var processor takes a container **parameter** name as its fallback. CONFIGURATION ("Lock DSN with a fallback"),
  INSTALLATION and UPGRADING now show the working patterns: a parameter set to `%env(REDIS_URL)%` used as
  `%env(default:slack_kit_lock_dsn_fallback:SLACK_KIT_LOCK_DSN)%`, or `SLACK_KIT_LOCK_DSN=${REDIS_URL}` in `.env`
  (feedback from symfony-beacon adopting 1.0.0).
- Replay lock store in tests: the allowlist is skipped in debug and test, but a `flock` (or `semaphore`) store
  releases each claim as soon as it returns, so replays go through. Hosts are told to override the SlackKit lock
  resource with `in-memory` in the test environment and to call `KernelBrowser::disableReboot()` in tests that send
  the same request twice (a reboot builds a new, empty store). SECURITY residual risks and the demo comment say so;
  FrameworkBundle's default store is documented as `semaphore` (or `flock` without `ext-sysvsem`).

[1.0.1]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.0.1

## [1.0.0] - 2026-11-05

First release of **SlackKitBundle** (independent REQ-SEC-004 audit: appendix FS and its delta, Pass). Slack for Symfony: a hardened Web API client, a signed interactions and Events API ingress with replay
protection, MAC-signed button values (`nsk1`), an interactions router with verified actors, verified account linking,
a Block Kit builder and an optional Notifier chat transport. Built from contract v1.1 (2026-11-05).

### Added

- **Web API client** `Api\SlackApiClient` (`SlackApiClientInterface`): `authTest`, `openDirectMessage`
  (`conversations.open`), `postMessage`, `updateMessage`, `deleteMessage`, `postEphemeral`, `lookupUserByEmail`
  (`users_not_found` → `null`; refused with `EmailLookupDisabledException` unless the installation allows it). Constant
  base URL `https://slack.com/api/`, token only in the `Authorization: Bearer` header, `max_redirects: 0`, idle timeout
  and total duration (`api.timeout` / `api.max_duration`, 1–30 s), response size cap (`api.max_response_bytes`),
  JSON bodies for `chat.*` / `conversations.open` and form bodies for `auth.test` / `users.lookupByEmail`, unfurling
  off by default.
- **Typed errors**: `SlackApiException` (`transport_error`, `response_too_large`, `invalid_response`, `not_installed`, Slack `error` codes matched against
  `^[a-z0-9_]{1,64}$`, else `unknown_error`), `SlackAuthException` (auth errors; dispatches
  `SlackInstallationUnhealthyEvent` at most once per installation per 10 min), `SlackScopeException` (`needed`
  scope), `SlackRateLimitedException` (HTTP 429 or `ratelimited`; `Retry-After` digits only, clamped to
  1…`rate_limit.max_retry_after`, default 30). Messages are `Slack API error: <code>` only and never carry a token.
- **Rate-limit memory**: a 429 is remembered per (installation, method) in `cache.app` until `Retry-After` passes;
  calls in that window fail fast without reaching Slack (no retry storms across workers). Nothing ever sleeps.
- **`IncomingWebhookClient`**: posts to `https://hooks.slack.com/services/…` only (exact host, path pattern), the
  URL held in a `SlackSecret`, no redirects, same timeouts and response cap.
- **Signed ingress** `Ingress\IngressController`: `POST {prefix}/interactions[/{app}]` and, with
  `ingress.events_enabled`, `POST {prefix}/events[/{app}]`; stateless routes. Checks in order: content type (415), body
  cap before parsing (413), header shapes and timestamp window (`max_skew_seconds` ≤ 300, `ClockInterface`), signing
  secret of the app, optional host `SigningSecretResolverInterface` candidates over a bounded `UnverifiedPayloadPeek`
  (at most `max_secret_candidates`; plain `SlackSecret` or workspace-bound `ResolvedSigningSecret`), HMAC v0 with
  `hash_equals`, replay memory, JSON decode, then workspace
  (`team.id` must be the installation's) and `api_app_id` checks (403). Every refusal has a fixed, untranslated body;
  logs carry the app and a reason code only.
- **Replay protection** `Ingress\ReplayGuard`: a verified signature is claimed atomically for 2 × skew with
  `symfony/lock` (`ingress.replay_lock_factory`, default `lock.factory`); Events API `event_id`s are claimed for 1 h
  (a Slack retry answers 200 and is not dispatched; the claim is released when handling fails).
- **Events API**: `url_verification` answered only after signature and replay checks, with a pattern-checked
  challenge; `event_callback` envelopes validated and dispatched as `SlackEventReceivedEvent` (inline, or as
  `HandleSlackEvent` on Messenger with `ingress.async`); `app_uninstalled` and bot `tokens_revoked` mark the
  installation revoked (`SlackInstallationRevokedEvent`); `app_rate_limited` → `SlackEventsRateLimitedEvent`.
- **Store contract test case** `Test\SlackInstallationStoreContractTestCase` for host installation stores.
- **`nsk1` button-value codec** `Interaction\ButtonValueCodec` (contract §6.5, normative): `nsk1.<payload_b64>.<mac_b64>`,
  canonical JSON (keys sorted at every level, no whitespace, UTF-8 and `/` unescaped), HKDF-SHA256 key from
  `kernel.secret` with `info = nowo_slack_kit.button.v1`, MAC = first 16 bytes of HMAC-SHA256 over
  `nsk1\n<action_id>\n<payload_b64>`, base64url without padding, constant-time comparison, strict decoding
  (non-canonical base64url refused), payload ≤ 1400 bytes. Verification order pattern → MAC (current key, then every
  `previous_secrets` key) → schema → `exp` → `t`; reason codes `malformed`, `bad_mac`, `bad_payload`, `expired`,
  `team_mismatch`. The three §6.5.9 test vectors and every listed negative check are part of the test suite and match
  symfony-beacon 1.122.1 byte for byte.
- **Legacy values** `Interaction\LegacyValuePolicy`: unsigned JSON values with `interactions.legacy_value_key`
  mapped through `legacy_action_map`, accepted only while `legacy_until` is in the future, never for a value of the
  `nsk` family; marked `legacy: true` and logged at `info`.
- **Interactions router** `Interaction\InteractionRouter`: routes `block_actions` by `action_id` to services tagged
  with `#[AsSlackActionHandler(action: …, requiresActor: true)]` (`SlackActionHandlerInterface`); two handlers for one
  action fail the container build; unknown action → 400; bad value → 403 and the ephemeral *This button is no longer
  valid*; handler exceptions → 500 with a generic ephemeral (logged with the class only). Other interaction types →
  200 and `SlackInteractionReceivedEvent`. Stable `interactionId` idempotency key.
- **Replies** `SlackInteractionReply` (`done()`, `gone()`, `noAccess()`, `forbidden()`, `withEphemeral()`,
  `replaceOriginal()`, `deleteOriginal()`); the Slack calls run on `kernel.terminate` through `ReplyDispatcher`
  (best effort, failures logged with the error code).
- **Actor contract** `Interaction\ActorResolver` (OTHER REQ-SEC-001): a `SlackActor` only for a verified link of an
  active account in the click's workspace; `requiresActor` handlers otherwise answer 403 *Link and confirm your Slack
  account* with a translated ephemeral.
- **Account linking** `Linking\AccountLinker` (contract §8): typed claim, proven claim by e-mail
  (`users.lookupByEmail`, opt-in), confirmation DM with a signed button (`nowo_slack_kit.link.confirm`, data
  `{acc, c, uid}`, `t` = workspace, `exp` = `linking.confirmation_ttl`), confirm, unlink. Verified links are never
  taken; unverified ones yield after `claim_ttl` (`SlackLinkReleasedEvent` reason `expired`) or to a proven claim
  (`claimed_by_email`). Four fixed-window limiters (`claim_per_account` 10/h, `email_lookup_per_account` 5/h,
  `confirmation_per_account` 3/h, `confirmation_per_target` 3/h); results never reveal the holder.
  Host contracts `SlackIdentityStoreInterface` and `SlackAccountResolverInterface`.
- **Credentials**: `SlackInstallationStoreInterface` with `InstanceSettingsInstallationStore` (section `slack`, keys
  `bot_token`, `signing_secret`, `team_id`, `allow_email_lookup`; secrets encrypted by InstanceSettings) and
  `InMemoryInstallationStore` (tests and demo); `credentials.store` also accepts a service id. Named apps
  (`apps`, `default_app`) with optional `app_id` and `%env()%` signing secrets.
- **Secret value objects** `Security\SlackSecret` (bot token `xoxb-` only, signing secret, webhook URL, derived keys):
  `#[SensitiveParameter]`, `reveal()` only, `[redacted]` for `__toString` / `__debugInfo`, serialisation, JSON and
  `var_export` refused; format errors name the kind, never the value. `SecretRedactor` scrubs tokens, bearer values,
  webhook paths and secret form / query values.
- **Validated ids** `SlackUserId` (`^[UW]…`), `SlackTeamId` (`^[TE]…`), `SlackChannelId` (`^[CDG]…`).
- **Block Kit** `BlockKit\Blocks` (section, header, context, divider, actions, button with style and confirm dialog,
  link button, fields; truncates text with an ellipsis, refuses structure overflows with `BlockKitLimitException`) and
  `BlockKit\Mrkdwn` (`escape()`, `link()` for `https:` URLs only by default, `mention()`).
- **Admin settings section** `Settings\SlackSettingsSection` (InstanceSettings, icon `tabler:brand-slack`): bot token,
  signing secret, workspace id, e-mail lookup; *Test connection* (POST + CSRF, rate limited, `auth.test`, fills the
  workspace id); notices *not configured* / *workspace id missing* plus host notices through
  `SlackSettingsNoticeProviderInterface`.
- **Account link widget** `@NowoSlackKitBundle/account/_link.html.twig` (UiKit card, FormKit forms, CSRF on every POST)
  and `AccountLinkController` (`claim`, `find`, `confirm`, `unlink`; the account comes from the host resolver, never
  from the request). Twig functions `nowo_slack_kit_link_card()` and `nowo_slack_kit_ingress_url(kind, app)`.
- **Notifier chat transport** (optional, `notifier.enabled`): DSN `nowo-slack://default?app=<app>&team=<T…>` without
  credentials, `SlackKitOptions` (channel or user recipient, blocks, thread), message id `channel:ts`.
- **Messenger middleware** `nowo_slack_kit.messenger.rate_limit_retry`: turns a wrapped `SlackRateLimitedException`
  into a `RecoverableMessageHandlingException` with the `Retry-After` delay, at most `rate_limit.max_attempts`
  deliveries (default 3).
- **Events**: `SlackEventReceivedEvent`, `SlackInteractionReceivedEvent`, `SlackActionHandledEvent`,
  `SlackAccountClaimedEvent`, `SlackAccountVerifiedEvent`, `SlackAccountUnlinkedEvent`, `SlackLinkReleasedEvent`,
  `SlackConfirmationRateLimitedEvent`, `SlackInstallationRevokedEvent`, `SlackInstallationUnhealthyEvent`,
  `SlackEventsRateLimitedEvent`. None carries a token, signature or raw body.
- **Translations** in 7 locales (en, es, fr, de, it, pt, nl), domain `NowoSlackKitBundle`.
- **Build-time refusals**: literal (non-`%env()%`) signing secrets and previous secrets, non-literal security switches,
  `linking.enabled` without its two services, `ingress.async` without Messenger, `legacy_value_key` without
  `legacy_until` and a map, a `legacy_until` that is not a strict UTC instant, a legacy action mapped to
  `nowo_slack_kit.link.confirm`, an unknown `default_app`, a missing replay lock factory, and a replay lock store
  that is not an expiring shared store outside debug and test.
- **Demo** `demo/symfony8` (Symfony 8.1, FrankenPHP worker mode, MySQL, port 8086) against an in-app fake Slack.
- Tooling: Makefile, Docker dev stack, CI matrix PHP 8.2–8.5 × Symfony 7.4 / 8.1, coverage gate, PHPStan with
  `nowo-tech/phpstan-frankenphp`, PHP-CS-Fixer, Rector, Igor worker-state audit, translation parity, git-history
  check, semantic PR titles.

### Security (REQ-SEC-004 audit, appendix FS)

The first independent audit (`3a490ab`, rated **Medium**) found one Medium, four Low and twelve Info items. Fixed
before the 1.0.0 tag:

- **FS-M1 (actor spoofing through a host-resolved signing secret).** A click verified with a
  `SigningSecretResolverInterface` secret carries signer-chosen `team.id` / `user.id`, yet resolved a verified actor.
  Such clicks now get **no actor** (`requiresActor` handlers answer 403), legacy unsigned values are refused on them,
  and the built-in link confirmation refuses them. Opt-in `ingress.resolver_actors: true` (default `false`) resolves an
  actor only when the resolver returns the secret as `Ingress\ResolvedSigningSecret($secret, $team)` and the click's
  `team.id` equals that bound workspace; it trusts every holder of every such secret and only restores the actor
  (legacy values and link confirmations stay refused). Regression test from the PoC.
- **FS-L1 (non-atomic replay memory).** `ReplayGuard` now claims with `symfony/lock` (new hard dependency
  `symfony/lock ^7.4 || ^8.0`): `createLock(<sha256>, 2 × skew, autoRelease: false)->acquire(false)`, atomic on Redis
  (`SET NX PX`) and DBAL / PDO (primary-key insert). New key `ingress.replay_lock_factory` (default `lock.factory`);
  `ingress.replay_cache_pool` is **removed**. Outside debug and test only an allowlist of expiring shared stores
  builds (see FSD-L1 below); a store DSN from `%env()%` is checked at runtime.
- **FS-L2 (incoming-webhook URL leaks).** `IncomingWebhookClient` uses its own HttpClient
  (`nowo_slack_kit.webhook_http_client`: `HttpClient::create()`, no logger, not traced by the profiler), and
  `transport_error` exceptions of both clients keep only a `RedactedTransportException` (class and
  `SecretRedactor`-redacted message, no further `previous`).
- **FS-L3 (mrkdwn injection in the fallback text).** `SlackMessage` escapes its fallback `text` (`&`, `<`, `>`) when
  sent, capped at 4 000 characters after escaping (FSD-I4); `rawText: true` opts out for `Mrkdwn`-built text. The
  Notifier subject is escaped the same way.
- **FS-L4 (relative `legacy_until`).** `legacy_until` must be a strict UTC instant (`YYYY-MM-DDTHH:MM:SS` + `Z` or
  `+00:00`, `LegacyValuePolicy::parseUntil()`): a literal in another form fails the build, an `%env()%` value in
  another form turns legacy mode off.
- **FS-I2:** the replay key is the signature alone, so apps sharing a signing secret cannot replay a request once per
  `{app}` route.
- **FS-I3 (documented):** during the legacy window, holders of a main-app incoming-webhook URL can post unsigned legacy
  buttons that verified members may click; time-boxed by `legacy_until` (see [SECURITY.md](SECURITY.md#residual-risks)).
- **FS-I4:** mapping a legacy action to `nowo_slack_kit.link.confirm` fails the build; unsigned legacy confirmations
  are never accepted.
- **FS-I5:** an `event_id` claim is released when handling fails (the endpoint answers 500), so Slack's retries work.
- **FS-I7:** `rate_limit.max_attempts` (default 3, 1–20) bounds the Messenger rate-limit retries (counted with
  `RedeliveryStamp`; the original failure is rethrown at the limit).
- **FS-I8 (documented):** the dev profiler's HttpClient panel and its cURL export show the raw `Authorization` header;
  dev only, webhook calls are not traced.
- **FS-I9:** `SecretRedactor` is used for every `transport_error` `previous`.
- **FS-I11:** a `kernel.secret` under 32 bytes or a known placeholder logs `reason: weak_kernel_secret` when the
  button key is derived (`ButtonValueCodec::deriveCheckedKey()`).
- **FS-I12:** `Test\SlackInstallationStoreContractTestCase` ships for host stores and runs against the in-memory and
  InstanceSettings stores.

#### Delta audit (appendix FS addendum, rated Pass / Low)

- **FSD-L1 (session-scoped lock stores).** The replay lock store check is an **allowlist** of expiring shared stores
  (`ReplayGuard::EXPIRING_STORES`: Redis, Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB), at build
  (`ReplayLockPass`, DSNs, store classes and `StoreFactory` connection services) and at runtime
  (`ReplayGuard::isSharedStore()` / `isSharedDsn()` for `%env()%` DSNs). `CombinedStore` members are checked
  recursively (every member must pass; an empty one is refused). Refused: local stores, PostgreSQL advisory locks
  (`pgsql+advisory:`, `pgsql+advisory://`, `postgres(ql)+advisory://`, whose locks ignore the TTL), `zookeeper://`
  and any unknown DSN or store class. Plain `pgsql:` / `postgresql://` stay allowed.
- **FSD-I1 (documented):** with `ingress.resolver_actors`, the bound team of a `ResolvedSigningSecret` must come from
  a host-verified source (`auth.test` with the destination's bot token, OAuth, an operator), never from the secret
  holder.
- **FSD-I2 (documented):** SECURITY.md now states that the opt-in never re-enables legacy values or link
  confirmations on resolver-verified clicks.
- **FSD-I3 (documented):** Events API delivery is at-least-once (released claims re-run partial side effects; a slow
  handler failing after Slack's retry was answered loses the event); handlers must be idempotent.
- **FSD-I4:** the fallback text cap applies after escaping and never leaves a cut entity.
- **FSD-I5 (documented):** INSTALLATION, UPGRADING, CONFIGURATION and README recommend a dedicated
  `framework.lock.resources.slack_kit` resource with `ingress.replay_lock_factory: lock.slack_kit.factory` instead
  of changing the app-wide `framework.lock`.

### Interim decisions (aligned with symfony-beacon 1.122.1)

Decided by the owner on 2026-11-05 so that Beacon's adoption is a no-op:

1. **Link confirmations carry no nonce `n`.** Beacon has no nonce store. The bundle binds a confirmation to the claim
   instead: the value data is `{acc, c, uid}` where `c` is the link's claim time (Unix seconds), and a click is
   accepted only when `c` equals the current claim time. Signed confirmations **without** `c` (Beacon 1.122.1 format
   `{acc, uid}`) are accepted only while `interactions.legacy_until` is in the future (never on resolver-verified
   clicks; unsigned legacy confirmations are never accepted)
   (`LegacyValuePolicy::isWindowOpen()`, independent of `legacy_value_key`). This leaves a **replay window**: while
   the legacy window is open and until the value's `exp` (24 h), a `c`-less button from an earlier claim of the same
   Slack id by the same account (for example after unlink and re-claim) still verifies the link. Only the Slack member
   whose id is in the value can use it (clicker = `uid` = current link id, same workspace, active account), and a
   second confirm is a no-op. See [SECURITY.md](SECURITY.md#residual-risks).
2. **`t` (workspace) is added to signed values only when the team id is known**; it is omitted (never `null` or `""`)
   otherwise. When present, the verifier refuses a click from another `team.id`.
3. **Final configuration keys** `nowo_slack_kit.interactions.value_ttl` (ISO-8601 duration, default `P30D`, literal),
   `nowo_slack_kit.interactions.previous_secrets` (list of `%env()%` placeholders, literals fail the build) and
   `nowo_slack_kit.interactions.legacy_until` (strict UTC instant such as `2026-12-05T00:00:00Z`, exclusive, or
   `%env(SLACK_LEGACY_UNTIL)%` parsed at runtime; an empty or malformed value turns legacy off), plus `legacy_value_key` and `legacy_action_map`.

### Notes / deviations from contract v1.1

- Twig namespace is `@NowoSlackKitBundle` (house rule REQ-TWIG-002), not `@NowoSlackKit`.
- Not implemented in 1.0 (keys absent from the configuration tree): `enabled`, `apps.*.client_id` /
  `client_secret` / `bot_scopes`, `credentials.settings_role` (the settings section uses InstanceSettings' own
  access checker), `rate_limit.client_throttle` (no client-side token bucket),
  `messenger.retry_on_rate_limit` (the retry middleware is a service the host adds to its bus; retries follow the
  transport's retry strategy), `oauth.*` (1.1), `blocks.allow_http_links` (a per-call `$allowHttp` argument instead),
  `ui.layout`. The four linking limiters are configured as `linking.<name>.{limit, interval}`.
- A response over `api.max_response_bytes` raises `SlackApiException('response_too_large')` (the contract groups it
  under `transport_error`); a missing or revoked installation raises `not_installed` without calling Slack.
- Added keys not in the contract: `linking.return_route`, `test_connection.{enabled, rate_limit}`.
- `ingress.async` defaults to `false` (the contract says `true` when Messenger is installed); enabling it without
  Messenger fails the build.
- Replay memory uses `symfony/lock` (`ingress.replay_lock_factory`) instead of the contract's PSR-6
  `ingress.replay_cache_pool`, which does not exist; the claim is atomic on Redis and DBAL / PDO stores, and stores
  off the expiring-store allowlist fail the build outside debug and test. `rate_limit.max_attempts` is implemented (default 3).
- `LinkResult` cases are `Claimed`, `Found`, `NotFound`, `InUse`, `Invalid`, `AlreadyVerified`, `Unavailable`,
  `RateLimited`, `ConfirmationSent`, `ConfirmationFailed`, `Unlinked` (the contract's `LINKED` is split into
  `Claimed` / `AlreadyVerified`).
- `InstanceSettingsInstallationStore::markRevoked()` clears the stored bot token (the section has no revocation
  column).
- Clicks verified by a host `SigningSecretResolverInterface` secret get no actor unless `ingress.resolver_actors`
  (audit FS-M1; not in the contract). Ephemeral answers and `chat.update` are skipped for them (the bundle has no bot token for that workspace).
- `SlackInstallationStoreContractTestCase` ships under `Nowo\SlackKitBundle\Test` (contract §7.2).
- Not shipped yet: the HttpLogBundle masked-header registration (§12; the headers to mask are documented in [SECURITY.md](SECURITY.md)), `SlackInstallationSavedEvent`
  (OAuth, 1.1). VarDumper and the profiler show `[redacted]` through `SlackSecret::__debugInfo()`; there is no
  separate caster.

[Unreleased]: https://github.com/nowo-tech/SlackKitBundle/compare/v1.14.3...HEAD
[1.0.0]: https://github.com/nowo-tech/SlackKitBundle/releases/tag/v1.0.0
