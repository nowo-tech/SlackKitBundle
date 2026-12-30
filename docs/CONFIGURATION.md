# Configuration

All keys live under `nowo_slack_kit`. The tree is strict: unknown keys fail the build, numbers are range-checked and
security switches must be literal booleans (REQ-SF-006).

## Table of contents

- [Full reference with defaults](#full-reference-with-defaults)
- [api](#api)
- [http_client](#http_client)
- [apps and default_app](#apps-and-default_app)
  - [App credentials in the Slack settings section (1.13)](#app-credentials-in-the-slack-settings-section-113)
- [credentials](#credentials)
  - [settings_section](#settings_section)
- [installations](#installations)
- [ingress](#ingress)
  - [Lock DSN with a fallback](#lock-dsn-with-a-fallback)
  - [Replay lock store in tests](#replay-lock-store-in-tests)
- [interactions](#interactions)
  - [value_ttl](#value_ttl)
  - [previous_secrets (kernel.secret rotation)](#previous_secrets-kernelsecret-rotation)
  - [Legacy unsigned values: legacy_value_key, legacy_action_map, legacy_until](#legacy-unsigned-values-legacy_value_key-legacy_action_map-legacy_until)
  - [Link confirmations without c](#link-confirmations-without-c)
- [linking](#linking)
  - [from_click](#from_click)
- [test_connection](#test_connection)
- [rate_limit](#rate_limit)
- [channels](#channels)
- [health (1.14)](#health-114)
- [notifier](#notifier)
- [ui](#ui)
- [Messenger](#messenger)
- [Build-time refusals](#build-time-refusals)
- [Environment variables](#environment-variables)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
  - [Settings table](#settings-table)
  - [Serving them from the database](#serving-them-from-the-database)

## Full reference with defaults

```yaml
nowo_slack_kit:
    default_locale: en                # Slack-side texts when the account has no locale

    runtime_settings:
        source: config                # config | instance_settings (1.10, REQ-RUNTIME-004; env-only)

    http_client: null                 # 1.12: service id of the HttpClient of the Web API calls only; null = framework http_client (see "http_client")

    api:
        timeout: 5.0                  # idle timeout, 1..30 s (REQ-RUNTIME-001)
        max_duration: 10.0            # total duration cap, 1..30 s
        max_response_bytes: 1048576   # 64 KiB..8 MiB; larger responses are aborted

    default_app: default
    apps:
        default:
            app_id: null              # when set, api_app_id of every request must match (unless the installation records its own); required for "Add to Slack"
            signing_secret: null      # null = from the installation store; otherwise '%env(SLACK_SIGNING_SECRET)%'
            client_id: null           # OAuth client id ("Add to Slack", 1.3)
            client_secret: null       # '%env(SLACK_CLIENT_SECRET)%' only
            # 1.13: for default_app, app_id / client_id / client_secret are the fallback of the Slack settings section
            # (db_then_env, as a unit): see "App credentials in the Slack settings section (1.13)"

    installations:                    # several workspaces (1.3, spec 237)
        binding_store: null           # service id implementing SlackInstallationBindingStoreInterface | memory (tests / demos only)
        own_app_actors: false         # actors for own-app-verified clicks (literal boolean); the secret holder can act as any linked member: requires actor_filter
        actor_filter: null            # service id implementing SlackActorFilterInterface (last word on who may act on an installation)
        oauth:
            enabled: false            # "Add to Slack" routes under ui.prefix/install (literal boolean)
            authorizer: null          # service id implementing SlackInstallAuthorizerInterface (required when enabled)
            account_resolver: null    # SlackAccountResolverInterface service id (default: linking.account_resolver)
            scopes: [chat:write, channels:read, groups:read, users:read]  # required; a grant without one is refused
            optional_scopes: []       # requested, not required (chat:write.public, users:read.email…)
            state_ttl: 600            # 60..600 s
            return_route: null        # route the flow ends on (null: /)

    credentials:
        store: instance_settings      # instance_settings | memory (tests / demos only) | <service id implementing SlackInstallationStoreInterface>
        settings_section: slack       # instance_settings: section name | host store: true keeps the Slack section (1.8), false/name: none

    ingress:
        enabled: true
        prefix: /slack
        interactions_path: null       # full override, e.g. /hooks/slack/interactions
        events_path: null
        events_enabled: false
        max_body_bytes: 1048576       # 16 KiB..4 MiB
        max_skew_seconds: 300         # 30..300
        replay_lock_factory: lock.factory # symfony/lock LockFactory; Redis or DBAL store in production
        max_secret_candidates: 2      # 1..5
        signing_secret_resolver: null # service id implementing SigningSecretResolverInterface
        resolver_actors: false        # resolve actors for resolver-verified clicks bound to a workspace (opt-in)
        link_unfurl_resolver: null    # service id implementing SlackLinkUnfurlResolverInterface (1.11; needs events_enabled)
        async: false                  # Events API callbacks through Messenger (requires symfony/messenger)
        transport: async

    interactions:
        value_ttl: P30D               # lifetime of nsk1 values (ISO-8601 duration)
        previous_secrets: []          # earlier kernel.secret values, %env()% only, verify-only
        legacy_value_key: null        # key of the action name in legacy unsigned JSON values
        legacy_action_map: {}         # legacy action name => action_id
        legacy_until: null            # strict UTC instant 2026-12-05T00:00:00Z (exclusive) or '%env(SLACK_LEGACY_UNTIL)%'

    linking:
        enabled: false
        identity_store: null          # service id implementing SlackIdentityStoreInterface (required when enabled)
        account_resolver: null        # service id implementing SlackAccountResolverInterface (required when enabled)
        claim_ttl: PT24H              # age after which an unverified claim yields
        confirmation_ttl: PT24H       # exp of the confirmation button
        email_lookup: false           # "Find me by e-mail"; also needs the installation flag and users:read.email
        return_route: null            # route the account actions redirect to (null: /)
        rate_limiter_cache_pool: cache.app # cache pool service id holding the four limiters' counters
        claim_per_account:        { limit: 10, interval: '1 hour' }
        email_lookup_per_account: { limit: 5,  interval: '1 hour' }
        confirmation_per_account: { limit: 3,  interval: '1 hour' }
        confirmation_per_target:  { limit: 3,  interval: '1 hour' }
        from_click:                   # 1.4: identities per workspace, linked from a click
            enabled: false            # literal boolean; needs identity_store implementing SlackIdentityLinksInterface
            email_checker: null       # service id implementing SlackVerifiedEmailCheckerInterface (required when enabled)
            ttl: 600                  # link lifetime, 60..600 s
            manage_route: null        # host page listing identities ("not you? Unlink" in the DM; where actions end)
            layout: null              # UiKit layout of the confirm page (null: nowo_ui_layout.admin)
            allow_http: false         # http:// links in Slack messages (development and tests only)
            rate_limit: { limit: 10, interval: '1 hour' }   # previews + confirmations per account

    test_connection:
        enabled: true                 # only with the instance_settings store
        rate_limit: { limit: 5, interval: '1 minute' }

    rate_limit:
        max_retry_after: 300          # clamp of Slack's Retry-After, 1..3600 s

    channels:                         # 1.9: channel picker of bound workspaces (needs installations.binding_store)
        cache_ttl: 120                # seconds a channel list stays cached per (owner scope, workspace), 0..3600; 0 = no cache
        max_pages: 10                 # conversations.list pages of 200 channels read at most, 1..50
        cache_pool: cache.app         # cache pool service id of the lists (shared between workers)

    health:                           # 1.14: credential health (nowo-tech/credential-health-contract)
        enabled: true                 # reporter (tag nowo.credential_health_reporter) + call outcomes per credential
        connection: null              # DBAL connection service; null = doctrine.dbal.default_connection if it exists
        table: slack_kit_credential_health
        manage_route: null            # null = nowo_instance_settings_section {section: <Slack section>} when registered
        manage_route_parameters: {}   # scalar parameters of manage_route

    notifier:
        enabled: false                # nowo-slack:// chat transport (requires symfony/notifier)

    ui:
        prefix: /slack-kit            # prefix of the settings action and the account link routes
```

## api

Every Slack call uses the constant base URL `https://slack.com/api/` (not configurable), `max_redirects: 0`, the
`timeout` / `max_duration` above and a response cap enforced while downloading. `max_duration` should be ≥ `timeout`.
Keep both below PHP's `max_execution_time` and the web server's write timeout (see
[DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeout-hierarchy)).

## http_client

Since 1.12. Service id (with or without `@`) of the HttpClient of the **Web API calls only**
(`https://slack.com/api/…`, bot token in the `Authorization` header), for example a scoped client or one decorated
to count outbound calls. `null` (default) = the framework `http_client`, as before.

```yaml
framework:
    http_client:
        scoped_clients:
            slack.api_client:
                base_uri: 'https://slack.com/api/'   # the bundle always calls absolute URLs; the scope only matches them

nowo_slack_kit:
    http_client: slack.api_client
```

Incoming webhooks, `response_url` replies and the OAuth exchange **never** use it: the webhook URL and the
`response_url` are bearer credentials (the framework transport logger writes the request URL at `info` level, in
production too) and the OAuth request carries the client secret and the code (traced by the profiler in debug).
They always go through the logger-free, untraced `nowo_slack_kit.webhook_http_client`. To count them, decorate that
service with a wrapper that records the method, host, status and duration only, never the URL path or a body. It also sees the OAuth exchange; never record `$options`:

```php
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[AsDecorator('nowo_slack_kit.webhook_http_client')]
final class CountingSlackWebhookClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(#[AutowireDecorated] HttpClientInterface $client, private readonly OutboundCounter $counter)
    {
        $this->client = $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->counter->increment((string) parse_url($url, PHP_URL_HOST)); // host only: the path is the secret

        return $this->client->request($method, $url, $options);
    }
}
```

The host client cannot loosen the Web API calls: every request still sets the constant `https://slack.com/api/`
URL, `max_redirects: 0`, the `api.timeout` / `api.max_duration` above, `verify_peer` / `verify_host: true` and the
response cap enforced while downloading. Everything else the client adds by default does reach `slack.com`:
**default headers** (`headers`, `auth_bearer`, `auth_basic`), a `proxy`, `bindto`, a `base_uri` (ignored, the URLs are
absolute). Do not give it headers or credentials meant for another service. The value is read when the container is
built (env-only).

Rules for the client you pass:

- **No secrets in logs or traces.** A decorator or logger on that client must never record the `Authorization`
  header or a request / response body (message texts and `users.info` profiles are personal data). Record
  the method, the Web API method (path), status and duration only.
- **No `retry_failed`.** `chat.postMessage` and the other writes are not idempotent: a retried call can post twice.
  Rate limits are already handled by the bundle (`SlackRateLimitedException`, the Messenger middleware).
- **The framework `http_client` brings in the profiler.** Pointing it at `http_client` (or a scoped client of it),
  like the default, puts every Web API call in the profiler and the HttpClient logger. The profiler (debug) shows the
  `Authorization` header; the logger writes the method and URL at `info` level, in production too, and never a header.
  Never enable the profiler in production.

## apps and default_app

An **app** is a Slack app the host operates. `default_app` must be a key of `apps` (`^[a-z0-9_]{1,32}$`). The
ingress verifies `POST {prefix}/interactions` with the default app and `POST {prefix}/interactions/{app}` with the
named app.

- `signing_secret`: `null` reads it from the installation store (InstanceSettings: `slack.signing_secret`). Any other
  value must be an `%env()%` placeholder; a literal fails the build so a secret never lands in VCS.
- `app_id`: when set, `api_app_id` of every interaction and event must equal it (403 otherwise).
- `client_id`, `client_secret`: the OAuth client of "Add to Slack" (`client_secret` an `%env()%` placeholder only).
- For `default_app`, `app_id`, `client_id` and `client_secret` can come from the Slack settings section instead
  (1.13, next section).

### App credentials in the Slack settings section (1.13)

Owner decision (via the host application, 2026-12-27): the Slack app credentials live in the database. The Slack settings
section (`slack`, or the `credentials.settings_section` name; present with the `instance_settings` store or with a
host store and `settings_section: true`) has three more fields for the **default app**:

| Field | Stored as | Validation |
| --- | --- | --- |
| `app_id` | plain | `^A[A-Z0-9]{2,30}$` |
| `client_id` | plain | `<digits>.<digits>` |
| `client_secret` | encrypted secret, **write-only** (rendered empty, "leave blank to keep", never revealable) | 16-128 letters or digits |

**Resolution: `db_then_env`, as a unit, never mixed.**

| Section holds | Source | Result |
| --- | --- | --- |
| all three, well-formed | `db` | the section's three values |
| one or two of them, or a malformed one | `db` (incomplete) | **not configured**: `isOAuthReady()` false, "Add to Slack" off (start route 404, no Twig action), host OAuth flows must not start; the ingress `api_app_id` check fails closed (403, reason `app_credentials`) for installations that record no app id. Never completed from the configuration |
| none of them | `env` (or `none` when nothing is configured either) | `apps.<default_app>.app_id / client_id / client_secret` exactly as in 1.12 (each value on its own, as before) |
| the section cannot be read | `none` (incomplete) | not configured, warning with the exception class only; the configuration is **not** used in its place |

Other apps (`apps.<name>` other than `default_app`) always use their configured values.

**Saved together (1.13.1).** A save of the section that changes any of the three must leave all three stored or none:
otherwise it is refused, nothing is saved, and the form shows "Enter the Slack app id, client id and client secret
together, or clear all three." on each missing field (the API and import refuse it with Instance Settings'
`InvalidSettingValueException`). A blank client secret keeps the stored one; a blank `app_id` or `client_id`, or the
client secret's clear box, removes it. A save that does not change any of the three (e.g. only the bot token) is
accepted even while a partial set from 1.13.0 is stored; such a set keeps the "incomplete" behaviour above until it is
completed or cleared.

Read it from `Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface` (public service; default
`SlackAppConfigProvider`):

```php
$config = $appConfig->current();          // SlackAppConfig: one read for several values
$config->source;                          // 'db' | 'env' | 'none'
$config->isOAuthReady();                  // app id, client id and client secret all set
$appConfig->clientId();                   // ?string
$appConfig->clientSecret();               // ?SlackSecret, server-side only: ->reveal() where it is sent to Slack
```

Every call reads the section again (nothing memoised, nothing compiled into the container), so a saved change applies
to the next use in FPM and in a FrankenPHP worker (kernel reset off) without a restart. The configured `%env()%`
values are resolved by the container when the provider is created. A host replaces the provider by aliasing the
interface to its own service (keep it worker-safe). The section shows the active source as a notice (this section,
the environment, not configured, incomplete, unreadable), never a value. Saving the section dispatches Instance
Settings' `SettingsChangedEvent`: `app_id` / `client_id` as `{from, to}`, `client_secret` as `{changed: true}` only.

## credentials

| `store` | Behaviour |
| --- | --- |
| `instance_settings` (default) | `InstanceSettingsInstallationStore`: one app, one installation, section `settings_section` (default `slack`) with `bot_token` (secret), `signing_secret` (secret), `team_id`, `allow_email_lookup` and (1.8) the read-only `team_name` filled by *Test connection*. Requires `nowo-tech/instance-settings-bundle`; enables the **Slack** settings section and *Test connection* |
| `memory` | `InMemoryInstallationStore`: tests and demos only, **never in production** (the build fails outside `kernel.debug` and the `test` env); back to its initial state at every request, Messenger message and outermost console command, and on `kernel.reset` |
| any other string | The service id of your `SlackInstallationStoreInterface` (multi-tenant hosts) |

The store contract (encryption at rest, scoped reads, idempotent `markRevoked()`) is in
[SECURITY.md](SECURITY.md#installation-store-contract).

### settings_section

| `store` | `settings_section` | Result |
| --- | --- | --- |
| `instance_settings` | a name (default `slack`) or `false` (= `slack`) | The section of that name, as in 1.7 |
| `instance_settings` or `memory` | `true` | **Build error**: the option is for a host store (`instance_settings` always has the section; `memory` has none) |
| host service id | a name or `false` (default) | No settings section, no *Test connection* (1.7 behaviour, byte-identical) |
| host service id | `true` (1.8) | The **Slack** section (named `slack`: `bot_token` and `signing_secret` encrypted and write-only, `team_id`, `allow_email_lookup`) and *Test connection* stay registered as the host store's **default installation**. Requires `nowo-tech/instance-settings-bundle` (the build fails with a clear message without it) |

With `true`, the bundle registers `Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation` (public,
autowirable). Your store learns which installation is the default by asking it: `handles($key)` is true for the
default app with no workspace, or in the section's workspace while the section holds a bot token; delegate `find()`, `findSigningSecret()`, `save()` and
`markRevoked()` for those keys ([USAGE.md](USAGE.md#a-host-store-with-the-settings-section-18)). *Test connection* runs
`auth.test` with the default installation's bot token read through your store and saves the workspace id it finds back
into the section through `save()`. Uninstalling or revoking the default installation never clears the section: the
helper refuses (warning on the `slack` channel); an administrator removes the bot token explicitly in the section.
"Add to Slack" and other installations stay in your own storage; "Add to Slack" into the workspace of the default
installation is refused (`default_installation`) until its bot token is removed.

## installations

Several workspaces behind one app (spec 237). `binding_store` gives owner scopes the use of installations; the
revocation event lists them. `own_app_actors` (off) lets clicks verified with an installation's own-app secret resolve
an actor; whoever holds that secret can sign as any member, so enable it only with an `actor_filter` that limits actors
to the accounts of the scopes bound to the installation ([SECURITY.md](SECURITY.md#several-workspaces-13-spec-237)). `oauth.enabled` mounts "Add to Slack" (`POST {ui.prefix}/install/{app}/{scope_type}/{scope_id}`,
`GET {ui.prefix}/install/callback`) and needs: a `credentials.store` that keeps several installations (not
`instance_settings`), `binding_store`, `oauth.authorizer`, an account resolver, a non-empty `scopes` list, and for
each app offered: `app_id`, `client_id` and `client_secret`. The single-use state uses `ingress.replay_lock_factory`
and the session. Build-time refusals: `oauth` with the `instance_settings` store or without `binding_store`,
authoriser or account resolver; empty `scopes`; a literal `client_secret`; `oauth.enabled` or `own_app_actors` as an env placeholder; `own_app_actors: true` without `actor_filter`;
`binding_store: memory` outside debug and test.

## ingress

Routes (loaded by the `nowo_slack_kit` route loader):

| Route | Path (defaults) |
| --- | --- |
| `nowo_slack_kit_interactions` / `nowo_slack_kit_interactions_app` | `POST /slack/interactions`, `POST /slack/interactions/{app}` |
| `nowo_slack_kit_events` / `nowo_slack_kit_events_app` | `POST /slack/events`, `POST /slack/events/{app}` (only with `events_enabled: true`) |

- `interactions_path` / `events_path` replace `{prefix}/interactions` / `{prefix}/events` entirely (keep a URL that is
  already pasted in a Slack app, e.g. `/hooks/slack/interactions`).
- `max_skew_seconds` is the timestamp window. A verified signature is claimed **atomically** with a `symfony/lock`
  key (`createLock(<sha256 of the signature>, 2 × max_skew_seconds, autoRelease: false)->acquire(false)`) that is
  never released, so a second copy is refused even when both arrive at once. The key is the signature alone, so apps
  that share one signing secret cannot replay a request once per `{app}` route. Events API `event_id`s are claimed
  the same way for one hour and released when handling fails, so Slack's retry of a failed event goes through (the
  failed delivery answers 500 `Event handling failed`).
- `replay_lock_factory` is the `LockFactory` service id (default `lock.factory`, FrameworkBundle's default lock
  resource, whose own default store is `semaphore` when `ext-sysvsem` is loaded and `flock` otherwise). Prefer a dedicated resource shared by every worker and server, so the app's own locks are untouched:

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

  Outside debug and test (`kernel.debug: false` and an environment other than `test`) only an **allowlist** of
  expiring shared stores builds (`ReplayGuard::EXPIRING_STORES`: Redis, Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB, or a `StoreFactory` connection
  service of Redis / RedisArray / RedisCluster / Relay / Predis / Memcached / PDO / DBAL `Connection` / MongoDB
  `Collection` / `DynamoDbClient`). `CombinedStore` members are checked one by one (all must pass; an empty one is
  refused). Refused: local stores (`flock`, `semaphore`, `in-memory`, `null`, in-memory SQLite such as `sqlite::memory:`), session-scoped ones whose locks ignore
  the TTL (`pgsql+advisory:`, `pgsql+advisory://`, `postgres(ql)+advisory://` advisory locks, `zookeeper://`
  ephemeral nodes) and any unknown DSN or store class. Plain `pgsql:` / `postgresql://` are fine. A store the build
  cannot see (an `%env()%` DSN, a factory-built service) is checked at runtime with `ReplayGuard::isSharedStore()` /
  `isSharedDsn()`; a refused one makes every ingress request fail (500). A custom factory whose store is not visible
  at all is trusted as configured. `ingress.replay_cache_pool` no longer exists.
- When the lock store cannot be reached, replay protection fails closed: the ingress answers `503` + `Retry-After: 5`
  without handling the request, the install callback and the link flows refuse with a flash. Several servers must
  share **one** store; see [CONCURRENCY.md](CONCURRENCY.md).
- Events API delivery is **at-least-once**: a failed delivery releases its `event_id`, so Slack's retry runs the
  handler again (partial side effects repeat), and a slow handler that fails after Slack's retry was already answered
  200 loses the event (Slack does not retry again). Keep event handlers idempotent and prefer `async: true`.
- `signing_secret_resolver`: a host service that proposes extra secrets for the default interactions route from a
  bounded, unverified peek of the payload (per-destination secrets). At most `max_secret_candidates` are tried.
  Whoever holds such a secret can sign any `team.id` and `user.id`, so a click verified with one gets **no actor**
  (handlers with `requiresActor` answer 403), legacy unsigned values are refused on it, and the built-in link
  confirmation refuses it.
- `resolver_actors: true` (opt-in) resolves an actor for a resolver-verified click only when the resolver returned
  the secret as `Ingress\ResolvedSigningSecret($secret, $team)` and the click's `team.id` equals that bound workspace.
  It trusts **every holder of every destination secret** to sign any member id of that workspace; enable it only when
  those secrets are known to your operators alone. The bound team must come from a **host-verified** source
  (`auth.test` with the destination's own bot token, OAuth, or an operator), never from a value typed or chosen by
  whoever holds or pasted the destination secret, or the actor spoofing of FS-M1 returns under the opt-in. The opt-in
  only restores the actor: legacy unsigned values and link confirmations stay refused on resolver-verified clicks.
- `link_unfurl_resolver` (1.11): a host service implementing `Unfurl\SlackLinkUnfurlResolverInterface`. When set,
  verified `link_shared` events are unfurled with `chat.unfurl` for the URLs the service returns a card for; off when
  null. Requires `events_enabled: true` (the build fails otherwise), the `links:read` / `links:write` scopes, the
  `link_shared` bot event and the app's unfurl domains ([USAGE.md](USAGE.md#link-unfurling-111)). The unfurl runs in
  the Messenger worker with `async: true` (**recommended in production**), inline before the answer otherwise. Inline,
  the whole answer (listeners, resolver, `chat.unfurl` capped at 2 seconds) must reach Slack within 3 seconds: slow
  answers make Slack retry and repeated ones count towards Slack disabling event delivery. The resolver gets a
  0.8-second budget inline; over it, the unfurl is skipped and logged.
  The `event_id` de-duplication uses the same `replay_lock_factory` store as the replay memory, so it holds across
  servers and worker restarts only on an expiring shared store (Redis, DBAL / PDO).
- `async: true` sends verified `event_callback` envelopes to Messenger as `HandleSlackEvent` on `transport` and
  answers Slack at once; `false` dispatches them inline.

The ingress routes must not require authentication; add a firewall with `security: false` for their paths
([INSTALLATION.md](INSTALLATION.md#firewall)).

### Lock DSN with a fallback

To reuse an existing variable (for example `REDIS_URL`) when `SLACK_KIT_LOCK_DSN` is not set, do **not** write
`%env(default:REDIS_URL:SLACK_KIT_LOCK_DSN)%`. The first argument of Symfony's `default:` env var processor is the
name of a **container parameter**, not of an environment variable
([EnvVarProcessor](https://symfony.com/doc/current/configuration/env_var_processors.html): `env(default:fallback_param:BAR)`
returns the parameter `fallback_param` when `BAR` is missing or empty). With no parameter called `REDIS_URL`, Symfony
throws `Invalid env fallback in "default:REDIS_URL:SLACK_KIT_LOCK_DSN": parameter "REDIS_URL" not found.` when the
lock store is built, so every ingress request fails. Working patterns:

```yaml
# 1. A fallback parameter that reads the other variable
parameters:
    slack_kit_lock_dsn_fallback: '%env(REDIS_URL)%'

framework:
    lock:
        resources:
            default: ['%env(LOCK_DSN)%']
            slack_kit: ['%env(default:slack_kit_lock_dsn_fallback:SLACK_KIT_LOCK_DSN)%']
```

```dotenv
# 2. Or no processor at all: Dotenv expands variables (the resource stays '%env(SLACK_KIT_LOCK_DSN)%')
SLACK_KIT_LOCK_DSN=${REDIS_URL}
```

Or point the resource straight at the shared variable (`slack_kit: ['%env(REDIS_URL)%']`). Whatever the pattern,
the DSN comes from the environment, so the allowlist checks the resulting store at runtime (a refused store makes
every ingress request fail with 500).

### Replay lock store in tests

In the `test` environment (and whenever `kernel.debug` is true) the allowlist is **not** enforced, so a test suite
needs no Redis. That does not make every local store usable for replay tests:

- **`flock`** (and `semaphore`) remember nothing across claims. `FlockStore` keeps the lock in a file handle held
  by the lock's key; `ReplayGuard::claimSignature()` keeps no reference to the lock, so the handle is closed and the
  OS releases the lock as soon as the claim returns (an Events API claim lives until the request ends). A replayed
  request is accepted again, so a test that expects the second copy to be refused fails. `semaphore` behaves the
  same: the System V semaphore lives in the lock's key and is released when that key is freed (at the latest when
  the request ends).
- **`in-memory`** keeps every claim in the store object until its TTL, independent of the lock object, so the second
  copy of a signature or `event_id` is refused for as long as the container lives. Use it for the SlackKit resource
  in the test environment:

  ```yaml
  # config/packages/test/framework.yaml (or when@test:)
  framework:
      lock:
          resources:
              slack_kit: ['in-memory']   # replaces the production DSN; resources are not deep-merged
  ```

- `KernelBrowser` reboots the kernel between requests by default, which builds a new container and so a new, empty
  `InMemoryStore`. In a test that sends the same signed request twice, call `$client->disableReboot()` before the
  first request (or point the resource at a real shared store, such as a Redis service or a file-backed SQLite DBAL
  connection, when the claims must survive reboots).

Never ship `in-memory` outside tests: each PHP worker or FPM process has its own memory (it is refused outside debug
and test anyway).

## interactions

### value_ttl

ISO-8601 duration (`P30D`, `PT12H`, …), parsed at build time (literal only). `exp` of every signed value is now +
`value_ttl`, except link confirmations, whose `exp` is now + `linking.confirmation_ttl`. A per-call TTL can be passed
to `ButtonValueCodec::sign()`.

### previous_secrets (kernel.secret rotation)

The button key is HKDF-SHA256 of `kernel.secret` (`info = nowo_slack_kit.button.v1`). Anyone who knows
`kernel.secret` can forge every `nsk1` value: use a random value of at least 32 bytes. A shorter value or a known
placeholder (`change_this…`, `demo-secret`, `ThisTokenIsNotSoSecretChangeIt`…) logs a warning with
`reason: weak_kernel_secret` when the key is derived. After rotating `kernel.secret`,
list the old value so buttons already in Slack keep verifying until they expire:

```yaml
nowo_slack_kit:
    interactions:
        previous_secrets:
            - '%env(PREVIOUS_APP_SECRET)%'
```

Each entry must be an `%env()%` placeholder (a literal fails the build). Previous keys only verify; new values are
always signed with the current key. Remove the entry after `value_ttl`.

### Legacy unsigned values: legacy_value_key, legacy_action_map, legacy_until

For buttons posted by an in-app integration **before** it signed its values (plain JSON such as
`{"a":"resolve","p":"…"}`). Never accepted on resolver-verified or own-app clicks:

```yaml
nowo_slack_kit:
    interactions:
        legacy_value_key: a
        legacy_action_map:
            resolve: acme.issue.resolve
        legacy_until: '%env(SLACK_LEGACY_UNTIL)%'   # e.g. 2026-12-31T00:00:00Z
```

- `legacy_until` is a strict UTC instant, **exclusive**: `YYYY-MM-DDTHH:MM:SS` followed by `Z` or `+00:00`
  (`^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|\+00:00)$`, parsed by `LegacyValuePolicy::parseUntil()`). From that
  instant on, legacy values get the same 403 and *This button is no longer valid* as a bad MAC. A literal in any other
  form (relative strings such as `+30 days` or `tomorrow`, which would roll forward on every boot, a date without a
  zone, another offset) fails the build; an `%env(SLACK_LEGACY_UNTIL)%` value in any other form (empty included)
  turns legacy mode **off** at runtime.
- A legacy action cannot map to `nowo_slack_kit.link.confirm` (the build fails): confirmations are bound to the claim
  time and unsigned confirmations are never accepted.
- `legacy_value_key` requires `legacy_until` and a non-empty `legacy_action_map` (legacy mode is always time-boxed).
- A value starting with `nsk` is never treated as legacy, even when its signature fails.
- Legacy relaxes only the value MAC and expiry: the request signature, window, replay and workspace checks, and the
  actor rules, still apply. Accepted legacy clicks are logged at `info` so you can watch usage fall to zero.

### Link confirmations without c

Signed confirmation values carry `{acc, c, uid}`; `c` (the claim time) binds the button to one claim. A signed
confirmation **without** `c` (the interim format `{acc, uid}` of the host application 1.122.1, which has no nonce store) is
accepted only while `legacy_until` is set and in the future, whatever `legacy_value_key` says. See the replay window
in [SECURITY.md](SECURITY.md#residual-risks).

## linking

Requires two host services (ids, not classes) — see [USAGE.md](USAGE.md#account-linking):

- `identity_store`: `SlackIdentityStoreInterface` (your accounts table stores the Slack id, claim time and
  verification time);
- `account_resolver`: `SlackAccountResolverInterface` (current user → account id).

The four limiters are fixed-window Symfony rate limiters stored in the `rate_limiter_cache_pool` cache pool (default
`cache.app`; `@` prefix accepted). Point it at a dedicated pool on a persistent adapter (Redis, filesystem, PDO), or,
in tests, a pool that survives between requests when `cache.app` is an `ArrayAdapter`. Note that FrameworkBundle's
`cache.rate_limiter` inherits `cache.app`'s adapter, so it is no way out of an `ArrayAdapter` `cache.app` (audit IL-I11). The pool must keep the counters:
a `NullAdapter` pool fails the container compile in every environment, and an `ArrayAdapter` pool (one request, or
one worker) fails it unless `kernel.debug` is true or the environment is `test` (`LinkingLimiterPoolPass`, audit
IL-L2). The *Test connection* limiter keeps `cache.app` whatever this option says. `limiter` keys `acc:<account>` and
`slack:<team>:<user>` for the per-target confirmation limit). A refusal sends nothing, returns `RATE_LIMITED` and
dispatches `SlackConfirmationRateLimitedEvent`.

### from_click

Link-from-click (spec 237 T000b, [USAGE.md](USAGE.md#identities-per-workspace-and-linking-from-a-click-14)). Needs
`linking.enabled`, an `identity_store` implementing `SlackIdentityLinksInterface`, an `account_resolver` and
`email_checker`; the build fails otherwise. Routes under `{ui.prefix}/account/slack`: `GET|POST /link/{token}`,
`POST /unlink/{team}`. The single-use claim and the confirmation locks use `ingress.replay_lock_factory`; the limiter (confirmations only) uses
`rate_limiter_cache_pool`. The Slack app needs `users:read` (and `users:read.email` unless every installation opts in
to `allowUnverifiedLinkConfirm`).

## test_connection

The *Test connection* action of the settings section (`POST {ui.prefix}/settings/test-connection`, CSRF,
InstanceSettings access checker) calls `auth.test`, flashes the workspace and bot user, fills `team_id` when it is
empty and (1.8) stores the workspace name in `team_name` on every success (a failure changes nothing). Rate limited per user. Registered with the `instance_settings` store, and with a host store when
`credentials.settings_section: true`.

## rate_limit

`max_retry_after` clamps Slack's `Retry-After` (digits only; 30 s when absent) in `SlackRateLimitedException`. A 429
is remembered per (installation, method) until then and later calls fail fast with the remaining delay.

`max_attempts` (default 3, 1..20) bounds the Messenger retry middleware: it counts deliveries with Messenger's
`RedeliveryStamp` and, at the limit, rethrows the original failure so the transport's own retry limit and failure
transport apply.

## channels

`SlackChannelDirectoryInterface` (1.9, [USAGE.md](USAGE.md#channel-picker-of-a-bound-workspace-19)) is registered only
with `installations.binding_store`. It caches each list in `cache_pool` under a key of (owner scope, workspace) for
`cache_ttl` seconds (default 120; 60–300 suits a picker opened on demand; 0 disables the cache). The age is checked
against the clock as well as the pool's own expiry. `postableChannels(..., refresh: true)` and `forget()` bypass or
drop an entry. `max_pages` (default 10, so up to 2 000 channels) bounds the `conversations.list` calls of one list;
past it the list is cut, returned and cached as it is, and a warning is logged. Each `refresh: true` costs up to
`max_pages` calls of the workspace's shared Tier-2 budget: rate-limit refreshes per scope in the host. Use a shared pool (Redis, `cache.app` on a shared filesystem) when
several servers run the host; an `ArrayAdapter` pool only shares the list within one worker.

## health (1.14)

The credential health reporter of [nowo-tech/credential-health-contract](https://github.com/nowo-tech/credential-health-contract)
0.1 and the outcome of the Web API calls per credential ([USAGE.md](USAGE.md#credential-health-114)). All options are
read when the container is built.

| Option | Default | Meaning |
| --- | --- | --- |
| `enabled` | `true` | Register `SlackCredentialHealthReporter` (autoconfigured with the contract tag `nowo.credential_health_reporter`) and record call outcomes. `false`: no reporter, no recorder, no table. |
| `connection` | `null` | DBAL connection service of the outcome table. `null`: `doctrine.dbal.default_connection` when it exists (and doctrine/dbal is installed), written through a **dedicated session** built once per process from its parameters (same database, separate connection, so writes never join a host transaction); else nothing is recorded and the reports carry the configuration state only. An explicit id is used **as is** and must be a connection the application does not wrap in transactions: while it is inside one, outcome writes are skipped (logged at `notice`). An explicit id that does not exist fails the build. |
| `table` | `slack_kit_credential_health` | Table name, `^[a-z][a-z0-9_]{0,62}$`. With the ORM it is added to the schema of the entity manager on that connection (`doctrine:migrations:diff`); DDL in [UPGRADING.md](UPGRADING.md#credential-health-114). |
| `manage_route` | `null` | Route name of the page where a person fixes a Slack credential (each report's `manageRoute`). `null`: `nowo_instance_settings_section` with `section: <Slack section>` when the Slack settings section is registered, else none. Never a URL. |
| `manage_route_parameters` | `{}` | Scalar route parameters (names like `section`, never integers; no secret, no person id). Used only with `manage_route`. |

Writes: an outcome change (success after a failure, a failure after a success, another failure category or code) is
written at once; the same outcome at most once a minute per credential (a throttled call is one plain read). On
PostgreSQL each write runs with `lock_timeout` 2 s. A failed write is logged at `warning` (exception class only) and
never breaks the Slack call nor a host transaction ([CONCURRENCY.md](CONCURRENCY.md#credential-health-outcomes-114)).

Connections: "once per process" holds for long-running workers (FrankenPHP worker mode, RoadRunner, Messenger
consumers). On PHP-FPM the dedicated session is opened per request that records an outcome and closed at the end of
the request: count up to one extra connection per concurrent request that makes Slack calls in `max_connections`
and in poolers (PgBouncer, ProxySQL).

Tests: with DAMA's static driver (`dama/doctrine-test-bundle` 8 and later) the dedicated connection gets DAMA's static
session, the one the test's connection uses. DAMA keeps a transaction open there, so outcomes are not written (1.14.3:
also before the test's connection is opened) and a log line says so. Set `health.enabled: false` in
`when@test`.

Session check: behind PgBouncer in transaction pooling, ProxySQL or a primary / replica connection, two connections
can report the same session id by coincidence (a match is read twice before it counts). The dedicated connection
always runs with auto-commit on, whatever the configured connection's `auto_commit` or an init command that sets
`autocommit=0` on MySQL / MariaDB; with a primary / replica connection it is a plain connection to the primary. An
explicit `health.connection` must have autocommit on: otherwise outcomes are not written there (logged).

## notifier

With `symfony/notifier` installed and `notifier.enabled: true`, the chat transport factory for
`nowo-slack://default?app=<app>&team=<T…>` is registered ([USAGE.md](USAGE.md#notifier-transport)). Enabling it
without `symfony/notifier` fails the build.

## ui

`prefix` of the bundle's UI routes: `{prefix}/settings/test-connection` and `{prefix}/account/slack/{claim,find,confirm,unlink}`.

## Messenger

When `symfony/messenger` is installed the bundle registers the middleware service
`nowo_slack_kit.messenger.rate_limit_retry`. Add it to a bus to retry handlers that fail with a Slack rate limit after
`Retry-After` (through the transport's retry strategy), at most `rate_limit.max_attempts` deliveries:

```yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - nowo_slack_kit.messenger.rate_limit_retry
```

## Build-time refusals

The container build fails when:

- a signing secret or a `previous_secrets` entry is a literal instead of an `%env()%` placeholder;
- a security switch (`ingress.enabled`, `ingress.events_enabled`, `ingress.async`, `linking.enabled`,
  `linking.email_lookup`, `test_connection.enabled`, `notifier.enabled`) is not a literal boolean;
- `default_app` is not a key of `apps`;
- `ingress.link_unfurl_resolver` without `ingress.events_enabled: true`;
- `linking.enabled` without `identity_store` and `account_resolver`;
- `ingress.async` without `symfony/messenger`, `notifier.enabled` without `symfony/notifier`,
  `credentials.store: instance_settings` or `credentials.settings_section: true` without InstanceSettingsBundle;
- `credentials.settings_section: true` with the `instance_settings` or `memory` store;
- `runtime_settings.source: instance_settings` without InstanceSettingsBundle, or with
  `credentials.settings_section: slack_kit` (the runtime settings section name);
- `legacy_value_key` without `legacy_until` and `legacy_action_map`, a literal `legacy_until` that is not a strict
  UTC instant (`2026-12-05T00:00:00Z`), or a `legacy_action_map` target `nowo_slack_kit.link.confirm`;
- the replay lock factory (`ingress.replay_lock_factory`) does not exist, or, while `kernel.debug` is false outside
  the `test` environment, its store is not an expiring shared store (Redis, Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB): the message reads "the
  replay lock store is not an expiring shared store (…) … Point nowo_slack_kit.ingress.replay_lock_factory at a
  dedicated framework.lock resource.";
- `value_ttl`, `claim_ttl` or `confirmation_ttl` is not an ISO-8601 duration;
- two handlers declare the same `action_id`, a handler's `action_id` is malformed, or a `legacy_action_map` target
  has no handler.

## Environment variables

None is required by the bundle. Common placeholders (values are examples, never real secrets):

```dotenv
# .env.local (never committed)
SLACK_SIGNING_SECRET=testsigningsecretnotreal00000000   # 16-128 letters or digits
SLACK_LEGACY_UNTIL=                                     # empty = legacy off; else e.g. 2026-12-05T00:00:00Z
PREVIOUS_APP_SECRET=
SLACK_KIT_LOCK_DSN=redis://redis:6379                   # framework.lock.resources.slack_kit: replay memory
# SLACK_KIT_LOCK_DSN=${REDIS_URL}                       # reuse another variable (not %env(default:REDIS_URL:…)%)
```

For a fallback to another variable see [Lock DSN with a fallback](#lock-dsn-with-a-fallback); for the test
environment see [Replay lock store in tests](#replay-lock-store-in-tests).

With the default `instance_settings` store the bot token (`xoxb-PLACEHOLDER` in examples) and the signing secret are
entered in the admin section and stored encrypted; no environment variable is needed. Since 1.13 the same holds for
the default app's `app_id`, `client_id` and `client_secret` (`SLACK_APP_ID`, `SLACK_CLIENT_ID`, `SLACK_CLIENT_SECRET`
become an optional fallback, see [App credentials in the Slack settings section (1.13)](#app-credentials-in-the-slack-settings-section-113)).

## Runtime settings (REQ-RUNTIME-004)

Since 1.10 the env-style settings that are not security controls are served by one port,
`Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface::current(): SlackKitConfig`. The bundle asks it on
every use (each Slack call, each channel list, each failed Messenger delivery, each translated Slack text), never when
the container is built, so a value saved in the database applies to the next use without a cache clear or a worker
restart (FrankenPHP worker mode, no kernel reset). `SlackKitConfig` clamps every value to the ranges below: a
provider is never trusted.

The same list is exposed in code as `SlackKitSettings::SETTINGS` / `SlackKitSettings::settings()` (type, default,
secret, env-only, source, configuration path, environment variable), and `SlackKitSettings::runtimeKeys()` lists the
keys the port serves, so a host can build its settings screen or seed values generically.

### Settings table

**Served by the port (may come from the database).** The key is the Instance Settings field of the `slack_kit`
section.

| Key | Configuration | Type and range | Default | Secret | Env-only |
| --- | --- | --- | --- | --- | --- |
| `default_locale` | `default_locale` | string; the configured value passes through as in 1.9, a database value must be a locale (`en`, `es`, `pt_BR`…; anything else keeps the configured one) | `en` | no | no |
| `api_timeout` | `api.timeout` | float, 1..30 s | `5.0` | no | no |
| `api_max_duration` | `api.max_duration` | float, 1..30 s (link-from-click locks last this + 10 s) | `10.0` | no | no |
| `api_max_response_bytes` | `api.max_response_bytes` | int, 65 536..8 388 608 | `1048576` | no | no |
| `rate_limit_max_retry_after` | `rate_limit.max_retry_after` | int, 1..3600 s | `300` | no | no |
| `rate_limit_max_attempts` | `rate_limit.max_attempts` | int, 1..20 | `3` | no | no |
| `channels_cache_ttl` | `channels.cache_ttl` | int, 0..3600 s | `120` | no | no |
| `channels_max_pages` | `channels.max_pages` | int, 1..50 | `10` | no | no |

**Slack credentials from the encrypted installation store.** Not served by the port: the configuration value wins,
and when it is null the installation store answers (the `slack` Instance Settings section by default, stored
encrypted, or the host's `SlackInstallationStoreInterface`).

| Key | Type | Default | Secret | Env-only |
| --- | --- | --- | --- | --- |
| `apps.<name>.signing_secret` (`SLACK_SIGNING_SECRET`) | string | null | yes | no |

**Default app credentials from the Slack settings section (1.13, `source: settings_section`).** Not served by the
port: `SlackAppConfigProviderInterface` reads the section fields `app_id`, `client_id`, `client_secret` and falls back
to the configuration as a unit ([details](#app-credentials-in-the-slack-settings-section-113)); other apps keep the
configuration.

| Key | Type | Default | Secret | Env-only |
| --- | --- | --- | --- | --- |
| `apps.<name>.app_id` | string | null | no | no |
| `apps.<name>.client_id` | string | null | no | no |
| `apps.<name>.client_secret` (`SLACK_CLIENT_SECRET`) | string | null | yes (encrypted in the section, `%env()%` in the configuration) | no |

**Env-only (rule 6): read when the container is built, never from the database.**

| Key | Type | Default | Secret | Why env-only |
| --- | --- | --- | --- | --- |
| `runtime_settings.source` | `config` \| `instance_settings` | `config` | no | selects the provider (wiring) |
| `http_client` | service id | null | no | wiring of the Web API HTTP client (1.12) |
| `default_app` | string | `default` | no | app identity and wiring |
| `credentials.store`, `credentials.settings_section` | string | `instance_settings`, `slack` | no | wiring of the installation store |
| `installations.binding_store`, `actor_filter`, `oauth.enabled`, `oauth.authorizer`, `oauth.account_resolver`, `oauth.return_route` | string / bool | null / false | no | wiring and existence of routes |
| `installations.own_app_actors` | bool | false | no | security: who may act for a click |
| `installations.oauth.scopes`, `optional_scopes`, `state_ttl` | list / int | see reference | no | security: required grant and install-state lifetime |
| `ingress.enabled`, `prefix`, `interactions_path`, `events_path`, `events_enabled`, `async`, `transport`, `replay_lock_factory`, `signing_secret_resolver`, `link_unfurl_resolver` | bool / string | see reference | no | routes and wiring |
| `ingress.max_body_bytes`, `max_skew_seconds`, `max_secret_candidates`, `resolver_actors` | int / bool | `1048576`, `300`, `2`, false | no | security: checks of unauthenticated requests before and during signature verification |
| `interactions.value_ttl` | ISO-8601 duration | `P30D` | no | security: lifetime of signed button values |
| `interactions.previous_secrets` | list | `[]` | yes | system signing keys (`kernel.secret` rotation) |
| `interactions.legacy_value_key`, `legacy_action_map`, `legacy_until` (`SLACK_LEGACY_UNTIL`) | string / map | null / `[]` | no | security: the unsigned legacy window |
| `linking.enabled`, `identity_store`, `account_resolver`, `return_route`, `rate_limiter_cache_pool`, `from_click.enabled`, `from_click.email_checker`, `from_click.manage_route`, `from_click.layout` | bool / string | see reference | no | wiring and routes |
| `linking.claim_ttl`, `confirmation_ttl`, `email_lookup`, `from_click.ttl`, `from_click.allow_http` | duration / bool / int | `PT24H`, `PT24H`, false, `600`, false | no | security: link token lifetimes, e-mail lookup and http links |
| `linking.*.limit` / `interval`, `linking.from_click.rate_limit.*`, `test_connection.rate_limit.*` | int / string | see reference | no | security: brute-force limiters, built when the container is built |
| `test_connection.enabled`, `channels.cache_pool`, `notifier.enabled`, `ui.prefix` | bool / string | see reference | no | wiring and routes |
| `health.enabled`, `health.connection`, `health.table`, `health.manage_route`, `health.manage_route_parameters` | bool / string / map | `true`, null, `slack_kit_credential_health`, null, `{}` | no | wiring of the credential health reporter, its store and its manage route (1.14) |

`kernel.secret` (button values, link tokens, install state) is the application's signing key: env-only.

### Serving them from the database

- **Do nothing**: the configuration (and the `%env()%` values in it) serves the settings, exactly as in 1.9.
- **Instance Settings** (`nowo-tech/instance-settings-bundle` installed and enabled):

  ```yaml
  nowo_slack_kit:
      runtime_settings:
          source: instance_settings
  ```

  The `slack_kit` section appears in the settings admin. Every field left empty falls back to the configuration;
  a stored value outside its range is clamped, a malformed locale is ignored with a warning that does not quote it,
  and a store that cannot be read falls back to the configuration (warning with the exception class only). Without
  the bundle the build fails.
- **Your own store**: alias the port to your service (no other override is needed):

  ```yaml
  services:
      Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface: '@App\Slack\DbSlackKitConfigProvider'
  ```

  Return a `SlackKitConfig` (build it with named arguments or `->with(...)` over the configured one); the bundle
  clamps it again. Keep the implementation worker-safe: no memo across requests, or reset it on `kernel.reset`.
