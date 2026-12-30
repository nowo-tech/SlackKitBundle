# Security

How SlackKitBundle protects the Slack integration of a Symfony app, what the host must do, and the risks that remain.
Report vulnerabilities as described in [.github/SECURITY.md](../.github/SECURITY.md).

## Table of contents

- [Audit status](#audit-status)
- [Threat model and controls](#threat-model-and-controls)
- [Ingress: order of checks](#ingress-order-of-checks)
- [Button values (nsk1)](#button-values-nsk1)
- [Account linking](#account-linking)
- [Secrets and logging](#secrets-and-logging)
- [Installation store contract](#installation-store-contract)
- [Several workspaces (1.3, spec 237)](#several-workspaces-13-spec-237)
- [Identities per workspace (1.4, spec 237 T000b)](#identities-per-workspace-14-spec-237-t000b)
- [Channel listing (1.9, spec 275)](#channel-listing-19-spec-275)
- [Runtime settings and env-only controls (1.10)](#runtime-settings-and-env-only-controls-110)
  - [App credentials in the Slack settings section (1.13)](#app-credentials-in-the-slack-settings-section-113)
- [Link unfurling (1.11)](#link-unfurling-111)
- [Residual risks](#residual-risks)
- [Host responsibilities](#host-responsibilities)
- [Testing with fakes only](#testing-with-fakes-only)

## Audit status

The `v1.0.0` tag waits for an **independent REQ-SEC-004 audit** whose scope is the threat table below (contract §15),
recorded as an appendix of `BUNDLES_SECURITY_ANALYSIS.md`. The first audit (appendix FS, at `3a490ab`) rated the
initial import **Medium**; every finding (FS-M1, FS-L1–FS-L4) and the Infos FS-I2–FS-I5, FS-I7–FS-I9, FS-I11 and
FS-I12 are addressed on `fix/sec-004-fs` (see [CHANGELOG.md](CHANGELOG.md)). A delta audit follows before the tag.
Until then the code on `main` is a release candidate.

## Threat model and controls

| Area | Threat | Control |
| --- | --- | --- |
| Forged interaction | An attacker POSTs a fake click to the public endpoint | HMAC v0 over the raw body with the app's signing secret, `hash_equals`, 401 with a fixed body |
| Replay | A captured signed request is sent again within the window, even in parallel | Atomic `symfony/lock` claim of the signature for 2 × `max_skew_seconds` (`ReplayGuard`, keyed on the signature alone); `event_id` claimed for 1 h; only expiring shared lock stores (Redis, Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB) build in production, local and session-scoped (`+advisory`, `zookeeper`) ones fail; window ≤ 300 s on `ClockInterface` |
| Stale request | An old request replayed after the memory TTL | The timestamp window refuses it before the memory matters |
| Forged buttons via a leaked incoming webhook | A message with buttons posted to a channel, clicked by a real user, signed by Slack | `nsk1` values MAC-signed with a key derived from `kernel.secret`, bound to the `action_id`, with expiry and optional workspace; legacy mode time-boxed by `legacy_until` |
| Cross-workspace / cross-app click | A click from another workspace or app that only shares the URL | `team.id` must be the installation's workspace (a missing workspace id refuses every click) and `api_app_id` must match the app id (`apps.*.app_id`, or since 1.13 the Slack settings section; an incomplete stored set refuses) when set; `t` inside signed values |
| Actor impersonation | Typing someone else's Slack id; a suspended account keeps acting | Actor = verified link + active account + same workspace (`ActorResolver`); handlers authorise with the actor's own access |
| Actor spoofing through a host-resolved secret (FS-M1) | A holder of a per-destination signing secret signs a click with the installation's `team.id` and a verified member's `user.id` | Resolver-verified clicks get no actor (`requiresActor` handlers answer 403), legacy unsigned values and link confirmations are refused on them; opt-in `ingress.resolver_actors` only with a `ResolvedSigningSecret` bound to the click's workspace |
| Id squatting | An unverified typed id blocks its owner | Claims expire after `claim_ttl` (24 h), an e-mail-proven claim releases them at once, verified links are never released |
| DM harassment / tier exhaustion | Unlimited confirmation DMs to any member | `confirmation_per_account` and `confirmation_per_target` limiters (3/h each); a refusal sends nothing |
| Linking enumeration | Learning which account holds a Slack id | `IN_USE` names nobody; `claim_per_account` limiter (10/h) |
| Confirmation hijack | Clicking someone else's confirmation, or an old one | Account + value id + clicker + current link id + workspace + claim time `c` + expiry + active account must all match (see [residual risks](#residual-risks) for values without `c`) |
| Open reflector | `url_verification` echoing an unsigned challenge | The challenge is answered only after the signature and replay checks and must match `^[A-Za-z0-9_-]{1,128}$` |
| DoS on ingress | Huge or many bodies | `Content-Length` and a capped read before any parsing (413); cheap header checks first; at most `max_secret_candidates` secrets tried; put a proxy rate limit in front |
| Secret selection by unverified input | The payload picks a secret; the attacker probes | Bounded `UnverifiedPayloadPeek` exposing only host-declared fields matching a regex; candidate cap; identical 401 for every failure |
| SSRF | The client pointed elsewhere | Constant `https://slack.com/api/`; `IncomingWebhookClient` accepts only `https://hooks.slack.com/services/…`; `max_redirects: 0` |
| Token leak | Token or webhook URL in logs, exceptions, profiler, queues, URLs | `SlackSecret` value objects, `Authorization` header only, no secrets in Messenger messages or events; webhooks through a logger-free, untraced HttpClient; `transport_error` keeps only a `RedactedTransportException` (`SecretRedactor`) as `previous` |
| Token at rest | A database dump reveals tokens | Store contract (encryption at rest); the InstanceSettings store encrypts secrets |
| Revoked token | The app keeps using a dead token | `app_uninstalled` / `tokens_revoked` mark the installation revoked; auth errors dispatch `SlackInstallationUnhealthyEvent` |
| mrkdwn injection | `<!channel>` or fake links in user text | `Mrkdwn::escape()` on builder text and on the fallback `text` (and the Notifier subject) by default; `rawText: true` only for `Mrkdwn`-built text; links built only from checked parts |
| Weak button key | A default or short `kernel.secret` lets anyone forge `nsk1` values | HKDF key; a `kernel.secret` under 32 bytes or a known placeholder logs `reason: weak_kernel_secret` |
| CSRF | Account link POSTs, *Test connection* | FormKit CSRF tokens on every state-changing POST (REQ-SEC-005); the ingress is CSRF-free because it is signed |
| Admin UI authorisation | Low-privilege access to the settings | InstanceSettings access checker on the section and *Test connection* (deny by default) |
| Worker state | Token, installation or actor reused across requests | Stateless services; the reply buffer is reset on `kernel.reset`; Igor audit (REQ-CS-008) |
| Personal data | Slack ids and e-mails sent to Slack | No bundle tables for people; e-mail lookup is opt-in; the host discloses it and handles export / erasure |

## Ingress: order of checks

1. Content type (`application/x-www-form-urlencoded` for interactions, `application/json` for events), else 415.
2. `Content-Length` and a capped read of the body (`ingress.max_body_bytes`), else 413. Nothing is parsed before.
3. `X-Slack-Request-Timestamp` (digits) and `X-Slack-Signature` (`v0=` + 64 hex), and the timestamp window, else 401.
4. The app's signing secret; for the default interactions route, then the host resolver candidates.
5. `v0=` HMAC-SHA256(secret, `v0:<ts>:<raw body>`) with `hash_equals`, else 401.
6. Replay: an atomic `symfony/lock` claim of the signature (`acquire(false)` on a never-released, expiring key),
   else 401 with the same body.
7. JSON decode (depth 32), else 400.
8. Workspace and app id, else 403. Skipped for resolver-verified clicks, which therefore get **no actor** (unless
   `ingress.resolver_actors` and a workspace-bound `ResolvedSigningSecret` matching the click's `team.id`). Legacy
   unsigned values and link confirmations are **always** refused on resolver-verified clicks, with or without the
   opt-in: the opt-in only restores the actor. Legacy unsigned values are refused on own-app clicks too (1.3, audit
   PZ-M2), whatever `installations.own_app_actors` says, and so are link confirmations (PZ-L8).
9. Routing; button value verification (§ below), else 403.

Events API: the `event_id` is claimed after the workspace check; when handling fails the claim is released and the
endpoint answers 500, so Slack's retry (same `event_id`) is handled. Delivery is therefore **at-least-once**: a
handler that applied side effects and then failed runs them again on the retry, and a slow handler that fails after
Slack's retry was already answered 200 loses the event (Slack does not retry again). Keep event handlers idempotent
and prefer `ingress.async: true`.

Logs carry the route, the app name and a reason code (`headers`, `signature`, `replay`, `team`, `app_id`), never a
body, header or signature.

## Button values (nsk1)

- Key: HKDF-SHA256(`kernel.secret`, salt empty, info `nowo_slack_kit.button.v1`, 32 bytes), held in a `SlackSecret`.
  A `kernel.secret` under 32 bytes or a known placeholder logs a warning (`reason: weak_kernel_secret`). Rotating `kernel.secret` invalidates posted buttons unless the old value is listed in
  `interactions.previous_secrets` (verify-only, `%env()%` only).
- MAC: first 16 bytes (128 bits) of HMAC-SHA256 over `nsk1\n<action_id>\n<payload_b64>`, compared with `hash_equals`
  on bytes; all keys are tried without an early exit. Forgery is only possible online, one Slack-signed click at a
  time, with a 2⁻¹²⁸ chance per try.
- Check order: pattern → MAC → payload schema (unknown keys refused) → `exp` → `t`. Every failure gives the same 403
  and ephemeral, logged with a reason code only.
- Values are visible to everyone in the channel: they are integrity-protected, not confidential.
- `static_select` options (1.9) use the same format and checks: the router reads `selected_option.value`, verifies it
  against the select's `action_id` and the click's workspace, and dispatches it to the same handler as a button. An
  unsigned option value is always refused (never resolved by the legacy policy), and `Blocks::option()` refuses to
  build one. The 150-character cap of option values limits the signed data, not the MAC (still 128 bits).
- **Replay across messages (accepted by design):** an option (or button) value is not bound to one message. Within
  its TTL it can be replayed on another message carrying the same `action_id` in the same workspace, by a member who
  can click there. Handlers must therefore take the target (the issue) from the clicked message and look it up by
  (workspace, channel, ts) within the tenant bound to the installation, never by `ts` alone, and check the actor's
  permission on that target.

## Account linking

- A typed id or an e-mail match is only a claim. Verification needs a click on the signed confirmation button by the
  claimed member.
- The confirmation is bound to the claim by `c` (claim time): a re-claim, an unlink and re-claim, or a squat release
  makes every older button useless. Confirming twice is a no-op. No nonce store is needed.
- Limiters: claim 10/h per account, e-mail lookup 5/h per account, confirmation 3/h per account and 3/h per target
  Slack id. A refusal sends nothing.
- Results never reveal the account that holds an id.
- Unsigned legacy confirmations are never accepted: mapping a legacy action to `nowo_slack_kit.link.confirm` fails
  the build. Resolver-verified clicks never confirm a link.

## Secrets and logging

- `SlackSecret` (bot token, signing secret, webhook URL, derived keys): `#[SensitiveParameter]` constructors,
  `reveal()` is the only accessor; `__toString()` and `__debugInfo()` give `[redacted]` (VarDumper and the profiler
  use it); `serialize()`, `json_encode()` and `var_export()` throw. Format checks name the kind of secret, never the
  value. Bot tokens must be `xoxb-`; user (`xoxp-`), app-level (`xapp-`) and refresh tokens are refused.
- Allowed log context: `app`, `team_id`, `installation`, `method`, `error`, `status`, `retry_after`, `action_id`,
  `reason`, `account_id`. Never tokens, secrets, signatures, raw bodies, payload JSON, message text, e-mails or webhook
  URLs.
- `SecretRedactor::redact()` / `redactArray()` scrub `xox?-…`, `xoxe…`, `xapp-…`, `Bearer …`,
  `hooks.slack.com/…` paths and `client_secret=` / `signing_secret=` / `token=` / `code=` / `state=` values. Both
  clients use it for the `previous` of `transport_error` (`RedactedTransportException`: the HttpClient exception's
  class and redacted message, no further chain), so an incoming-webhook URL or a token in a vendor message never
  reaches logs, the Messenger failure transport or error pages.
- Incoming-webhook posts, `response_url` replies and the OAuth exchange use their own HttpClient
  (`nowo_slack_kit.webhook_http_client`, `HttpClient::create()`): no logger (Symfony's `http_client` logger would
  write `Request: "POST <webhook URL>"`) and not traced by the profiler. The `http_client` option (1.12) never
  replaces it; it only selects the client of the Web API calls (bot token in the `Authorization` header). A host
  that counts webhook calls decorates `nowo_slack_kit.webhook_http_client` and records the host, never the URL path.
- The client of the Web API calls (`http_client`, default the framework one) cannot loosen the per-call options
  (constant URL, no redirects, timeouts, TLS verification, response cap), but its default headers, credentials and
  proxy do reach `slack.com`; it must not log the `Authorization` header or bodies, nor use `retry_failed`.
- **Dev profiler:** the HttpClient panel and its "copy as cURL" export show the raw `Authorization: Bearer xoxb-…`
  header of Web API calls. That is dev-only tooling; never enable the profiler (or `framework.http_client` tracing)
  in production. Webhook calls are not traced.
- Exception messages are `Slack API error: <code>`; transport exceptions are kept as `previous` and never carry the
  token (it lives only in a request header).
- If you log HTTP traffic (for example with HttpLogBundle), mask the `Authorization` and `X-Slack-Signature` headers.

## Installation store contract

The contract is shipped as an abstract PHPUnit test case, `Nowo\SlackKitBundle\Test\SlackInstallationStoreContractTestCase`
(see [USAGE.md](USAGE.md#testing-your-installation-store)). Host stores (`SlackInstallationStoreInterface`) must:

1. encrypt tokens and secrets at rest with an AEAD and a key that is not stored with the database; never write
   plaintext to a column, cache, log, queue or dump;
2. return `SlackSecret` objects, never strings;
3. scope reads: a key returns only its own installation (no "first match");
4. make `markRevoked()` idempotent;
5. clear the verification when a link's Slack id changes (identity store).

`InstanceSettingsInstallationStore` relies on InstanceSettings' encrypted secrets; `markRevoked()` clears the stored
bot token.

**A host store with the settings section (1.8, `credentials.settings_section: true`).** The default installation is
read through `SlackSettingsSectionInstallation` from the InstanceSettings `slack` section: the bot token and signing
secret stay encrypted by InstanceSettings, are write-only in the admin form and come back as `SlackSecret` objects;
nothing is memoised between calls (FrankenPHP worker mode with kernel reset off). The section page and *Test
connection* go through the InstanceSettings access checker (deny by default) and *Test connection* is POST-only with a
CSRF token and a per-user rate limit; its flash shows the workspace and bot names and ids, never a token.
Deliberate exception to the contract's "a revoked installation is never usable" guarantee (`markRevoked()` stays
idempotent): for the default installation `markRevoked()` **refuses** to clear the section (an uninstall must not
silently wipe what an administrator entered), so that installation is never marked revoked. It logs a warning without
secrets, the revocation event is dispatched again on every uninstall / revocation callback, and the section, with the
ingress workspace check, stays until an administrator removes the bot token explicitly. The token Slack revoked is dead
at Slack, so calls fail with `token_revoked` / `invalid_auth` (`SlackInstallationUnhealthyEvent`) rather than act.
The section claims a workspace only while it holds a bot token, and "Add to Slack" never shadows it
(`default_installation`). The contract test case therefore runs against the host's own storage, not the section.

## Several workspaces (1.3, spec 237)

| Threat | Control |
| --- | --- |
| An event or click of workspace A acts as, reads for or answers with workspace B | The ingress resolves the installation of the payload's own workspace (and enterprise); the API client refuses a store answer for another workspace (`SlackInstallationKey::admits()`); `nsk1` values carry their workspace (`t`); the actor comes only from a verified link of the click's workspace; replies use the click's installation and token |
| Per-team state left in a FrankenPHP worker | No per-request or per-team state in services: the reply queue is flushed at `kernel.terminate` and reset; in-memory stores reset at every boundary; the install state lives in the session. Worker test: one kernel, no resetter, two workspaces alternating |
| Anonymous clicks | Handlers need an actor unless registered with `requiresActor: false`; without a link of the click's workspace every other handler is refused (403, ephemeral) |
| Forged or replayed install callback (login CSRF, code injection) | POST + CSRF to start; host authoriser at start and on return; state = random nonce + HMAC (key derived from `kernel.secret`), record in the session with an account hash, 10-minute TTL, removed on first use and claimed with a lock (single use across processes); same account required |
| Grant for another app, org-wide install, rotating token, missing scope | Refused before anything is saved (`app_mismatch`, `enterprise_install`, `token_rotation_unsupported`, `missing_scope`, `invalid_grant`); a user token in the answer is never kept |
| Own-app secret speaks for another workspace | The own-app secret is chosen by the unverified workspace id only and verifies the whole body; the verified payload must then name that same workspace and carry the installation's `api_app_id` (required: an own-app installation without `appId` is never tried) |
| Own-app secret holder acts as any linked member of the workspace (audit PZ-M1) | The secret is pasted by a tenant admin, so its holder can sign any `user.id`. Own-app clicks resolve **no actor** unless `installations.own_app_actors: true` (off by default, like `ingress.resolver_actors`, FS-M1); `SlackInteraction::$verifiedByOwnApp` and `SlackInteractionReceivedEvent::$verifiedByOwnApp` tell handlers and listeners; with the switch on, `installations.actor_filter` sees the installation key and the trust source and should limit actors to accounts of the scopes bound to that installation |
| Own-app holder forges legacy values or user events (PZ-M2, PZ-L7) | Legacy unsigned button values are never accepted on own-app clicks (the holder would choose the action and its data); Events API callbacks signed by an own-app secret carry `SlackEventReceivedEvent::$verifiedByOwnApp`. `own_app_actors: true` fails the build without an `actor_filter` (PZ-L6). **Listeners must never build an actor from a raw payload or `event.user`**: the only actor is `SlackInteraction::$actor`, resolved by the bundle under these rules |
| "Add to Slack" replaces another tenant's own app (PZ-L2) | Both kinds share one key per workspace; the install refuses a workspace with an active own-app installation (`own_app_installed`) |
| Uninstall / revocation | `app_uninstalled` and `tokens_revoked` (naming the installation's bot) revoke once; later requests from that workspace get 403; the event lists the bindings to disable |
| Secrets in logs | OAuth code, state, client secret, bot / refresh tokens and `response_url` never reach the bundle's log lines or exception messages; the OAuth and response-URL clients use the logger-free HttpClient |

The bundle stores nothing itself: the multi-installation and binding stores are the host's, under the
[installation store contract](#installation-store-contract) (encrypt the bot token, refresh token and own-app signing
secret at rest; compare workspace ids and scope ids exactly).

## Identities per workspace (1.4, spec 237 T000b)

| Threat | Control |
| --- | --- |
| A forwarded link is confirmed by someone else | The member's e-mail (Slack `users.info` through that installation) must be a **verified** e-mail of the confirming account (host port); an installation's `allowUnverifiedLinkConfirm` is off by default; the member gets a DM naming the account with an *Unlink* link |
| Forged member id in the offer | Links are offered only for clicks signed by Slack through a configured app; never for resolver-verified or own-app clicks or legacy values; own-app clicks never confirm the 1.2 link either |
| Token forgery, replay, staleness | HMAC-SHA256 with its own HKDF key from `kernel.secret`; at most 10 minutes; claimed once with a lock (never released) before anything else; the page does not consume it, the POST needs CSRF and the session |
| Identity takeover | A verified identity of another account is never taken; an unverified claim yields only to an e-mail-proven link (`SlackLinkReleasedEvent`); one identity per account and workspace |
| Concurrent confirmations (audit R2-M1) | Every read and the write of a confirmation run under two locks, (workspace, member) then (account, workspace), and re-read inside them; a concurrent confirmation answers `Unavailable` (try again). The store contract makes `saveLink()` **refuse** (`SlackIdentityConflictException`) a pair held by another account, never replace it, which also covers writers outside these locks; the conflict answers `InUse`. The 1.2 typed-claim, e-mail lookup and confirm flows take the same (workspace, member) lock and answer `InUse` / *Confirmation refused* on a conflict, never a 500 (R2-D1). Locks live `api.max_duration` + 10 s, longer than the one Slack call inside them; the DM is sent after they are released |
| Burned tokens (R2-L2) | The token is claimed inside the locks after every check passed: a mismatch, a rate limit or a transient Slack error does not spend it |
| Look-alike e-mails (R2-L1) | Only printable-ASCII addresses are compared, lower-cased with ASCII rules; Unicode look-alikes and invisible characters answer `EmailUnavailable` |
| Unconfirmed Slack e-mails (R2-L4) | A member whose `users.info` says `is_email_confirmed: false` is refused (`EmailUnconfirmed`) |
| Account label in the DM (R2-L3) | A label with `@`, `://` or control characters becomes a neutral "your account"; at most 80 characters; the DM body is `plain_text` (no mrkdwn, mentions or links) and the notification text carries no label |
| Drained limits (R2-I1) | Only confirmations count against the per-account limit; the page does not |
| Actor from another workspace | The actor is the verified link of the click's workspace; a click whose workspace is not the installation's gets none; disabled accounts act as not linked |
| Personal data in logs | No e-mail, token or secret in the bundle's log lines (ids and codes only); `SlackUserProfile::$email` is never logged |
| Worker state | Stateless services; single use in the lock store; tested with alternating accounts in one kernel without the resetter |

## Channel listing (1.9, spec 275)

`SlackChannelDirectoryInterface::postableChannels()` calls `conversations.list` with the bot token of the
installation. **Required bot scopes: `channels:read` (public channels) and `groups:read` (private channels the bot is
in).** Both are in the default `installations.oauth.scopes` since 1.3, so installs made through "Add to Slack" with the
defaults already have them. A token pasted by hand (settings section) or an install with a custom `scopes` list may
lack them: Slack answers `missing_scope` (`SlackScopeException`, `neededScope`) and the workspace admin must add the
scopes to the Slack app and re-authorise it (reinstall) to get a token with them.

| Threat | Control |
| --- | --- |
| Tenant A lists (or later posts to) channels of a workspace bound only to tenant B | The scope must hold a binding to the workspace (`bindingsFor()`, scope and workspace compared exactly, look-alike scopes refused); otherwise `not_bound` before any Slack call. Only the bound installation's token is used; the client still refuses a store answer for another workspace |
| One tenant reads another's cached list | Cache key = hash of (scope, workspace); entries are plain arrays validated on read (malformed or future entries are ignored) |
| Token in logs, exceptions or the cache | The token is only sent in the `Authorization` header; log lines carry the installation key, method, error code and counts; the cache holds ids, names and flags only |
| Request or tenant state in a worker | The directory is a readonly service without memo; the list lives in the shared pool, keyed per tenant |
| Retry storm on a picker | A 429 is remembered per (installation, method) until `Retry-After`; a list interrupted by an error is never cached. **Host:** rate-limit `refresh: true` per scope — each refresh costs up to `channels.max_pages` calls of the workspace's Tier-2 budget, shared by every scope bound to it |
| Very large workspace | A list cut at `channels.max_pages` is returned and cached as it is, with a warning log; raise the cap if it appears |
| A tenant lists another workspace through the low-level reader | `SlackChannelListerInterface` (always registered) does **no** scope or binding check and lists whatever workspace its key names. Multi-tenant hosts MUST use `SlackChannelDirectoryInterface` and never pass a tenant-chosen key to the lister |

The list tells which channels exist; a host still decides who may see it (render it only to users allowed to manage
the tenant's alerts) and re-checks a picked channel against the list on save.

## Runtime settings and env-only controls (1.10)

REQ-RUNTIME-004: `SlackKitConfigProviderInterface` may serve eight settings from the database (`default_locale`,
`api.timeout`, `api.max_duration`, `api.max_response_bytes`, `rate_limit.max_retry_after`, `rate_limit.max_attempts`,
`channels.cache_ttl`, `channels.max_pages`). None of them is a secret, a security control or an outbound endpoint: the
Slack hosts stay fixed (`https://slack.com/api/`, `hooks.slack.com` for webhooks and response URLs, no redirects), so
an admin who edits settings cannot send a token or user data elsewhere. `SlackKitConfig` clamps every value to the
configuration ranges and drops a malformed locale; the Instance Settings provider reads only these keys, logs no
stored value, and falls back to the configuration when the store fails.

An admin of the `slack_kit` section can change latency and load only within those fixed ranges (for example a
Slack call of at most 30 s, at most 50 channel pages per list, at most 20 Messenger deliveries): the ranges are part
of the code, not of the database, so the worst case is bounded.

Env-only (read when the container is built, never from the database), and why:

- **Signature and replay checks of unauthenticated requests**: `ingress.max_skew_seconds`, `max_secret_candidates`,
  `max_body_bytes` (read before the signature is verified), `resolver_actors`, `installations.own_app_actors`.
- **Lifetimes of signed values and tokens**: `interactions.value_ttl`, `linking.claim_ttl`, `confirmation_ttl`,
  `from_click.ttl`, `installations.oauth.state_ttl`; a longer window from the database would widen replay.
- **The unsigned legacy window**: `interactions.legacy_value_key`, `legacy_action_map`, `legacy_until`.
- **Brute-force limiters**: `linking.*_per_account` / `per_target`, `from_click.rate_limit`, `test_connection.rate_limit`
  (built into rate limiter services when the container is built).
- **Privacy and transport switches**: `linking.email_lookup`, `linking.from_click.allow_http`, OAuth scopes.
- **System signing keys**: `kernel.secret` and `interactions.previous_secrets`.
- **Wiring**: stores, resolvers, routes, prefixes, cache pools, lock factory, `runtime_settings.source`.

Slack credentials: the signing secret and bot token keep their existing encrypted path (the installation store,
`slack` Instance Settings section). `apps.<name>.client_secret` stayed an `%env()%` value in 1.10–1.12.

### App credentials in the Slack settings section (1.13)

Owner decision (via the host application, 2026-12-27): the default app's `app_id`, `client_id` and `client_secret` may be
stored in the Slack settings section, with the configuration as a fallback **as a unit**
([CONFIGURATION](CONFIGURATION.md#app-credentials-in-the-slack-settings-section-113)). Controls:

- **Who can change them**: whoever may save the Slack settings section, the same people who already set the bot token
  and the signing secret (Instance Settings access checker). `app_id` was env-only in 1.10–1.12; it is now as
  sensitive as the signing secret next to it, which that admin already controls.
- **Write-only secret**: `client_secret` is an encrypted Instance Settings secret, rendered empty ("leave blank to
  keep"), **never revealable** (no reveal action), never returned by `getSection()`, and audited by
  `SettingsChangedEvent` as `{changed: true}` only (no value, hash or length). `app_id` and `client_id` are public
  identifiers of the Slack app and are audited as `{from, to}`. The source notice of the section never quotes a
  value.
- **Never mixed**: any stored value means all three come from the section; an incomplete or malformed stored set is
  "not configured" (no "Add to Slack", `isOAuthReady()` false). The ingress `api_app_id` check then **fails closed**
  (403, reason `app_credentials`) for installations that record no app id, instead of being skipped or using the
  configured app id. A section that cannot be read is also "not configured" (no fallback to the environment, whose
  values may belong to another app); the warning carries the exception class only.
- **Saved together (1.13.1)**: a save that would leave one or two of the three stored is refused and stores nothing
  (Instance Settings save filter, for the form, the API and import), so the fail-closed state above is not reached by
  an ordinary save. Sets stored before 1.13.1, a value written around Instance Settings, or two concurrent saves can
  still leave a partial set: the read side stays fail-closed for them. The check reads only whether a client secret is
  stored, never its value, and its error names fields only.
- **Validated on read**: the stored `app_id` (`^A[A-Z0-9]{2,30}$`), `client_id` (`<digits>.<digits>`) and
  `client_secret` (16-128 letters or digits) are checked again on every read, so a value written around the form
  cannot reach the OAuth URL or the exchange.
- **Server-side secret**: `SlackAppConfigProviderInterface::clientSecret()` returns a `SlackSecret` (redacted in
  dumps; `json_encode()` and serialisation throw). Since 1.13.1 the provider also keeps the configured (`%env()%`)
  client secret as a `SlackSecret`, so a dump of the provider itself does not show it. Hosts send `reveal()` to `oauth.v2.access` only, through a client
  that does not log request bodies or headers; **never log it, render it or return it in a response**.
- **Worker mode**: the provider is stateless (`readonly`, Igor-clean) and reads the section on every call; the
  configured `%env()%` values are resolved when the service is created, never compiled into the container.

## Link unfurling (1.11)

`link_shared` → `chat.unfurl` (opt-in, `ingress.link_unfurl_resolver`). Controls:

- **Same ingress as every Events API callback**: content type, body cap, signature with the 5-minute window
  (constant-time compare over the raw body), signature replay memory, `event_id` de-duplication for an hour on the
  `replay_lock_factory` store (shared across servers and worker restarts on Redis / DBAL; no static state), workspace
  and app checks. Unverified, stale, replayed or unknown-workspace requests never reach the resolver.
- **The host decides who sees what.** The resolver gets the verified workspace and poster ids and returns cards only
  for the URLs that member may read. The poster can belong to **another workspace** (Slack Connect channels,
  Enterprise Grid), so resolvers must resolve the `(teamId, slackUserId)` pair, never the member id alone, or an
  external member whose id matches a link of another workspace would be treated as that account; no card means no Slack call, so a restricted page does not even reveal that it
  exists. Cards for URLs that were not in the event are ignored.
- **Token isolation.** `chat.unfurl` is sent with the bot token of the event's own installation only (the same
  per-workspace lookup as every other call); a store answer for another workspace is refused.
- **Injection.** Card text is escaped for Slack (`&`, `<`, `>`) when sent, so a page title such as `<!channel>` or
  `<https://evil.example|Sign in>` shows as text and cannot notify, mention or link. Every field is length-limited and
  stripped of control characters and invalid UTF-8; the title link and the thumbnail must be absolute `https:` URLs.
- **Failures never fail the event.** Any exception of the unfurl step (resolver, Slack, cache, installation store) is
  caught, logged with its class and a reason code, and the unfurl dropped; the event, whose listeners already ran, is
  answered 200 and not retried.
- **Invisible characters.** Card fields also lose Unicode format characters (bidi overrides and isolates, zero-width
  characters, byte order mark), so a title cannot hide or reorder text.
- **Bounded work per event.** At most 10 distinct, well-formed `http(s)` URLs of at most 3000 characters reach the
  resolver; `chat.unfurl` is capped at 2 seconds.
- **Rate limits and errors.** A `429` is remembered per workspace with its `Retry-After` (capped by
  `rate_limit.max_retry_after`) and never slept on; the unfurl is dropped. Logs carry the installation key, a reason
  code and a card count; never a URL, a token, the signing secret or a card's text.

Residual: an unfurl is shown to everyone who can see the Slack message, not only to the poster, including members of
**external organisations** in a Slack Connect channel. The read check is made for the poster, so a member who may read
a page and pastes its link into a channel shows its title and excerpt to that whole channel, exactly as if they had
copied the text. Resolvers that care should unfurl only content that is
public inside the workspace, or limit the excerpt.

## Residual risks

- **Replay memory needs an expiring shared lock store.** Outside debug and test only an allowlist builds (Redis,
  Memcached, PDO, Doctrine DBAL, MongoDB, DynamoDB; `CombinedStore` members checked recursively). Local stores
  (`flock`, `semaphore`, `in-memory`, `null`), session-scoped ones whose locks ignore the TTL (`pgsql+advisory:`,
  `postgres(ql)+advisory://` advisory locks, `zookeeper://` ephemeral nodes) and unknown stores fail the build; a
  store DSN from an environment variable is checked at runtime by the same allowlist (ingress requests fail with
  500). A custom `replay_lock_factory` whose store the bundle cannot see at all is trusted as configured. Handlers
  must be idempotent anyway. Debug and test builds skip the allowlist; there a `flock` or `semaphore` store remembers
  nothing (each claim is released when it returns), so replays are **not** refused; tests that exercise replay
  protection need `in-memory` ([CONFIGURATION.md](CONFIGURATION.md#replay-lock-store-in-tests)).
- **Two replay memories during an adoption.** A host that already remembered signatures in its own store does not
  share that memory with the bundle, so a request captured in the minutes before the deploy could be replayed once
  after it. Accepted because handlers are idempotent.
- **The OAuth callback URL carries the code and the state.** Symfony's router logs the request URI at `info`; the
  code is single-use and exchanged at once and the state is single-use, but keep `info` request logs out of shared
  sinks or filter the query string of `{ui.prefix}/install/callback`.
- **Token rotation is not supported in 1.3.** Rotating grants are refused; refresh tokens and expiries can be stored
  and an expired token is not sent (`token_expired`), but the bundle does not refresh tokens.
- **A refused grant leaves the app installed in Slack.** The token is not saved, but the workspace admin approved the
  install in Slack; it stays there until they remove the app.
- **An own-app installation costs one store lookup per request whose app signature fails** (by the unverified
  workspace id), unauthenticated. One HMAC runs whether or not an own-app secret exists, but the host store's own
  timing (row found, secret decrypted) can still tell an attacker which workspace ids have an own-app installation
  (audit PZ-L4). Keep the ingress behind a proxy rate limit; a store may cache negative lookups.
- **Spent-button removal is cosmetic (PZ-L3).** Concurrent clicks can bring a spent button back and a failed update
  leaves it; handlers must re-check the item's state on every click.
- **`SlackInteractionReceivedEvent::$payload` is the raw payload (PZ-I5).** It still holds `response_url` (and
  `response_urls`) in clear; listeners must not log it as is. Handlers get the URL as a redacted `SlackSecret`.
- **The e-mail match trusts Slack's profile e-mail and the host's verification.** A workspace admin can change a
  member's profile e-mail in Slack; with an e-mail the account owns and verified that is still the account owner's
  address. Installations that opt in to `allowUnverifiedLinkConfirm` drop this check.
- **The Slack-side e-mail is controlled by the workspace's admins (R2-L4).** In a workspace whose admins (or IdP /
  SCIM) set member e-mails, an admin can give their own member a victim's address; a victim persuaded to open that
  member's link and press *Confirm* links their account to it in that workspace. Mitigations: the explicit *Confirm*
  page names the workspace and the member, Slack's `is_email_confirmed: false` is refused, the DM goes to the member
  only, and an actor filter can restrict actors to accounts of the scopes bound to the installation.
- **The link token is in the URL path (R2-I2):** router and access logs, browser history. Useless without the e-mail
  match; with `allowUnverifiedLinkConfirm` a finder could link the member to their own account within 10 minutes.
- **The link is a bearer token for 10 minutes.** Whoever gets it (forwarded, shoulder-surfed) and signs in with an
  account whose verified e-mail matches can confirm it; only the member's own address matches by default.
- **Slack user ids are not secret.** The limiters, not secrecy, protect linking.
- **Legacy unsigned values** are accepted while `interactions.legacy_until` is in the future (actor and ingress
  checks still apply; never on resolver-verified or own-app clicks). `legacy_until` must be a strict UTC instant
  (`2026-12-05T00:00:00Z`): relative strings fail the build, and an environment value in another form turns legacy
  off. Set it to a fixed instant and let it pass.
- **Forged legacy buttons during the window (FS-I3).** While `legacy_until` is in the future, anyone who holds a
  **main-app** incoming-webhook URL can post unsigned legacy buttons that a real, verified member may then click; the
  click runs with that member's actor. This is the forged-buttons threat of the threat table, time-boxed by design:
  keep the window short and keep webhook URLs secret.
- **Resolver actors are an explicit trust decision.** With `ingress.resolver_actors: true`, every holder of a
  workspace-bound destination secret can sign clicks as any member of that workspace. Off by default. The binding is
  only as good as its source: the bound team must be **host-verified** (`auth.test` with the destination's own bot
  token, OAuth, or an operator) and never a value typed or chosen by whoever holds or pasted the destination secret,
  otherwise that person picks the workspace and the actor spoofing of FS-M1 returns.
- **Link confirmations without `c` (interim decision, aligned with the host application 1.122.1).** the host application has no nonce
  store, so its 1.122.1 confirmation buttons carry `{acc, uid}` without a nonce `n` and without `c`. The bundle
  accepts such signed values only while `legacy_until` is set and in the future. During that window a `c`-less value
  is **not bound to one claim**: until its `exp` (`confirmation_ttl`, 24 h), a button from an earlier claim of the
  **same** Slack id by the **same** account — for example one sent before an unlink and re-claim — still verifies
  the current link. The exposure is narrow: the clicker must be the Slack member in the value, who must also be the
  link's current Slack id in the same workspace, the account must be active, and a second confirm is a no-op, so the
  worst case is that the rightful member confirms with an older button. Request-level replay of the click is refused
  by `ReplayGuard`; value replay is bounded by `exp` and by `legacy_until`. New confirmations always carry `c`.
- **Signed values are bearer data for the clicker's workspace.** A valid value can be clicked many times until `exp`
  by anyone who can see the message; handlers must re-check the actor's access and be idempotent.

## Host responsibilities

- Put the ingress paths under a firewall with `security: false` and a proxy rate limit.
- Point `ingress.replay_lock_factory` at a dedicated `framework.lock` resource (for example `lock.slack_kit.factory`
  with `%env(SLACK_KIT_LOCK_DSN)%`) on an expiring shared store: Redis, or a DBAL / PDO DSN without `+advisory`.
- Use a random `kernel.secret` of at least 32 bytes; never enable the profiler in production.
- Extend `SlackInstallationStoreContractTestCase` in your test suite when you write your own installation store.
- Keep `team_id` set (the settings notice warns when it is missing; clicks are refused without it).
- Authorise every handler with the actor's own access; keep handlers idempotent (Events API delivery is
  at-least-once).
- Keep incoming-webhook URLs and per-destination signing secrets encrypted.
- Never log, render or return `SlackAppConfigProviderInterface::clientSecret()` (1.13); use it only for the
  `oauth.v2.access` exchange of your own OAuth flows.
- With link unfurling, check the poster's read access in `SlackLinkUnfurlResolverInterface` for every URL and keep it
  fast (or use `ingress.async: true`).
- Disclose what goes to Slack (DMs, e-mail lookup, link previews) in the privacy notice; export and erase the Slack columns of your
  accounts with the rest of the personal data.

## Testing with fakes only

No test, fixture, demo, screenshot or document uses a real Slack workspace, app, token, signing secret, user id or
e-mail. Fixture values are obviously fake and do not match secret-scanner shapes: bot token
`xoxb-test-not-a-real-token`, signing secret `testsigningsecretnotreal00000000`, team `T00000000`, users `U00000001`…,
channels `C00000001` / `D00000001`, app `A00000000`, e-mails `@example.test`. Documentation examples use placeholders
such as `xoxb-PLACEHOLDER`. Recorded Slack responses are hand-written from Slack's public documentation; signatures
are computed at test time. No test reaches the network (`MockHttpClient`); the demo answers the Web API with an
in-app fake Slack. `FixturesContainNoRealSecretsTest` scans `src/`, `tests/`, `docs/`, `demo/` and the README for real
token shapes (`xox[abpre]-<digits>-`, `xapp-`, real-looking incoming-webhook URLs, 32-hex values next to "signing")
and fails the build. Real secrets come only from the owner and never enter the repository.
