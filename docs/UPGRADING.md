# Upgrading

Instructions for moving between versions of `nowo-tech/slack-kit-bundle`. Breaking changes and required host actions
are listed per target version.

## Table of contents

- [Unreleased](#unreleased)
- [To 1.14.3](#to-1143)
- [To 1.14.2](#to-1142)
- [To 1.14.1](#to-1141)
  - [To 1.14.1](#to-1141-1)
- [To 1.14.0](#to-1140)
  - [Credential health (1.14)](#credential-health-114)
- [To 1.13.1](#to-1131)
- [To 1.13.0](#to-1130)
  - [Moving the Slack app credentials to the database](#moving-the-slack-app-credentials-to-the-database)
  - [Things to know](#things-to-know)
- [To 1.12.1](#to-1121)
- [To 1.12.0](#to-1120)
- [To 1.11.0](#to-1110)
- [To 1.10.0](#to-1100)
  - [To 1.10.0 (REQ-RUNTIME-004)](#to-1100-req-runtime-004)
- [To 1.9.0](#to-190)
- [To 1.8.0](#to-180)
- [To 1.7.0](#to-170)
- [To 1.6.1](#to-161)
- [To 1.6.0](#to-160)
- [To 1.5.1](#to-151)
- [To 1.5.0](#to-150)
- [To 1.4.0](#to-140)
- [To 1.4.0](#to-140-1)
- [To 1.3.0](#to-130)
- [To 1.3.0](#to-130-1)
  - [Several workspaces](#several-workspaces)
  - [Message updates](#message-updates)
- [To 1.2.1](#to-121)
- [To 1.2.0](#to-120)
- [To 1.2.0](#to-120-1)
- [To 1.1.0](#to-110)
- [Installing 1.0.0](#installing-100)
  - [From scratch](#from-scratch)
  - [Adopting it from an in-app Slack integration](#adopting-it-from-an-in-app-slack-integration)
  - [Production lock store](#production-lock-store)
  - [Values already posted to Slack](#values-already-posted-to-slack)

## Unreleased

## To 1.14.3

From **1.14.2**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change, no new option, no schema change.

- Credential health can be on in several bundles at once: if you set `health.enabled: false` only because the container
  did not compile (`"Nowo\CredentialHealthContract\CredentialHealthReporterInterface" has already been autoconfigured`),
  remove it. The other bundles must also avoid registering the interface in their extension: at most one installed
  bundle may still do it.
- Your own reporters are tagged as before, when they are autoconfigured and `health.enabled` is on.
- MySQL / MariaDB with an init command that sets `autocommit=0`: the health session turns it on for its own statements.
  Your connection is not changed. Each read or write of the health session first reads `@@SESSION.autocommit`.
- An explicit `health.connection` must commit by itself: with `auto_commit: false`, a server session with
  `autocommit=0` or a transaction open, outcomes are not written there (logged at `notice` once per process, then at
  `debug`). Use a connection without that init command.
- Primary / replica connections: the health session connects to the primary only. An explicit `health.connection` is
  still used as is, so its reads follow that connection's own rules.
- A subclass of DBAL's `PrimaryReadReplicaConnection` as `wrapper_class`: the health session is a plain connection built
  from the `primary` parameters, so credentials that the subclass computes when it connects are not used there.

## To 1.14.2

From **1.14.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

From **1.14.1**: no breaking change, no new option, no schema change.

- Credential health, configured connection not yet connected when the health session is opened (lazy connections):
  the two session ids are compared on the first write after it connects (a match is read twice before it counts).
  Until then, each MySQL / MariaDB write sets `innodb_lock_wait_timeout = 2` for that write only and restores the
  session's previous value afterwards. If the health session turns out to be the same database session, the outcome
  is not written and a `warning` is logged once (`Slack credential health outcome not written: …`), then `debug`; no
  exception reaches your code.
- The health session always runs with auto-commit on, also when your connection uses `auto_commit: false`
  (DoctrineBundle); your connection's configuration is not changed.
- Behind PgBouncer in transaction pooling, ProxySQL or a primary / replica connection, two connections can report the
  same session id by coincidence: if the warning above shows up there without a reason, point `health.connection` at
  a connection your code does not wrap in transactions.
- The warning for a failed clear of the client secret's outcome (after saving the app credentials) now reads
  `Slack client secret health outcome could not be cleared after the app credentials changed`; update log alerts
  that matched `could not be recorded` for that case.
- PHP-FPM: the health session is opened per request that records an outcome, not once per process; see
  [Connections](#credential-health-114). Tests with DAMA's static connection: see the same section.

## To 1.14.1

From **1.14.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

### To 1.14.1

From **1.14.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change, no new option, no schema change.

- Hosts with persistent database connections (`persistent: true`): the credential health store now always opens its
  own non-persistent session (in 1.14.0 a persistent connection could hand it the application's own session). You
  may see one more database connection per worker process than before; budget `max_connections` as described for
  1.14.0.
- On MySQL / MariaDB the health session sets `innodb_lock_wait_timeout = 2` before each write (that session only,
  never a connection shared with your code).
- A skipped write on a shared `health.connection` (inside one of your transactions) is now logged at `notice` once per
  worker process, then at `debug`.
- Saving the app id, client id or client secret in the Slack settings section clears the client secret's recorded
  outcome. Custom outcome stores can opt in by implementing `Health\ForgettableCredentialHealthStoreInterface`;
  `CredentialHealthStoreInterface` is unchanged.
- The store reads the connection parameters through DBAL's `Connection::getParams()` (marked `@internal` by DBAL,
  public in 3.8 and 4); a test pins it.

## To 1.14.0

From **1.13.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

### Credential health (1.14)

From **1.13.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change for configuration or code. 1.14 implements
[nowo-tech/credential-health-contract](https://github.com/nowo-tech/credential-health-contract) 0.1 (new runtime
dependency, framework-free) and is **on by default** (`health.enabled: true`):

- `SlackCredentialHealthReporter` is registered with the tag `nowo.credential_health_reporter`. A host without a
  collector never calls it.
- The Web API client records the outcome of every call that used a bot token in a new table,
  `slack_kit_credential_health` (`health.table`), on the DBAL connection `health.connection` (default
  `doctrine.dbal.default_connection`). `app_uninstalled` / `tokens_revoked` events and the "Add to Slack" exchange
  (`invalid_client`) record there too. Without doctrine/dbal or without that connection nothing is recorded and no
  table is needed (the reports keep the configuration state only).
- **Connections**: by default the outcomes are written through a dedicated session built from the default
  connection's parameters, so a health write never joins, locks for or aborts a transaction of yours. Count **one
  more database connection per worker process** (PHP-FPM child, FrankenPHP / RoadRunner worker, Messenger consumer)
  that makes Slack calls, against `max_connections` and poolers. If you set `health.connection` explicitly, that
  connection is used as is: it must be one your code does not wrap in transactions (outcome writes are skipped,
  logged at `notice`, while it is inside one).
  - **PHP-FPM** (and any SAPI that rebuilds the container per request): the dedicated connection lives for one
    request. It is opened by the first outcome write (or report read) of a request and closed when the request ends,
    so count up to one extra connection per concurrent request that makes Slack calls (at most `pm.max_children` per
    pool), and expect one extra connect per such request through PgBouncer / ProxySQL. Long-running workers
    (FrankenPHP worker mode, RoadRunner, Messenger consumers) open it once per process.
- **Tests with DAMA** (`dama/doctrine-test-bundle` 8 and later, static driver): the dedicated connection gets DAMA's
  static session, the one the test's connection uses. Outcomes written before the test's connection is opened join
  the DAMA transaction (rolled back with the test); once it is open, the session check finds the same session and
  later writes are refused, each check logging a `warning`. Set `health.enabled: false` in the test environment
  (`when@test`).
- **doctrine/dbal**: 1.14 declares `conflict: doctrine/dbal <3.8` (the store needs DBAL 3.8 / 4 APIs). A host on an
  older DBAL cannot install 1.14 even with `health.enabled: false`: upgrade DBAL to ^3.8 or ^4 first, or stay on
  1.13.x. Hosts without doctrine/dbal are not affected.

**Deploy order** (hosts with a DBAL connection):

1. Create the table **before** deploying 1.14, or in the same release before traffic reaches it:
   - with the ORM, `doctrine:migrations:diff` (or `doctrine:schema:update`) now includes it (a `postGenerateSchema`
     listener adds it to the schema of the entity manager on that connection, so the diff never proposes to drop it);
   - otherwise apply the DDL below (shown with the default table name).
2. Deploy 1.14. If the table is missing, the Slack calls still work: each failed outcome write is logged at `warning`
   (`Slack credential health outcome could not be recorded`, exception class only) and the call goes on. The write
   runs on its own session, so it never aborts or rolls back a transaction of yours.
3. Roll back: 1.13.1 ignores the table; drop it when you no longer need it (`DROP TABLE slack_kit_credential_health`).

MySQL 8.4 and MariaDB 11.4 (any `utf8mb4` collation: keys are lower-case ASCII), PostgreSQL 16 / 17:

```sql
CREATE TABLE slack_kit_credential_health (credential_key VARCHAR(64) NOT NULL, last_success_at BIGINT DEFAULT NULL, last_failure_at BIGINT DEFAULT NULL, failure_category VARCHAR(16) DEFAULT NULL, failure_status_class VARCHAR(4) DEFAULT NULL, failure_code VARCHAR(64) DEFAULT NULL, transport_failures INT DEFAULT 0 NOT NULL, revoked_at BIGINT DEFAULT NULL, revoked_code VARCHAR(64) DEFAULT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (credential_key));
```

SQLite:

```sql
CREATE TABLE slack_kit_credential_health (credential_key VARCHAR(64) NOT NULL, last_success_at BIGINT DEFAULT NULL, last_failure_at BIGINT DEFAULT NULL, failure_category VARCHAR(16) DEFAULT NULL, failure_status_class VARCHAR(4) DEFAULT NULL, failure_code VARCHAR(64) DEFAULT NULL, transport_failures INTEGER DEFAULT 0 NOT NULL, revoked_at BIGINT DEFAULT NULL, revoked_code VARCHAR(64) DEFAULT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (credential_key));
```

Not using it: set `nowo_slack_kit.health.enabled: false` (no reporter, no writes, no table). To keep the reporter but
the table on another connection, set `health.connection` to that DBAL connection service (a missing service then fails
the build; see **Connections** above). The table holds no secret, no workspace name and no person: credential keys,
Unix timestamps, a failure category, an HTTP status class and an allow-listed Slack code.

Known gaps (see [USAGE.md](USAGE.md#credential-health-114)): only `invalid_client` at "Add to Slack" is recorded against
the client secret; rows of uninstalled workspaces are kept (revoked) until you delete them; `tenantKey` is null, so map
`slack.installation.<app>.<team>` to your organisations by the team id through your binding store.

## To 1.13.1

From **1.13.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change for configuration or code. One behaviour change in the Slack settings section:

- A save that would leave one or two of **Slack app id**, **Client id** and **Client secret** stored is now refused
  (nothing is saved; the form shows the error on the missing fields; the API and import throw Instance Settings'
  `InvalidSettingValueException`). Enter all three, or clear all three to use the environment. A blank client secret
  still keeps the stored one.
- If the section's source notice says **"incomplete"** (a partial set saved with 1.13.0), complete or clear the three
  fields: other saves of the section keep working meanwhile, and "Add to Slack" stays off and the default
  installation's requests stay refused until then, as in 1.13.0.
- Code that builds `SlackSettingsSection` by hand keeps working: the new `settings` and `translator` arguments are
  optional and last (without `settings`, a blank client secret counts as not stored).

## To 1.13.0

From **1.12.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change and no forced migration. Nothing to do to keep the 1.12 behaviour: while the Slack settings section
holds none of the new fields, `apps.<default_app>.app_id`, `client_id` and `client_secret` (your `SLACK_APP_ID`,
`SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET` `%env()%` values) apply exactly as before. No schema change: the new fields
are ordinary Instance Settings rows of the existing section (`slack`, or `credentials.settings_section`).

### Moving the Slack app credentials to the database

The section is there with `credentials.store: instance_settings` or with a host store and
`credentials.settings_section: true`.

1. Open the **Slack** settings section and enter the **Slack app id**, **Client id** and **Client secret** (all three:
   a partial set is "not configured", see below). The client secret is stored encrypted and never shown again.
2. Check the source notice of the section: it must say **"taken from this section"** (`db`). "taken from the
   environment" means nothing was saved; "incomplete" means one of the three is missing or malformed.
3. Run **Test connection** (unchanged: it checks the bot token) and an **"Add to Slack"** install (it now uses the
   stored client id and secret, and the grant must be for the stored app id).
4. Remove `SLACK_APP_ID`, `SLACK_CLIENT_ID` and `SLACK_CLIENT_SECRET` from the environment (and the
   `apps.<default_app>` keys that reference them, or leave them null) once you no longer need a fallback.

Changes apply on the next use, without a cache clear or a worker restart.

### Things to know

- **As a unit, never mixed**: when any of the three is stored, all three come from the section. An incomplete
  stored set turns "Add to Slack" off (`canInstall()` / `isOAuthReady()` false, the start route answers 404) and
  makes the ingress `api_app_id` check **fail closed** (403, log reason `app_credentials`) for installations that
  record no app id of their own (the default installation of the section). Save all three, or remove all three to go
  back to the environment.
- **Other apps** (`apps.<name>` other than `default_app`) keep their configured values.
- **Host OAuth flows** (for example a host's user OAuth): read the client from
  `Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface` (`isOAuthReady()`, `clientId()`, `clientSecret()`,
  `source()`) on every use instead of the environment variables. `clientSecret()` is a server-side API: send it to
  Slack only, never render or log it.
- Code that builds a `SlackAppRegistry` or `SlackSettingsSection` by hand keeps working: the new provider argument
  is optional and last (without it the configuration applies and no source notice is shown).

## To 1.12.1

From **1.12.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.12.0

From **1.11.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change and nothing to do. To send the Web API calls through your own HttpClient (a scoped client, or
one decorated to count outbound calls), set `nowo_slack_kit.http_client` to its service id; read the rules in
[CONFIGURATION.md](CONFIGURATION.md#http_client) first (no secrets in its logs, no `retry_failed`, its default
headers reach `slack.com`). Incoming webhooks, `response_url` replies and OAuth keep the logger-free
`nowo_slack_kit.webhook_http_client`: decorate that service to count them. Every call now also sets
`verify_peer` / `verify_host: true` itself.

## To 1.11.0

From **1.10.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No breaking change and nothing to do: link unfurling is off until you set it up. To unfurl links to your application
in Slack:

1. Implement `Nowo\SlackKitBundle\Unfurl\SlackLinkUnfurlResolverInterface` (return a `SlackUnfurlCard` only for the
   URLs the poster may read) and set `nowo_slack_kit.ingress.link_unfurl_resolver` to its service id, with
   `ingress.events_enabled: true` (the build fails without it). `ingress.async: true` is recommended.
2. Add the `links:read` and `links:write` bot scopes, the `link_shared` bot event and your domains under
   `features.unfurl_domains` to the Slack app manifest, then reinstall the app (or add the scopes to
   `installations.oauth.scopes` and reinstall through "Add to Slack").

See [USAGE.md](USAGE.md#link-unfurling-111). `SlackApiClient` now also implements `Unfurl\SlackUnfurlApiInterface`
(public alias); `EventsHandler` takes an optional fifth constructor argument (`?LinkUnfurler`). Hosts that build
these services by hand need no change.

## To 1.10.0

From **1.9.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

### To 1.10.0 (REQ-RUNTIME-004)

From **1.9.0** (minor): no breaking change, nothing to do when you do not opt in. The settings keep coming from your
`nowo_slack_kit` configuration and its `%env()%` values.

To serve `default_locale`, `api.*`, `rate_limit.*`, `channels.cache_ttl` and `channels.max_pages` from the database:

- with `nowo-tech/instance-settings-bundle` installed, set

  ```yaml
  nowo_slack_kit:
      runtime_settings:
          source: instance_settings
  ```

  and edit the new `slack_kit` section in the settings admin (empty fields keep the configured values);
- or alias `Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface` to your own provider.

`nowo-tech/instance-settings-bundle` below **1.25** now conflicts (composer.json `conflict`, as in ChatKit and
TranslationYamlTools): if you use it (also for the `slack` credentials section), update it with
`composer update nowo-tech/instance-settings-bundle`. Hosts without it are not affected.

`credentials.settings_section: slack_kit` is refused together with `runtime_settings.source: instance_settings` (the
name of the runtime settings section).

A saved value applies to the next Slack call or channel list, also in FrankenPHP worker mode. Security controls stay
env-only: see [CONFIGURATION.md](CONFIGURATION.md#runtime-settings-req-runtime-004) and
[SECURITY.md](SECURITY.md#runtime-settings-and-env-only-controls-110).

## To 1.9.0

From **1.8.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

From **1.8.0**: no breaking change, no configuration change required.

```bash
composer update nowo-tech/slack-kit-bundle
```

- New `SlackChannelDirectoryInterface` (registered with `installations.binding_store`) and
  `SlackChannelListerInterface` (implemented by `SlackApiClient`). `SlackApiClientInterface` is unchanged, so host
  implementations and fakes of it keep working.
- New optional `nowo_slack_kit.channels` block (`cache_ttl` 120, `max_pages` 10, `cache_pool` `cache.app`).
- Listing channels needs the bot scopes `channels:read` and `groups:read`. They are in the default OAuth `scopes`
  since 1.3; installs with a hand-pasted token or a custom `scopes` list may need to add them to the Slack app and
  re-authorise (see [SECURITY.md](SECURITY.md#channel-listing-19-spec-275)). Nothing else uses them, so existing
  features keep working without them.

## To 1.8.0

From **1.7.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No action needed: `credentials.settings_section` keeps its 1.7 meaning (the section name of the `instance_settings`
store) and `false` behaves like the default.

The Slack section gains a read-only **Workspace name** (`team_name`), filled by every successful *Test connection*.
Until you press *Test connection* once after upgrading, `SlackInstallation::$teamName` of the default installation is
null (as in 1.7), so keep falling back to the workspace id when it is null.

Optional — a host installation store that keeps the InstanceSettings **Slack** section as its default installation
(for example while moving from `instance_settings` to your own store for "Add to Slack"):

1. `composer require nowo-tech/instance-settings-bundle` (the build fails without it).
2. Configure:

   ```yaml
   nowo_slack_kit:
       credentials:
           store: App\Slack\SlackInstallationStore   # your SlackInstallationStoreInterface service
           settings_section: true                      # keeps the "slack" section and Test connection
   ```

3. Inject `Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation` into your store and delegate the default
   installation to it ([USAGE.md](USAGE.md#a-host-store-with-the-settings-section-18)). The values already saved in the
   `slack` section keep working; no data migration.
4. With this option, uninstalling the app (or `tokens_revoked`) does not clear the bot token of the default
   installation (the `instance_settings` store still does): the section keeps it and a warning is logged. To disconnect, remove the saved bot token in the section.

`settings_section: true` with the `instance_settings` or `memory` store now fails the build (in 1.7 any value other
than a section name had no meaning there); use a section name or `false` with those stores.

With this option, "Add to Slack" into the workspace of the default installation is refused
(`default_installation`) until the section's bot token is removed; removing it also stops the section from claiming
that workspace, so your own storage answers for it.

## To 1.7.0

From **1.6.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

Optional, no action needed: type-hint `Nowo\SlackKitBundle\Api\IncomingWebhookClientInterface` instead of the final
`IncomingWebhookClient`. The class id and its service keep working.

## To 1.6.1

From **1.6.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.6.0

From **1.5.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

From **1.5.1** (minor; REQ-RUNTIME-003, see [CONCURRENCY.md](CONCURRENCY.md)):

```bash
composer update nowo-tech/slack-kit-bundle
```

- **New `LinkResult::Busy` case.** A typed claim, an e-mail lookup or a link-from-click confirmation that loses the
  member or account lock to another request in flight now returns `LinkResult::Busy` (it returned
  `LinkResult::Unavailable`). A host that calls `AccountLinkerInterface` / `ClickLinkerInterface` and uses an
  exhaustive `match` on `LinkResult` must add the case (nothing was written; retrying is safe). A host that overrides
  the bundle's translations adds `link.result.busy` and `install.flash.unavailable`.
- **Lock-conflict marker on the link forms.** The bundle's account and link-from-click forms answer a lost lock with
  their usual `303` + flash and the headers `X-Conflict-Code: CONFLICT_001` and `Retry-After: 1`. Nothing to change.
- **Lock store outages fail closed without a 500.** With `ingress.replay_lock_factory` unreachable, the Slack
  endpoints answer `503` + `Retry-After: 5` (they ended with an uncaught `LockAcquiringException`, a 500), the
  "Add to Slack" callback shows `install.flash.unavailable`, and the link flows answer `LinkResult::Unavailable`. Monitor
  the error lines with `reason: replay_store`, `state_store` or `lock_store`.
- **Several servers** need one expiring lock store shared by every server (one Redis or one database), not only an
  allowlisted store class; see [CONCURRENCY.md](CONCURRENCY.md#lock-store-and-cache-pool).

## To 1.5.1

From **1.5.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.5.0

From **1.4.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

**New requirements.** The bundle ships a Twig template (REQ-TWIG-004), so 1.5.0 requires
`twig/extra-bundle` (`^3.12`) and `twig/string-extra` (`^3.12`). `composer update` installs them; with Symfony Flex the
`twig/extra-bundle` recipe registers `TwigExtraBundle`. Without Flex, register
`Twig\Extra\TwigExtraBundle\TwigExtraBundle` in `config/bundles.php` yourself. No configuration change.

## To 1.4.0

From **1.3.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.4.0

From **1.3.x**:

```bash
composer update nowo-tech/slack-kit-bundle
```

Target **1.4.0** (minor). Nothing changes until you enable `linking.from_click`. Behaviour changes to check:

- `ActorResolver::resolve()` returns no actor when the installation key names a workspace and the click comes from
  another one (it never happens through the ingress, which builds the key from the click).
- New `LinkResult` cases (`Linked`, `LinkExpired`, `EmailMismatch`, `EmailUnavailable`, `AlreadyLinkedInWorkspace`):
  only the new methods return them, but an exhaustive `match` over `LinkResult` needs a default arm.

To link identities from clicks:

1. Implement `SlackIdentityLinksInterface` on your identity store (one row per account and workspace, unique
   (workspace, member), exact comparison; `findLinkByAccount()` / `removeLink()` keep acting on the default
   installation's workspace; `saveLink()` throws `SlackIdentityConflictException` for a pair another account holds,
   never replaces it) and extend `SlackIdentityLinksContractTestCase`. The host application migrates `User::$slackUserId` into
   that table as the identity of the default installation.
2. Implement `SlackVerifiedEmailCheckerInterface` (verified e-mails only).
3. Configure `linking.from_click` (`enabled`, `email_checker`, `manage_route`, optionally `layout`), grant the Slack app
   `users:read` and `users:read.email`, and render `nowo_slack_kit_identities()` on the account's integrations page.
4. Persist `SlackInstallation::$allowUnverifiedLinkConfirm` if you offer the per-installation opt-in.

## To 1.3.0

From **1.2.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.3.0

From **1.2.x**:

```bash
composer update nowo-tech/slack-kit-bundle
```

Target **1.3.0** (minor). Nothing to change for a single-workspace host: the `instance_settings` store keeps serving
its one installation as before (it becomes "the default installation"), no data migration, no new table, and every
new option is off by default. The bundle still ships no Doctrine mapping or migrations: multi-workspace data lives
behind your own stores.

Behaviour changes to check:

- `SlackInstallationRevokedEvent` is dispatched **once** per installation: Slack sends `app_uninstalled` and
  `tokens_revoked` together on uninstall, and only the first one now dispatches it. `tokens_revoked` without bot
  tokens (or naming another bot than the installation's `botUserId`) no longer revokes.
- `new SlackInstallation(...)` with a token that is not a bot token now throws `InvalidArgumentException`.
- When an installation records its own Slack app id (`appId`), requests for it must carry that `api_app_id`; the
  configured `apps.<name>.app_id` applies to installations without one.
- Rate limits remembered by the API client are now keyed by the installation's workspace, so a 429 for one workspace
  never blocks another (a key without a workspace still shares the app bucket).
- For an Enterprise Grid workspace, `SlackInteraction::$installation->key()` (and the event keys) now include the
  enterprise: `default:E…:T…` instead of `default:T…`. Compare installations with `sameWorkspace()` or
  `workspaceKey()`, not with the `key()` string.
- `new SlackInstallationKey($app, null, $enterprise)` (an enterprise without a workspace) throws
  `InvalidArgumentException`.
- Own-app installations (new in 1.3) need their Slack `appId`; their clicks get no actor unless
  `installations.own_app_actors: true`, which requires `installations.actor_filter`, and never accept legacy unsigned
  values or confirm account links (see USAGE "Own apps").
- `HandleSlackEvent` gained `verifiedByOwnApp`; messages queued by 1.2 (`ingress.async`) are handled after the upgrade
  with `false`. Deploy workers and web together: a 1.2 worker cannot read a message queued by 1.3.

### Several workspaces

Opt in with your own stores (a standard Symfony host can implement them with Doctrine entities in a few lines):

1. Implement `SlackInstallationStoreInterface` for several installations, keyed by app + workspace (the enterprise
   is informative: workspace ids are unique), and persist the new optional `SlackInstallation` fields you need. Encrypt
   the bot token, refresh token and own-app signing secret at rest; compare ids exactly (binary collation on
   MySQL / MariaDB). Extend `SlackMultiInstallationStoreContractTestCase` (and `SlackInstallationStoreContractTestCase`).
   Point `credentials.store` at it. To keep today's instance app as the default installation, let `find()` fall back to
   it for its workspace.
2. Implement `SlackInstallationBindingStoreInterface` (extend `SlackInstallationBindingStoreContractTestCase`) and set
   `installations.binding_store`.
3. For "Add to Slack": implement `SlackInstallAuthorizerInterface`, set `installations.oauth` and
   `apps.<name>.app_id`, `client_id` and `client_secret: '%env(SLACK_CLIENT_SECRET)%'`, register
   `nowo_slack_kit_install_redirect_url()` as the app's OAuth redirect URL, turn **token rotation off** in the Slack app
   (rotating grants are refused in 1.3), and render `nowo_slack_kit_install_action(type, id)` where admins manage
   integrations.
4. Listen to `SlackInstallationRevokedEvent` (its `bindings`) to disable destinations and notify the admins.

### Message updates

No action needed. Handlers may now return `->withSpentButtons($interaction, [...], 'Assigned to …')` and
`->viaResponseUrl()`; existing replies behave as before.

## To 1.2.1

From **1.2.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

Target **1.2.1**.

- `credentials.store: memory` is for tests and demos only. The container build now fails with a `LogicException` when
  it is used with `kernel.debug` false outside the `test` env. If a production config uses it, switch to
  `instance_settings` (default) or your own `SlackInstallationStoreInterface` service; installations in that store
  never survived the process anyway.

## To 1.2.0

From **1.1.0**:

```bash
composer update nowo-tech/slack-kit-bundle
```

## To 1.2.0

From **1.1.0** (target 1.2.0, DDD P2):

```bash
composer update nowo-tech/slack-kit-bundle
```

Nothing to change. New `ButtonValueCodecInterface` and `AccountLinkerInterface` (public aliases of `ButtonValueCodec`
and `AccountLinker`): prefer them in your type hints. The bundle's own services now reference the interface ids, so
if you decorate or replace `ButtonValueCodec` / `AccountLinker`, do it on the interface id (decorating the class id
still works, because the alias points at it). A replacement codec must keep the `nsk1` format if buttons already
posted to Slack must still verify.

## To 1.1.0

From **1.0.1**:

```bash
composer update nowo-tech/slack-kit-bundle
```

No action required: `linking.rate_limiter_cache_pool` defaults to `cache.app`, the pool used before.

Hosts that redefined `nowo_slack_kit.linking.confirmation_per_*.storage` (for example in `when@test`, because
`cache.app` is an `ArrayAdapter` reset between requests) can delete those service definitions and set:

```yaml
nowo_slack_kit:
    linking:
        rate_limiter_cache_pool: app.slack_linking_limiter   # a pool on a persistent adapter

framework:
    cache:
        pools:
            app.slack_linking_limiter:
                adapter: cache.adapter.filesystem   # or Redis / PDO
```

`cache.rate_limiter` inherits `cache.app`'s adapter, so it does not help when `cache.app` is an `ArrayAdapter`.

The pool must persist: the build now fails when the linking limiters' pool (the option, or `cache.app` by default) is a
`NullAdapter`, or an `ArrayAdapter` outside `kernel.debug` / the `test` environment. A production `cache.app` on the
array or null adapter must move the limiters to a persistent pool with this option.

Put it under `when@test` to keep production on `cache.app`, or use it in every env to keep limiter counters in the
rate-limiter pool.

## Installing 1.0.0

1.0.0 is the first release; there is no earlier version to upgrade from.

### From scratch

Follow [INSTALLATION.md](INSTALLATION.md): require the package, import the routes, exclude the ingress paths from
the firewall, enter the bot token and signing secret in the **Slack** settings section and press *Test connection*.

### Adopting it from an in-app Slack integration

The bundle was extracted from an application integration, and its defaults let such an app adopt it without
touching its Slack app or its database. The full walkthrough is in
[MIGRATING-FROM-AN-IN-APP-INTEGRATION.md](MIGRATING-FROM-AN-IN-APP-INTEGRATION.md). In short:

1. Keep the published Interactivity URL with `ingress.interactions_path` (for example `/hooks/slack/interactions`).
2. Keep the credentials: `credentials.store: instance_settings` with `settings_section` pointing at the existing
   section (keys `bot_token`, `signing_secret`, `team_id`, `allow_email_lookup`). No data migration.
3. Implement `SlackIdentityStoreInterface` and `SlackAccountResolverInterface` on your accounts and enable `linking`.
4. Turn each click action into an `#[AsSlackActionHandler]` service and delete the app's own signature verification,
   parsing and Web API client.
5. Configure the legacy window (below) so buttons already in Slack keep working until they age out.
6. Configure a shared lock store for the replay memory (below).

### Production lock store

`symfony/lock` is a hard dependency: `ReplayGuard` claims every verified signature (and every Events API `event_id`)
atomically through `ingress.replay_lock_factory` (default `lock.factory`). In production (`kernel.debug: false`,
environment other than `test`) the container build **fails** unless that factory's store is on the allowlist of
expiring shared stores: Redis, Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB. FrameworkBundle's defaults (`semaphore`, or `flock` without `ext-sysvsem`) only protect one host; session-scoped
stores (`pgsql+advisory:`, `pgsql+advisory://`, `postgres(ql)+advisory://`, `zookeeper://`) ignore the lock TTL;
both are refused, as is any unknown DSN or store class. Plain `pgsql:` / `postgresql://` DSNs are fine (expiring
PDO / DBAL stores).

Recommended: a **dedicated** lock resource for SlackKit, so the app-wide `framework.lock` keeps its current store:

```yaml
framework:
    lock:
        resources:
            default: ['%env(LOCK_DSN)%']              # the app's own locks, unchanged
            slack_kit: ['%env(SLACK_KIT_LOCK_DSN)%']  # redis://… or a DBAL / PDO DSN (no +advisory)
nowo_slack_kit:
    ingress:
        replay_lock_factory: lock.slack_kit.factory
```

FrameworkBundle's `default` resource is checked only while SlackKit points at it (the default `lock.factory`). A DSN
from an environment variable is checked at runtime by the same allowlist: a refused store then makes every ingress
request fail with 500. There is no `ingress.replay_cache_pool` option.

- **Falling back to another variable** (for example an existing `REDIS_URL`): `%env(default:REDIS_URL:SLACK_KIT_LOCK_DSN)%`
  does **not** work, because the `default:` processor takes a container parameter name as its fallback ("parameter
  "REDIS_URL" not found"). Define `parameters: { slack_kit_lock_dsn_fallback: '%env(REDIS_URL)%' }` and use
  `%env(default:slack_kit_lock_dsn_fallback:SLACK_KIT_LOCK_DSN)%`, or write `SLACK_KIT_LOCK_DSN=${REDIS_URL}` in
  `.env` ([CONFIGURATION.md](CONFIGURATION.md#lock-dsn-with-a-fallback)).
- **Test environment**: the allowlist is not enforced there, but `flock` (and `semaphore`) release each claim as soon
  as it returns, so a replay goes through. Override the resource with `slack_kit: ['in-memory']` in the test config
  and call `$client->disableReboot()` in tests that send the same request twice
  ([CONFIGURATION.md](CONFIGURATION.md#replay-lock-store-in-tests)).

### Values already posted to Slack

- **Unsigned JSON values** (posted before the app signed its buttons): set `interactions.legacy_value_key`,
  `legacy_action_map` and `legacy_until`. Use the **same** `legacy_until` instant the app already used (for
  The host application: its 1.122.1 deploy + 30 days), so the adoption does not reset the window. It must be a strict UTC
  instant such as `2026-12-05T00:00:00Z` (a literal in another form fails the build; an environment value in another
  form turns legacy off). Mapping a legacy action to `nowo_slack_kit.link.confirm` fails the build.
- **`nsk1` values signed by the app itself** (the host application 1.122.1 signs with the same format and the same
  `action_id`s): nothing to do as long as `kernel.secret` is unchanged. If it was rotated, list the old value in
  `interactions.previous_secrets` as an `%env()%` placeholder.
- **Link confirmations without `c`** (the 1.122.1 interim format `{acc, uid}`, no nonce): accepted while
  `legacy_until` is in the future; they expire after 24 h anyway. See the replay window in
  [SECURITY.md](SECURITY.md#residual-risks).
- `interactions.value_ttl` (default `P30D`) should match the lifetime the app used for its own values.
