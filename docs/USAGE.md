# Usage

## Table of contents

- [Installations and the Web API client](#installations-and-the-web-api-client)
  - [Errors and rate limits](#errors-and-rate-limits)
  - [Incoming webhooks](#incoming-webhooks)
  - [Threads and message `ts`](#threads-and-message-ts)
  - [Channel picker of a bound workspace (1.9)](#channel-picker-of-a-bound-workspace-19)
- [Building messages (Block Kit and mrkdwn)](#building-messages-block-kit-and-mrkdwn)
- [Signed button values (nsk1)](#signed-button-values-nsk1)
  - [Select menus (1.9)](#select-menus-19)
- [Handling clicks](#handling-clicks)
  - [The actor](#the-actor)
  - [Replies](#replies)
  - [Per-destination signing secrets](#per-destination-signing-secrets)
- [Events API](#events-api)
  - [Link unfurling (1.11)](#link-unfurling-111)
- [Account linking](#account-linking)
  - [Identity store](#identity-store)
  - [Account resolver](#account-resolver)
  - [The account card and its routes](#the-account-card-and-its-routes)
  - [Linker API](#linker-api)
- [Identities per workspace and linking from a click (1.4)](#identities-per-workspace-and-linking-from-a-click-14)
- [Settings section and Test connection](#settings-section-and-test-connection)
  - [A host store with the settings section (1.8)](#a-host-store-with-the-settings-section-18)
  - [Your own fields on the Slack settings page (InstanceSettings 1.28)](#your-own-fields-on-the-slack-settings-page-instancesettings-128)
- [Installation stores](#installation-stores)
  - [Testing your installation store](#testing-your-installation-store)
- [Several workspaces (1.3)](#several-workspaces-13)
  - [Standard Symfony host](#standard-symfony-host)
  - [DDD / hexagonal host](#ddd--hexagonal-host)
  - ["Add to Slack"](#add-to-slack)
  - [Own apps](#own-apps)
  - [Uninstall and token revocation](#uninstall-and-token-revocation)
- [Updating the clicked message (1.3)](#updating-the-clicked-message-13)
- [Notifier transport](#notifier-transport)
- [Credential health (1.14)](#credential-health-114)
- [Events reference](#events-reference)
- [Twig functions](#twig-functions)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)

## Installations and the Web API client

Every call names an **installation** (`SlackInstallationKey`: app name, optional workspace). A host with one Slack app
in one workspace uses `SlackInstallationKey::default()`. The client asks the installation store for the bot token at
call time and keeps it only for that request.

```php
use Nowo\SlackKitBundle\Api\SlackApiClientInterface;
use Nowo\SlackKitBundle\Api\SlackMessage;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Id\SlackUserId;

$key     = SlackInstallationKey::default();
$channel = $slack->openDirectMessage($key, SlackUserId::fromString('U00000001'));    // conversations.open
$posted  = $slack->postMessage($key, $channel, SlackMessage::plain('Hello'));        // chat.postMessage
$slack->updateMessage($key, $posted, SlackMessage::plain('Hello again'));            // chat.update
$slack->deleteMessage($key, $posted);                                                // chat.delete
$slack->postEphemeral($key, $channel, SlackUserId::fromString('U00000001'), SlackMessage::plain('Only you'));
$user    = $slack->lookupUserByEmail($key, 'someone@example.test');                  // ?SlackUserId
$auth    = $slack->authTest($key);                                                   // team, teamId, user, userId, botId
```

- `SlackMessage($text, $blocks = [], $unfurlLinks = false, $unfurlMedia = false, $threadTs = null, $rawText = false)`:
  the fallback `text` is required (Slack accessibility rule; empty text throws); unfurling is off by default. The
  fallback text is **mrkdwn-escaped** (`&`, `<`, `>`) when sent and then capped at 4 000 characters **after**
  escaping, never leaving a cut entity behind, so user data such as an issue
  title `<!channel>` cannot ping a channel or disguise a link in the notification. Pass `rawText: true` only for text
  built with `Mrkdwn::escape()` / `Mrkdwn::link()` / `Mrkdwn::mention()`.
- `SlackUserId`, `SlackTeamId`, `SlackChannelId` are validated value objects (`fromString()` throws, `tryFrom()`
  returns `null`), so a malformed id never reaches Slack.
- `lookupUserByEmail()` throws `EmailLookupDisabledException` unless the installation allows it (setting
  `allow_email_lookup`, scope `users:read.email`).

### Errors and rate limits

| Outcome | Exception |
| --- | --- |
| Transport error or timeout | `SlackApiException('transport_error')`; its `previous` is a `RedactedTransportException` (class and `SecretRedactor`-redacted message of the HttpClient failure, no further chain) |
| Response over `api.max_response_bytes` | `SlackApiException('response_too_large')` |
| Body not a JSON object | `SlackApiException('invalid_response')` |
| `ok: false` | `SlackApiException(<error>)` (`unknown_error` when the code does not match `^[a-z0-9_]{1,64}$`) |
| `not_authed`, `invalid_auth`, `account_inactive`, `token_revoked`, `token_expired` | `SlackAuthException`; dispatches `SlackInstallationUnhealthyEvent` at most every 10 min per installation |
| `missing_scope` | `SlackScopeException` (`needed` scope) |
| HTTP 429 or `ratelimited` | `SlackRateLimitedException` (`retryAfterSeconds`, clamped) |
| No installation in the store, or revoked | `SlackApiException('not_installed')` (Slack is not called) |
| Channel list for a scope without a binding to the workspace (1.9) | `SlackApiException('not_bound')` (Slack is not called) |

All extend `SlackApiException`, whose public `errorCode` is stable and whose message is `Slack API error: <code>`
only. `SlackRateLimitedException` implements `RecoverableSlackException`. The client never sleeps: catch it and retry
later, or let the Messenger middleware do it ([CONFIGURATION.md](CONFIGURATION.md#messenger)). While a 429 is
remembered, calls to the same method of the same installation fail fast without reaching Slack.

### Incoming webhooks

```php
use Nowo\SlackKitBundle\Api\IncomingWebhookClientInterface;
use Nowo\SlackKitBundle\Security\SlackSecret;

// $webhooks is an IncomingWebhookClientInterface (type-hint the interface, not the final class).
$webhooks->post(SlackSecret::webhookUrl($destination->webhookUrl()), $message);
```

Only `https://hooks.slack.com/services/…` URLs are accepted (exact host, path pattern, no redirects). Keep the URL
encrypted at rest: anyone holding it can post to the channel. The client uses its own HttpClient
(`nowo_slack_kit.webhook_http_client`) with no logger and no profiler tracing, so the URL never reaches the
`http_client` log or the profiler, and a transport error never carries it. The `http_client` option (1.12) only
changes the client of the Web API calls; webhooks always keep this one (to count them, decorate
`nowo_slack_kit.webhook_http_client` and record the host only, see
[CONFIGURATION.md](CONFIGURATION.md#http_client)).

### Threads and message `ts`

`postMessage()` returns a `PostedMessage` with the conversation id (`channel`) and the message timestamp (`ts`), for a
top-level post and for a thread reply alike. Keep the root's pair to reply in its thread or to edit it later:

```php
use Nowo\SlackKitBundle\Api\SlackMessage;

$root  = $slack->postMessage($key, $channel, new SlackMessage('New issue', $blocks));          // PostedMessage(channel, ts)
$reply = $slack->postMessage($key, $channel, new SlackMessage('Regression', threadTs: $root->ts)); // thread reply, its own ts
$slack->updateMessage($key, $root, new SlackMessage('Resolved', $resolvedBlocks));            // chat.update by channel + ts
```

`updateMessage()` takes any `PostedMessage` (for one stored earlier: `new PostedMessage($channelId, $ts)`); it never
sends `thread_ts` or unfurl flags, so an edit does not move a message.

### Channel picker of a bound workspace (1.9)

With `installations.binding_store` configured, `SlackChannelDirectoryInterface` lists the channels a bound workspace's
bot can post to, for a channel picker (host application spec 275):

```php
use Nowo\SlackKitBundle\Api\SlackChannel;
use Nowo\SlackKitBundle\Channel\SlackChannelDirectoryInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackOwnerScope;
use Nowo\SlackKitBundle\Id\SlackTeamId;

$scope     = new SlackOwnerScope('organization', $organization->id());           // the tenant asking
$workspace = new SlackInstallationKey('default', SlackTeamId::fromString($teamId)); // must be bound to $scope

/** @var list<SlackChannel> $channels */
$channels = $directory->postableChannels($scope, $workspace);                  // cached (channels.cache_ttl)
$channels = $directory->postableChannels($scope, $workspace, refresh: true);   // asks Slack now, stores the fresh list
$directory->forget($scope, $workspace);                                        // drops the cached list

foreach ($channels as $channel) {
    // $channel->id ('C…' / 'G…'), $channel->name (without '#'), $channel->isPrivate, $channel->isMember
}
```

- Public channels and the private channels the bot is a member of, archived ones excluded, sorted by name
  (`conversations.list`, `types=public_channel,private_channel`, `exclude_archived=true`, pages of 200 up to
  `channels.max_pages`). A public channel with `isMember: false` can be posted to only with `chat:write.public`;
  otherwise invite the bot first.
- The installation must be bound to the scope (`SlackInstallationBindingStoreInterface::bindingsFor()`); otherwise
  `SlackApiException('not_bound')` is thrown before Slack is called. Only the bound installation's token is used, and
  the cache key is (scope, workspace), so two tenants sharing a workspace never share an entry.
- Errors are those of the client: `SlackRateLimitedException` on a 429 (nothing is cached; the 429 is remembered per
  installation), `SlackScopeException` without `channels:read` / `groups:read` (see
  [SECURITY.md](SECURITY.md#channel-listing-19-spec-275)), `SlackAuthException`, `not_installed`.
- Check on save that a picked channel id is still in `postableChannels($scope, $workspace)`; never accept a
  workspace or channel id the user did not get from this list.
- **Refresh budget:** `refresh: true` asks Slack again and costs up to `channels.max_pages` calls of
  `conversations.list`, whose Tier-2 rate limit is shared by every scope bound to the workspace. Rate-limit refreshes
  per scope in the host (for example a Symfony RateLimiter keyed by scope) and let the cache serve the rest.
- A workspace with more than `channels.max_pages` × 200 channels gives a list **cut at the cap**, which is returned
  and cached as it is; a warning (`Slack channel list truncated at the page cap.`) is logged. Raise `max_pages` if it
  appears.
- `SlackChannelListerInterface::listChannels($key, ?$cursor, $limit)` (always registered, implemented by the API
  client) is the **low-level** page reader: no owner-scope or binding check and no cache, for whatever workspace the
  key names. Never pass it a key chosen by a tenant; multi-tenant hosts use `SlackChannelDirectoryInterface`.

The bundle exposes no HTTP endpoint for the list: call the service from the host's own controller, behind its own
access check.

## Building messages (Block Kit and mrkdwn)

```php
use Nowo\SlackKitBundle\BlockKit\Blocks;
use Nowo\SlackKitBundle\BlockKit\Mrkdwn;

$blocks = [
    Blocks::header('Deploy finished'),
    Blocks::section('Release *'.Mrkdwn::escape($tag).'* is live: '.Mrkdwn::link($url, 'notes'), raw: true),
    Blocks::context(['by '.$author]),
    Blocks::divider(),
    Blocks::actions([
        Blocks::button('Roll back', 'acme.deploy.rollback', $value, 'danger', [
            'title' => 'Roll back?', 'text' => 'This redeploys the previous release.', 'confirm' => 'Roll back', 'deny' => 'Cancel',
        ]),
        Blocks::linkButton('Open', 'https://example.test/deploys/42'),
    ]),
];
```

- Text arguments are escaped with `Mrkdwn::escape()` (`&`, `<`, `>`) unless `raw: true`; build links and mentions
  with `Mrkdwn::link()` / `Mrkdwn::mention()` (their parts are escaped; `|`, `<`, `>` in URLs are refused; only
  `https:` unless `$allowHttp`).
- Limits: 50 blocks, 3000 characters per section text, 150 per header, 75 per button text, 2000 per value, 25
  elements per actions block, 10 context elements and fields. Text is truncated with an ellipsis; structure
  overflows throw `BlockKitLimitException`.

## Signed button values (nsk1)

Every button that triggers a handler should carry a value signed with `ButtonValueCodecInterface` (since 1.2; the
default implementation and public alias target is `ButtonValueCodec`):

```php
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Interaction\ButtonValueCodecInterface; // inject it as $codec

$value = $codec->sign('acme.issue.resolve', ['p' => $projectId, 'i' => $issueId]);                  // no team
$value = $codec->sign('acme.task.done', ['t' => '42'], SlackTeamId::fromString('T00000000'));      // with team
$value = $codec->sign('acme.task.done', ['t' => '42'], null, 3600);                                 // own TTL
```

- Format `nsk1.<payload_b64>.<mac_b64>` (contract §6.5): canonical JSON `{"d":{…},"exp":…,"t":"T…"}`, key
  HKDF-SHA256(`kernel.secret`, info `nowo_slack_kit.button.v1`), MAC over `nsk1\n<action_id>\n<payload_b64>`
  truncated to 16 bytes, base64url without padding.
- Data: string keys `^[a-z0-9_]{1,16}$`, values strings, integers, booleans or nested objects (depth ≤ 3); no floats,
  `null` or lists. The canonical JSON must stay ≤ 1400 bytes. Violations throw `InvalidButtonValueException`
  (`unencodable`).
- `t` is added only when you pass the team (messages posted through incoming webhooks do not know it). When present,
  a click from another workspace is refused.
- The MAC binds the `action_id`: a *Resolve* value cannot be replayed on an *Assign* button.
- Values are not secret (anyone in the channel sees them). Do not put personal data in them.

### Select menus (1.9)

`Blocks::staticSelect()` builds a `static_select` whose options carry `nsk1` values signed for the **select's**
`action_id`. A choice reaches the handler of that `action_id` exactly like a button click: same signature checks, same
actor resolution, `SlackInteraction::$data` holds the picked option's data, and the handler checks permission on the
actor. An *Assign* dropdown (host application spec 275):

```php
use Nowo\SlackKitBundle\BlockKit\Blocks;

$team    = SlackTeamId::fromString($teamId);
$options = [Blocks::option('Assign to me', $codec->sign('acme.issue.assign', ['me' => true], $team))];
foreach ($assignableMembers as $member) {                          // at most 100 options in all
    $options[] = Blocks::option($member->name(), $codec->sign('acme.issue.assign', ['a' => $member->id()], $team));
}
$blocks[] = Blocks::actions([
    Blocks::button('Resolve', 'acme.issue.resolve', $codec->sign('acme.issue.resolve', ['i' => $issueId], $team), 'primary'),
    Blocks::staticSelect('acme.issue.assign', $options, placeholder: 'Assign…'),
]);

#[AsSlackActionHandler('acme.issue.assign')]
final class AssignIssue implements SlackActionHandlerInterface
{
    public function handle(SlackInteraction $interaction): SlackInteractionReply
    {
        $assignee = ($interaction->data['me'] ?? false) === true ? $interaction->actor?->accountId : $interaction->string('a');
        // Which issue: from the message, not from the option. Look it up by (workspace, channel, ts) within the
        // tenant bound to $interaction->installation — never by ts alone: an option value can be replayed on
        // another message with the same action_id and workspace while it is valid.
        // Check the actor may triage that issue and that $assignee may be assigned, then assign.
    }
}
```

- `Blocks::option($text, $value, ?$description)`: the value must be an `nsk1` value of at most **150 characters**
  (Slack's cap; `BlockKitLimitException` otherwise). That leaves room for about one UUID plus the team, so keep the
  context of the message (the issue) out of the options and find it from `SlackInteraction::$channel` and `$messageTs`.
  Text and description are cut at 75 characters.
- `Blocks::staticSelect($actionId, $options, ?$placeholder, ?$initialOption)`: 1–100 options with distinct values,
  placeholder cut at 150 characters, `initialOption` must be one of the options.
- Sign every option with the team: a value signed for another workspace, for another `action_id` or with another
  `kernel.secret`, a tampered value and an unsigned value are refused (403 and the "no longer valid" ephemeral).
  Select values are never accepted as legacy unsigned values.

## Handling clicks

```php
use Nowo\SlackKitBundle\Interaction\AsSlackActionHandler;
use Nowo\SlackKitBundle\Interaction\SlackActionHandlerInterface;
use Nowo\SlackKitBundle\Interaction\SlackInteraction;
use Nowo\SlackKitBundle\Interaction\SlackInteractionReply;

#[AsSlackActionHandler(action: 'acme.issue.resolve')]           // requiresActor: true by default
final readonly class ResolveIssueHandler implements SlackActionHandlerInterface
{
    public function __construct(private IssueService $issues) {}

    public function handle(SlackInteraction $interaction): SlackInteractionReply
    {
        $issue = $this->issues->find((string) $interaction->string('i'));
        if ($issue === null) {
            return SlackInteractionReply::gone()->replaceOriginal(SlackMessage::plain('No longer available'));
        }
        if (!$this->issues->canResolve($interaction->actor->accountId, $issue)) {   // the host's own authorization
            return SlackInteractionReply::noAccess();
        }
        $this->issues->resolve($issue);                                             // idempotent

        return SlackInteractionReply::done();
    }
}
```

Before a handler runs, the ingress has verified the request signature, window, replay and workspace, and the router
has verified the `nsk1` value (MAC, expiry, team). `SlackInteraction` exposes `installation`, `actionId`, `data`
(the verified `d`), `team`, `user` (the clicker), `actor`, `channel`, `messageTs`, `interactionId` (a stable
idempotency key), `legacy` and `verifiedByResolver`; `string($key)` / `int($key)` read typed data. No raw body,
headers or token.

Answers to Slack: unknown `action_id` → 400 `Unsupported action`; bad value → 403 + ephemeral *This button is no
longer valid*; handler exception → 500 + generic ephemeral (logged with the exception class only).

### The actor

`requiresActor: true` handlers run only when `ActorResolver` finds a link for `(team, clicker)` that is **verified**,
belongs to an **active** account and to the click's workspace. Otherwise the clicker gets the ephemeral *Link and
confirm your Slack account first* and Slack gets 403. Use `requiresActor: false` for handlers that make sense without
an account (the built-in link confirmation is one). Linking must be enabled for actors to exist.

### Replies

`SlackInteractionReply::done()`, `gone()` (404), `noAccess()` (403), `forbidden()` (403), plus
`->withEphemeral(SlackMessage)`, `->replaceOriginal(SlackMessage)` and `->deleteOriginal()`. The Slack calls
(`chat.postEphemeral`, `chat.update`, `chat.delete`) run on `kernel.terminate`, after the HTTP answer, so a slow Slack
call never pushes the 3-second limit. Failures are logged with the error code. For clicks verified with a secret from
a host resolver (see below) no Slack call is made: the bundle has no bot token for that workspace.

### Per-destination signing secrets

When channel messages are posted through customers' own Slack apps (incoming webhooks), each click is signed with that
app's secret. Implement `SigningSecretResolverInterface` and set `ingress.signing_secret_resolver`:

```php
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Ingress\ResolvedSigningSecret;
use Nowo\SlackKitBundle\Ingress\SigningSecretResolverInterface;
use Nowo\SlackKitBundle\Ingress\UnverifiedPayloadPeek;
use Nowo\SlackKitBundle\Security\SlackSecret;

final readonly class DestinationSecretResolver implements SigningSecretResolverInterface
{
    public function candidates(UnverifiedPayloadPeek $peek): iterable
    {
        $id = $peek->actionDataString('d', '/^[0-9a-f-]{36}$/');   // unverified: only chooses which secret to try
        $destination = $id !== null ? $this->destinations->find($id) : null;
        if ($destination !== null) {
            // A plain SlackSecret is enough; bind the workspace only if you opt in to resolver actors.
            yield new ResolvedSigningSecret(
                SlackSecret::signingSecret($destination->signingSecret()),
                // Host-verified only (auth.test with the destination's own bot token, OAuth, or an operator):
                // never a value typed by whoever pasted the destination secret. Null when unknown.
                SlackTeamId::tryFrom($destination->verifiedSlackTeamId()),
            );
        }
    }
}
```

The peek exposes only string fields of the first action's data that match your pattern; at most
`ingress.max_secret_candidates` secrets are tried and every failure gives the same 401. Candidates are `SlackSecret`
or `ResolvedSigningSecret` objects.

Clicks verified this way skip the installation workspace check and carry `verifiedByResolver: true`. Whoever holds
such a secret (the customer's Slack app, its admins, whoever pasted it) can sign **any** `team.id` and `user.id`, so:

- the click gets **no actor**: handlers with `requiresActor: true` answer 403 *Link and confirm…*; handlers with
  `requiresActor: false` run and must authorise from their own verified data (the `nsk1` value, the destination);
- legacy unsigned values are refused (403 *This button is no longer valid*), even inside the legacy window;
- the built-in link confirmation refuses it.

Opt-in: with `ingress.resolver_actors: true`, an actor is resolved when the verifying candidate was a
`ResolvedSigningSecret` bound to a workspace and the click's `team.id` equals it. This trusts every holder of every
such secret to act as any linked member of that workspace; enable it only when those secrets are held by your
operators alone. The bound team must come from a **host-verified** source (`auth.test` with the destination's own bot
token, OAuth, or an operator) and never from a value the secret holder typed or chose; otherwise that person picks the
workspace and can act as its members. The opt-in only restores the actor: legacy unsigned values and link
confirmations stay refused on resolver-verified clicks. Own-app clicks (1.3) never accept legacy unsigned values
either.

## Events API

Enable `ingress.events_enabled`, add the Events URL (`nowo_slack_kit_ingress_url('events')`) and the bot events
`app_uninstalled` and `tokens_revoked` to the Slack app. Then:

- `url_verification` is answered only after the signature and replay checks;
- `app_uninstalled` / `tokens_revoked` (bot tokens) call `markRevoked()` on the store and dispatch
  `SlackInstallationRevokedEvent`;
- every `event_callback` is dispatched as `SlackEventReceivedEvent` (installation key, `eventId`, `eventTime`, `type`,
  decoded `event`), inline or through Messenger with `ingress.async: true`;
- Slack retries of the same `event_id` within an hour answer 200 and are dropped; when handling fails (inline
  listener or Messenger dispatch) the claim is released and the endpoint answers 500, so Slack's retry is handled.
  Delivery is therefore **at-least-once**: partial side effects of a failed run repeat on the retry, and a slow
  handler that fails after Slack's retry was already answered 200 loses the event (Slack does not retry again). Keep
  listeners idempotent and prefer `ingress.async: true`;
- `app_rate_limited` dispatches `SlackEventsRateLimitedEvent`.

```php
#[AsEventListener]
public function onSlackEvent(SlackEventReceivedEvent $event): void
{
    if ($event->type === 'member_joined_channel') { /* … */ }
}
```

### Link unfurling (1.11)

A link to your application pasted in Slack can show a preview (title, excerpt, optional footer and thumbnail), but only
when **you** decide the member who posted it may see one. SlackKit handles the `link_shared` event and calls
`chat.unfurl`; the read check is a host port:

```php
use Nowo\SlackKitBundle\Unfurl\SlackLinkUnfurlResolverInterface;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlCard;

final readonly class WikiLinkUnfurlResolver implements SlackLinkUnfurlResolverInterface
{
    public function unfurl(string $teamId, string $slackUserId, array $urls): array
    {
        $account = $this->identities->verifiedAccount($teamId, $slackUserId); // your Slack ↔ account link
        $cards   = [];
        foreach ($urls as $url) {
            $page = $this->pages->fromUrl($url);
            if ($page !== null && $this->access->canRead($account, $page)) {
                $cards[$url] = new SlackUnfurlCard($page->title, $page->excerpt, $url, 'Wiki');
            }
        }

        return $cards; // URLs left out are not unfurled
    }
}
```

```yaml
nowo_slack_kit:
    ingress:
        events_enabled: true
        link_unfurl_resolver: App\Slack\WikiLinkUnfurlResolver
        async: true                    # recommended: the resolver and chat.unfurl run in a worker
```

- **Off by default.** Without `link_unfurl_resolver` the `link_shared` event is only dispatched as
  `SlackEventReceivedEvent` and nothing is sent to Slack.
- **Who sees the card.** Slack shows it to everyone in the channel, including members of external organisations in
  a Slack Connect channel, not only to the poster (see [SECURITY.md](SECURITY.md#link-unfurling-111)).
- **The event is verified first**: signature with the 5-minute window, replay memory, `event_id` de-duplication
  (Slack retries with `X-Slack-Retry-Num` answer 200 and do nothing), workspace and app checks. An event of a
  workspace without an active installation is refused (403) before the resolver runs.
- **The resolver receives** the verified workspace id, the poster's member id and at most 10 distinct `http(s)` URLs
  of the event (malformed ones dropped). Return cards keyed by the URL exactly as given; other keys and other values
  are ignored. **No card, no call**: SlackKit never sends a "not found" preview.
- **`chat.unfurl` uses that workspace's bot token** (the installation of the event's `team_id`), with idle and total
  timeouts of at most 2 seconds (`SlackApiClient::UNFURL_MAX_DURATION`). The cards are attached with the event's
  `unfurl_id` and `source` when the event carries them, otherwise with its `channel` and `message_ts`.
- **Where it runs: use `ingress.async: true` in production.** With it the whole event, unfurl included, is handled by
  the Messenger worker and Slack gets its answer at once. With `async: false` everything runs inline before the
  answer, which **must reach Slack within 3 seconds**: slow resolvers or `SlackEventReceivedEvent` listeners make
  Slack retry (the retry is de-duplicated, so that unfurl is lost), and repeated slow or failed answers count towards
  Slack disabling the app's event delivery. Inline, the resolver gets a budget of 0.8 seconds
  (`LinkUnfurler::INLINE_RESOLVER_BUDGET`): when it takes longer, its cards are not sent and
  `Slack link unfurl skipped: resolver over budget.` is logged.
- **Resolve the pair, not the member.** The poster may belong to **another workspace** than `$teamId` (Slack Connect
  channels, Enterprise Grid). Resolve `($teamId, $slackUserId)` to an account, never the member id alone; an
  external member with no link in that workspace gets no card.
- **Best effort.** Any failure of the unfurl step (a resolver exception, a Slack refusal such as `cannot_unfurl_url`
  or `missing_scope`, a rate limit, an unreachable cache or installation store) is logged (installation, reason code
  and exception class; never a URL, a token or an exception message) and the unfurl is dropped; the event is not
  failed or retried, so its listeners never run twice because of it. A `429` is remembered per workspace with its `Retry-After`, so no `chat.unfurl` is sent for that
  workspace until it has passed.
- **`SlackUnfurlCard`** cleans every field (invalid UTF-8 replaced, control characters removed, title and footer on
  one line) and limits it (title 150, excerpt 700, footer 150 characters, cut with `…`), and escapes `&`, `<`, `>` when
  sent, so a page titled `<!channel>` shows as text and cannot notify, mention or link. The link and the thumbnail
  must be absolute `https:` URLs (`BlockKitLimitException` otherwise); an empty title throws
  `InvalidArgumentException`.

Slack app manifest additions (merge them into the manifest of [INSTALLATION.md](INSTALLATION.md#create-the-slack-app)
and reinstall the app so the new scopes are granted; `app.example.test` is a placeholder):

```yaml
features:
  unfurl_domains:
    - app.example.test          # the domains whose links Slack sends as link_shared (at most 5)
oauth_config:
  scopes:
    bot:
      - links:read              # receive link_shared
      - links:write             # call chat.unfurl
settings:
  event_subscriptions:
    request_url: https://app.example.test/slack/events
    bot_events:
      - link_shared
```

With "Add to Slack" (`installations.oauth`), add `links:read` and `links:write` to `installations.oauth.scopes`.

## Account linking

Linking proves that a Slack member is the owner of an account: a typed (or e-mail-found) member id is only a
**claim** until the member clicks *Confirm* in a DM. Enable it with the two host services:

```yaml
nowo_slack_kit:
    linking:
        enabled: true
        identity_store: App\Slack\UserSlackIdentityStore
        account_resolver: App\Slack\CurrentUserAccountResolver
        email_lookup: true            # optional, needs allow_email_lookup and users:read.email
        return_route: app_profile
```

### Identity store

```php
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\Id\SlackUserId;
use Nowo\SlackKitBundle\Linking\SlackIdentityStoreInterface;
use Nowo\SlackKitBundle\Linking\SlackLink;

final class UserSlackIdentityStore implements SlackIdentityStoreInterface
{
    public function findLinkByAccount(string $accountId): ?SlackLink { /* … */ }
    public function findLinkBySlackUser(SlackTeamId $team, SlackUserId $user): ?SlackLink { /* … */ }
    public function isAccountActive(string $accountId): bool { /* enabled and not anonymised */ }
    public function accountEmail(string $accountId): ?string { /* confirmed e-mail only */ }
    public function accountLocale(string $accountId): ?string { /* … */ }
    public function saveLink(SlackLink $link): void { /* claim or verify */ }
    public function removeLink(string $accountId): void { /* unlink or release */ }
}
```

`SlackLink` = `accountId`, `team`, `slackUserId`, `claimedAt`, `verifiedAt` (`null` until confirmed), `source`
(`typed` | `email_lookup`). Keep **one Slack id per account** and **one account per (team, Slack id)** with a unique
index; changing the id must clear `verifiedAt`. A single-workspace host can store only the Slack id, claim time and
verification time and take `team` from its installation.

### Account resolver

```php
final readonly class CurrentUserAccountResolver implements SlackAccountResolverInterface
{
    public function currentAccountId(): ?string
    {
        return $this->security->getUser()?->getPublicId();   // never from the request
    }
}
```

### The account card and its routes

Include the card in the profile page (it renders nothing for guests or when linking is disabled):

```twig
{{ include('@NowoSlackKitBundle/account/_link.html.twig') }}
```

It shows the status (`none` / `claimed` / `verified`), the member-id form while not verified, and the actions
*Find me by e-mail*, *Send confirmation* and *Unlink* — each a POST with a CSRF token to
`{ui.prefix}/account/slack/{claim,find,confirm,unlink}` (routes `nowo_slack_kit_link_*`). Results become translated
flashes; none reveals which account holds an id. Overrides: [TEMPLATES.md](TEMPLATES.md).

### Linker API

`AccountLinkerInterface` (since 1.2; public alias of `AccountLinker`, registered when `linking.enabled`) for hosts
with their own UI. The bundle's controller, Twig extension and *Confirm* handler use the alias, so a decorator
registered under it applies to them too:

| Method | Result |
| --- | --- |
| `claim($accountId, $slackUserId)` | `Claimed`, `AlreadyVerified`, `InUse`, `Invalid`, `Unavailable` (no workspace id), `RateLimited` |
| `findByEmail($accountId)` | `Found`, `NotFound`, `InUse`, `Unavailable`, `RateLimited` |
| `sendConfirmation($accountId)` | `ConfirmationSent`, `ConfirmationFailed`, `AlreadyVerified`, `Unavailable`, `RateLimited` |
| `unlink($accountId)` | `Unlinked` (dispatches `SlackAccountUnlinkedEvent`) |
| `linkOf($accountId)`, `canFindByEmail()` | current link, whether e-mail lookup is offered |

Rules: a verified link is never taken; an unverified link of another account yields after `claim_ttl` (event reason
`expired`) or at once to an e-mail-proven claim (`claimed_by_email`). The confirmation DM carries a button
`nowo_slack_kit.link.confirm` with signed data `{acc, c, uid}` (`c` = claim time) for the workspace, valid for
`confirmation_ttl`. The click verifies the link only when the account and Slack id in the value, the clicker, the
link's current Slack id, the workspace and `c` all match and the account is active; then
`SlackAccountVerifiedEvent` and the DM is replaced with *Your Slack account is linked*. Confirming twice is a no-op.
When the account is disabled or erased, call `unlink()` (or remove the link): actors already require an active
account.

## Identities per workspace and linking from a click (1.4)

A person can hold **one Slack identity per workspace** (spec 237 FR-010). The actor of a click is the account linked
in **the click's workspace**, verified and active; a click whose workspace is not the installation's never gets one.
Handlers that do not need an actor (`requiresActor: false`) are the only ones that run without one.

**Linking from a click.** With `linking.from_click.enabled`, an unlinked member who clicks a button that needs an actor
gets an ephemeral *Link my account* button. The link is signed, single use, valid 10 minutes and names the workspace,
the member and the installation. Opening it needs the host session (the firewall asks to sign in first); the page
shows the workspace and the member's Slack display name, and *Confirm* links the identity when:

- the member's e-mail, read with `users.info` through that installation (`users:read.email`), is a **verified** e-mail
  of the signed-in account (your `SlackVerifiedEmailCheckerInterface`); an installation may opt in to
  `allowUnverifiedLinkConfirm` (off by default; warn the admin: a forwarded link could then be confirmed by anyone);
- Slack does not report the member's e-mail as unconfirmed (`is_email_confirmed: false` is refused); only
  printable-ASCII addresses are compared, lower-cased (compare with your own ASCII-lower-cased verified addresses);
- no other account holds that identity verified (an unverified claim yields only to an e-mail-proven link);
- the account has no other identity in that workspace (unlink it first).

The member then gets a DM "Your Slack account in <workspace> is now linked to <account>. Not you? Unlink it." with a
button to `manage_route`. `<account>` is `SlackIdentityLinksInterface::accountLabel()`: return the account's display
name, **never an e-mail** (a label with `@`, `://` or control characters is replaced by "your account", long labels are
cut at 80 characters, and the DM is plain text) (the DM is readable by whoever reads that Slack member's messages). The offer text names the
configured `linking.from_click.ttl` (in minutes, or seconds when it is not a whole number of minutes). Links are never offered for clicks verified with a host-resolved or own-app secret, nor for
legacy values: their member id may be chosen by whoever holds the secret.

Confirmations run under locks on (workspace, member) and (account, workspace) taken from
`ingress.replay_lock_factory` (a shared store in production); a concurrent confirmation answers *try again*. Your
`saveLink()` must **refuse** a (workspace, member) pair another account holds by throwing
`SlackIdentityConflictException` (map your unique-key violation to it), never replace it.

**Standard Symfony host:** an entity `SlackIdentity` (account, team id, Slack user id, linked at, source) with a unique
(team id, Slack user id) and (account, team id), a repository implementing `SlackIdentityLinksInterface`, and your user
provider's verified e-mail as `SlackVerifiedEmailCheckerInterface`:

```php
final readonly class VerifiedEmails implements SlackVerifiedEmailCheckerInterface
{
    public function isVerifiedEmailOf(SlackVerifiedEmailCheck $check): bool
    {
        $user = $this->users->find($check->accountId);

        return $user !== null && $user->isEmailVerified() && mb_strtolower($user->getEmail()) === $check->email;
    }
}
```

```yaml
nowo_slack_kit:
    linking:
        enabled: true
        identity_store: App\Slack\SlackIdentityRepository   # SlackIdentityLinksInterface
        account_resolver: App\Slack\CurrentAccount
        from_click:
            enabled: true
            email_checker: App\Slack\VerifiedEmails
            manage_route: app_account_integrations
```

```twig
{% for identity in nowo_slack_kit_identities() ?? [] %}
    {{ identity.team_id }} · {{ identity.slack_user_id }} · {{ identity.linked_at|date }}
    {{ include('@NowoUiKitBundle/partials/_action.html.twig', {action: identity.unlink}) }}
{% endfor %}
```

**DDD / hexagonal host:** the same two ports in infrastructure (XML mapping, ids only); validate the store with
`SlackIdentityLinksContractTestCase`. Use `ClickLinkerInterface` (`offer()`, `preview()`, `confirm()`, `linksOf()`,
`unlinkIn()`) from your own controllers if you do not want the bundle's pages, and react to
`SlackIdentityLinkedEvent` / `SlackAccountUnlinkedEvent` (ids only).

Never build an actor from a raw payload or from `event.user`: the only actor is `$interaction->actor`.

## Settings section and Test connection

With `credentials.store: instance_settings` the InstanceSettings admin gets a **Slack** section: bot token (`xoxb-`
only; user, app-level and refresh tokens are refused), signing secret, workspace id, *Allow "Find me by e-mail"*.
Secrets are stored encrypted and never rendered back. The intro shows the Interactivity URL to paste into the Slack
app. *Test connection* (once a token is stored) runs `auth.test`, shows the workspace and bot user, fills an empty
workspace id and (1.8) stores the workspace name in the read-only *Workspace name* field on every success; the default
installation returns it as `teamName` (null until the first successful test). Notices: *not configured* and *workspace id missing*; add your own by implementing
`SlackSettingsNoticeProviderInterface` (autoconfigured).

Since 1.13 the section also holds the default app's **Slack app id**, **Client id** and **Client secret** (encrypted,
write-only, no reveal action), and a notice shows where those credentials come from: this section, the environment
(configuration), not configured, incomplete or unreadable — never a value. They resolve as a unit: all three from
the section when any is stored, else all three from `apps.<default_app>`; an incomplete stored set means "not
configured" ([CONFIGURATION.md](CONFIGURATION.md#app-credentials-in-the-slack-settings-section-113)). *Test
connection* is unchanged (it checks the bot token).

### A host store with the settings section (1.8)

A host with its own `SlackInstallationStoreInterface` (for "Add to Slack" and several workspaces) can keep the
**Slack** section and *Test connection* for its default installation with `credentials.settings_section: true`
([CONFIGURATION.md](CONFIGURATION.md#settings_section); requires `nowo-tech/instance-settings-bundle`). The bundle then
registers `SlackSettingsSectionInstallation`; inject it and delegate the default installation to it:

```php
use DateTimeImmutable;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;

final readonly class SlackInstallationStore implements SlackInstallationStoreInterface
{
    public function __construct(
        private SlackSettingsSectionInstallation $section,   // the InstanceSettings "slack" section
        private SlackInstallationRepository $rows,           // your own encrypted storage ("Add to Slack")
    ) {
    }

    public function find(SlackInstallationKey $key): ?SlackInstallation
    {
        return $this->section->handles($key) ? $this->section->find($key) : $this->rows->find($key);
    }

    public function findSigningSecret(string $app): ?SlackSecret
    {
        return $this->section->findSigningSecret($app) ?? $this->rows->findSigningSecret($app);
    }

    public function save(SlackInstallation $installation): void
    {
        if (!$this->section->save($installation)) {      // true: the workspace id Test connection found
            $this->rows->save($installation);
        }
    }

    public function markRevoked(SlackInstallationKey $key, DateTimeImmutable $at): void
    {
        if (!$this->section->markRevoked($key, $at)) {   // true: refused, the section is kept
            $this->rows->markRevoked($key, $at);
        }
    }
}
```

- **Which installation is the default**: `handles($key)` — the default app (`default_app`) with no workspace in the key,
  or with the workspace stored in the section (`team_id`) **while the section holds a bot token**. A section with a
  workspace id but no token never claims that workspace, so your own row answers for it. Everything else is yours.
- **Secrets** stay encrypted in InstanceSettings and write-only in the admin form; the helper returns `SlackSecret`
  objects and memoises nothing, so a FrankenPHP worker (kernel reset off) reads the current values on every call.
- ***Test connection*** runs `auth.test` with the bot token your store returns for `new SlackInstallationKey($defaultApp)`
  (the configured `default_app`), shows the workspace and bot names, and saves the workspace id and name through your
  `save()`. When the token belongs to another workspace than a saved `team_id`, it shows a warning and changes nothing.
- **Uninstall / `tokens_revoked`** of the default installation: `markRevoked()` **refuses** to clear the section. It
  logs a warning on the `slack` channel (app, workspace, time; never a secret), `SlackInstallationRevokedEvent` is
  still dispatched, and the section shows that an uninstall does not clear it. To disconnect, an administrator removes
  the saved bot token in the section (InstanceSettings' "Remove the saved value"). Until then Slack refuses the dead
  token (`SlackInstallationUnhealthyEvent`, failing *Test connection*).
- **The default installation is never marked revoked.** Each later `app_uninstalled` / `tokens_revoked` for it logs and
  dispatches `SlackInstallationRevokedEvent` again (make your listener idempotent), and the ingress workspace check
  keeps accepting requests from that workspace until the bot token is removed (once it is, `handles()` no longer claims
  the workspace and your own storage answers).
- **Other installations**: test them with `SlackApiClientInterface::authTest($key)` from your own page; the bundle adds
  no method to `SlackInstallationStoreInterface`.
- "Add to Slack" of the default app into the workspace of the default installation is **refused**
  (`install.refused.default_installation`): the grant would be shadowed by the section. Remove the section's bot token
  first (then `handles()` no longer claims the workspace and the grant goes to your storage), or install another app.

### Your own fields on the Slack settings page (InstanceSettings 1.28)

A host application can show and save its own settings inside the Slack page with InstanceSettings
`attached_sections`. SlackKit needs no code and no option for it. **This recipe, and only this, needs
`nowo-tech/instance-settings-bundle` 1.28 or later** (`composer require nowo-tech/instance-settings-bundle:^1.28`);
SlackKit itself keeps its lower minimum.

The example adds the key `slack_import.app_mode` (internal or distributed Slack app), which the environment variable
`SLACK_APP_MODE` can lock.

**1. Write a settings section** with the field and, optionally, its environment lock:

```php
// src/Settings/SlackImportSettingsSection.php
use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingFallback;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionEnvLocksInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SlackImportSettingsSection extends AbstractSettingsSection implements SettingsSectionEnvLocksInterface
{
    public function __construct(
        #[Autowire('%env(default::SLACK_APP_MODE)%')]
        private readonly ?string $envAppMode = null,
    ) {
    }

    public function getName(): string
    {
        return 'slack_import';
    }

    public function getFields(): iterable
    {
        yield SettingField::choice('app_mode', [
            'settings.slack_import.internal'    => 'internal',
            'settings.slack_import.distributed' => 'distributed',
        ], 'internal', 'settings.slack_import.app_mode', required: true);
    }

    public function getEnvLocks(): iterable
    {
        yield SettingFallback::locked('app_mode', $this->envAppMode, 'SLACK_APP_MODE');
    }
}
```

With the default service configuration (`autowire` and `autoconfigure`) nothing else registers it. The title of the
group is `slack_import.label`, and labels use the `messages` domain (override `getTranslationDomain()` to change it).

**2. Attach it to the Slack section and give it a permission:**

```yaml
# config/packages/nowo_instance_settings.yaml
nowo_instance_settings:
    attached_sections:
        slack: [slack_import]          # the key is the Slack section name, see below
    security:
        area_roles:
            slack: [ROLE_ADMIN]
            slack_import: [ROLE_SUPER_ADMIN]
            _portability: [ROLE_SUPER_ADMIN]   # required once area_roles has any section
```

- **Section name.** Attach to the name SlackKit resolves, not blindly to `slack`: it is
  `nowo_slack_kit.credentials.settings_section` when `credentials.store` is `instance_settings` and you set a name
  (then `chat: [slack_import]`, and the same key in `area_roles`); with a host store and `settings_section: true` it is
  always `slack`. Without a Slack settings section (memory store, or a host store without `settings_section: true`)
  there is nothing to attach to, and InstanceSettings refuses the unknown host name when it loads the sections.
- **Permission.** The attached section has its own area. A user who may open the Slack page but not `slack_import`
  sees the page without your fields and can still save the Slack ones; a submission that carries your fields anyway is
  refused (422) and nothing is saved, the Slack fields included. A user who may open `slack_import` but not the Slack
  section does not get the Slack page.
- **Always list `slack_import` in `area_roles` when its access must be restricted.** A section without an entry falls
  back to `security.access_roles`, not to the roles of the Slack section.
- **`_portability`.** InstanceSettings refuses to build when `area_roles` restricts a section and has no
  `_portability` entry (the import / export page), unless `portability.web_ui` is `false`. Keep your existing entry if
  you have one.

**3. Read the value** under your own key (no SlackKit prefix):

```php
$mode = $settings->getString('slack_import.app_mode');   // InstanceSettingsInterface
```

**Environment lock.** With `SLACK_APP_MODE=distributed` the row is shown disabled with "Set by SLACK_APP_MODE in the
server environment: change it there.", the environment value is what you read, a value posted for the row is ignored
and `save()` refuses any other value. Unset or empty, the row is editable.

**No secrets.** An attached section can only have plain fields: InstanceSettings refuses a secret, image or colour
field in it. It does offer encrypted secrets (`SettingField::secret()`), so put a secret in a section of its own that
is **not** attached, with its own page. Never keep a secret in a plain field.

The rest (one host per attached section, no chaining, a custom `InstanceSettingsInterface` or section template) is in
InstanceSettings' `docs/USAGE.md`, "Attached sections (1.28)".

## Installation stores

Implement `SlackInstallationStoreInterface` (`find()`, `findSigningSecret()`, `save()`, `markRevoked()`) for
multi-tenant hosts and set `credentials.store` to its service id. Return `SlackSecret` objects, scope reads to the
key, encrypt at rest ([SECURITY.md](SECURITY.md#installation-store-contract)). `InMemoryInstallationStore` is for
tests and demos (fake values only).

### Testing your installation store

The store contract ships as an abstract PHPUnit test case (requires `phpunit/phpunit` in your dev dependencies).
Extend it and return your store seeded with one installation of the default app in workspace `T00000000`, bot token
`xoxb-test-not-a-real-token` and signing secret `testsigningsecretnotreal00000000` (the class constants):

```php
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Test\SlackInstallationStoreContractTestCase;

final class DoctrineSlackStoreContractTest extends SlackInstallationStoreContractTestCase
{
    protected function createStore(): SlackInstallationStoreInterface
    {
        // Seed self::TEAM, self::BOT_TOKEN and self::SIGNING_SECRET into a fresh test database.
        return $this->seededStore();
    }

    protected function rawStorage(): ?string
    {
        return $this->dumpRows();   // optional: proves the token and secret are not stored in clear
    }
}
```

It checks that `find()` returns `SlackSecret` objects, that reads are scoped to the key, that `markRevoked()` is
idempotent and leaves no usable installation, and, when `rawStorage()` returns the backend contents, that no secret
is stored in clear. The bundle runs it against `InMemoryInstallationStore` and `InstanceSettingsInstallationStore`.
With `credentials.settings_section: true` the default installation is never revoked (see
[above](#a-host-store-with-the-settings-section-18)), so the "revoked is never usable" check fails for it by design: run
the contract test against your own storage (seed `self::TEAM` there, no section) rather than through the section.

## Several workspaces (1.3)

A host with one Slack app keeps working unchanged: its installation is the **default installation**. To serve several
workspaces, every installation is named by `SlackInstallationKey(app, team, enterprise?)` and stored by your
`SlackInstallationStoreInterface`; an owner scope of your own (`SlackOwnerScope`: a type such as `organization` and an
opaque id) gets the use of an installation through a **binding**, so two organizations in one workspace share one
token and one revocation.

Isolation rules the bundle enforces (spec 237): a store answer for another workspace is never used (the API client
checks `SlackInstallationKey::admits()`), each click and event resolves its own workspace's installation, button
values stay bound to their workspace, the actor comes only from a link of the click's workspace, and replies use the
click's installation. Handlers still re-check the actor's access to the item.

### Standard Symfony host

Map two entities with attributes (or XML) and wrap them in the ports; encrypt the secrets with your encryption
bundle:

```php
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['app', 'team_id'])]
class SlackWorkspace
{
    #[ORM\Column(length: 32)] public string $app;
    #[ORM\Column(length: 32, options: ['collation' => 'utf8mb4_bin'])] public string $teamId;
    #[ORM\Column(length: 32, nullable: true)] public ?string $enterpriseId = null;
    #[ORM\Column(type: 'text')] public string $botTokenEncrypted;          // never in clear
    #[ORM\Column(type: 'json')] public array $scopes = [];
    #[ORM\Column(nullable: true)] public ?\DateTimeImmutable $revokedAt = null;
    // appId, teamName, botUserId, installerUserId, installedAt, ownSigningSecretEncrypted…
}

final readonly class DoctrineSlackStore implements SlackInstallationStoreInterface
{
    public function find(SlackInstallationKey $key): ?SlackInstallation
    {
        $row = $key->team ? $this->repo->findOneBy(['app' => $key->app, 'teamId' => $key->team->value]) : null;

        return $row ? new SlackInstallation(
            new SlackInstallationKey($row->app, SlackTeamId::fromString($row->teamId), SlackEnterpriseId::tryFrom($row->enterpriseId)),
            SlackSecret::botToken($this->crypto->decrypt($row->botTokenEncrypted)),
            SlackTeamId::fromString($row->teamId),
            in_array('users:read.email', $row->scopes, true),
            revokedAt: $row->revokedAt,
            scopes: $row->scopes,
        ) : null;
    }
    // findSigningSecret(), save() (upsert by app + team: a re-install updates the token), markRevoked() (idempotent)
}
```

```yaml
nowo_slack_kit:
    credentials: { store: App\Slack\DoctrineSlackStore }
    installations:
        binding_store: App\Slack\DoctrineSlackBindings
```

Send with the installation of the destination: `$slack->postMessage(new SlackInstallationKey('default', $team),
$channel, $message)`; list what a scope may use with `$bindings->bindingsFor(new SlackOwnerScope('organization',
(string) $org->getId()))`.

### DDD / hexagonal host

Same ports, mapped in infrastructure (XML mapping, ids only): the bundle never sees your entities. Keep
`SlackInstallationKey` / `SlackOwnerScope` at the adapter boundary and translate them to your own value objects.
Validate the adapters with the shipped contract test cases:

```php
final class SlackWorkspaceRepositoryContractTest extends SlackMultiInstallationStoreContractTestCase
{
    protected function createEmptyStore(): SlackInstallationStoreInterface { return $this->freshRepository(); }
}

final class SlackBindingRepositoryContractTest extends SlackInstallationBindingStoreContractTestCase
{
    protected function createEmptyStore(): SlackInstallationBindingStoreInterface { return $this->freshBindings(); }
}
```

### "Add to Slack"

```yaml
nowo_slack_kit:
    apps:
        default:
            app_id: '%env(SLACK_APP_ID)%'             # required: the grant must be for this app
            client_id: '%env(SLACK_CLIENT_ID)%'
            client_secret: '%env(SLACK_CLIENT_SECRET)%' # %env()% only
            # 1.13: or leave the three out and enter them in the Slack settings section (needs settings_section: true
            # with a host store); the section wins as a unit when any of them is stored there
    installations:
        binding_store: App\Slack\DoctrineSlackBindings
        oauth:
            enabled: true
            authorizer: App\Slack\InstallAuthorizer  # SlackInstallAuthorizerInterface
            account_resolver: null                    # default: linking.account_resolver
            scopes: [chat:write, channels:read, groups:read, users:read]
            optional_scopes: [chat:write.public]      # add users:read.email only when e-mail lookup is on
            return_route: app_integrations
```

```php
final readonly class InstallAuthorizer implements SlackInstallAuthorizerInterface
{
    public function mayInstall(SlackInstallAttempt $attempt): bool
    {
        return $attempt->scope->type === 'organization' && $this->orgs->isAdmin($attempt->accountId, $attempt->scope->id);
    }
}
```

```twig
{% set add = nowo_slack_kit_install_action('organization', organization.id) %}
{% if add %}{{ include('@NowoUiKitBundle/partials/_action.html.twig', {action: add}) }}{% endif %}
```

Register `nowo_slack_kit_install_redirect_url()` (`<ui.prefix>/install/callback`) as the Slack app's redirect URL and
keep **token rotation off** (rotating grants are refused in 1.3). The flow: POST with CSRF → authoriser → single-use
state in the session (10 minutes, bound to the account) → Slack → callback: same session and account, authoriser
again, `oauth.v2.access`, grant checks (bot token, `app_id`, workspace install, required scopes) → `save()` (a
re-install updates the token) → `bind()` → `SlackInstallationCompletedEvent` → flash and redirect. Org-wide
Enterprise Grid installs are refused, and so is a workspace connected through its own app. Each refusal shows one
translated message (`install.refused.<reason>`: `app_mismatch`, `enterprise_install`, `token_rotation_unsupported`,
`missing_scope` with the missing scopes, `invalid_grant`, `not_allowed`, `own_app_installed`); the reason code goes to
the log only. Slack's redirect is a top-level GET from slack.com, so the session cookie must
be sent on it (`SameSite=Lax`, Symfony's default; `Strict` makes every callback fail as "invalid or expired").

#### The app credentials in your own OAuth flows (1.13)

`canInstall()` and the flow read the default app's credentials through
`Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface` on every request, so credentials saved in the
Slack settings section apply without a restart. A host flow that needs the same OAuth client (for example a
user-token "Sign in with Slack") injects the interface instead of reading `SLACK_CLIENT_ID` / `SLACK_CLIENT_SECRET`:

```php
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;

final readonly class SlackUserOAuth
{
    public function __construct(private SlackAppConfigProviderInterface $appConfig) {}

    public function exchange(string $code, string $redirectUri): array
    {
        $config = $this->appConfig->current();           // one read: id and secret from the same source
        if (!$config->isOAuthReady()) {
            throw new SlackNotConfigured();               // db incomplete, or nothing configured
        }
        // Send the secret to slack.com only; never log, render or return it.
        return $this->http->request('POST', 'https://slack.com/api/oauth.v2.access', [
            'auth_basic' => [$config->clientId, $config->clientSecret->reveal()],
            'body'       => ['code' => $code, 'redirect_uri' => $redirectUri],
        ])->toArray();
    }
}
```

`$config->source` (`db`, `env`, `none`) tells an admin screen where the values come from.

### Own apps

A workspace whose policy forbids third-party apps can use its own Slack app: store its installation with the bot
token, its own `signingSecret` **and** its Slack `appId` (required: an own-app installation without it is never
tried; read it with `bots.info` for the `bot_id` that `auth.test` returns). A click or event that the configured app's
secret does not verify is tried with the own-app secret of the installation named by the request's workspace id, and
then must carry that installation's `api_app_id`. Handlers see `$interaction->verifiedByOwnApp`, listeners
`SlackInteractionReceivedEvent::$verifiedByOwnApp` and, for Events API callbacks, `SlackEventReceivedEvent::$verifiedByOwnApp`
(also on the Messenger message `HandleSlackEvent`). Legacy unsigned button values are always refused on own-app
clicks. **Never build an actor from the raw payload** (`SlackInteractionReceivedEvent::$payload`, `event.user` of an
event): its member id may have been chosen by whoever holds the secret; the only actor is `$interaction->actor`.

**Actors are off for own-app clicks by default.** The own-app signing secret is not held by Slack alone: whoever
pasted it (a tenant admin) can sign a click with **any member id** of that workspace, including members linked to
other tenants' accounts. So, like resolver-verified clicks, own-app clicks get no actor: handlers that need one refuse
them, anonymous-safe handlers (`requiresActor: false`) still run, Web API answers work. Turn
`installations.own_app_actors: true` on only together with an `installations.actor_filter` (the build fails without one)
(`SlackActorFilterInterface`): it gets a `SlackActorCandidate` (account id, team, member, installation key,
`verifiedByOwnApp`) for every verified, active link and can limit own-app clicks to the accounts of the owner scopes
bound to that installation:

```php
final readonly class BoundScopesActorFilter implements SlackActorFilterInterface
{
    public function mayAct(SlackActorCandidate $candidate): bool
    {
        if (!$candidate->verifiedByOwnApp || $candidate->installation === null) {
            return true;
        }
        foreach ($this->bindings->bindingsOf($candidate->installation) as $binding) {
            if ($this->members->belongsTo($candidate->accountId, $binding->scope)) {
                return true;
            }
        }

        return false;
    }
}
```

Bind an own-app installation to one scope only, never for the instance workspace. Own-app and "Add to Slack"
installations of one workspace share its key (app + workspace): "Add to Slack" refuses a workspace that has an active
own-app installation (`own_app_installed`), and your own-app form must not overwrite an installation bound to other
scopes either.

### Uninstall and token revocation

With `ingress.events_enabled`, `app_uninstalled` and `tokens_revoked` (naming the installation's bot) call
`markRevoked()` once and dispatch `SlackInstallationRevokedEvent` with the installation's `bindings`; mark their
destinations broken and notify their admins. Later requests from that workspace are refused (403) until it is
installed again. With `credentials.settings_section: true` the default installation is
the exception: its section is never cleared ([above](#a-host-store-with-the-settings-section-18)).

## Updating the clicked message (1.3)

> **Removing a spent button is cosmetic, not a control.** The replacement is rebuilt from the clicker's copy of the
> message and sent best effort: two close clicks on the same copy each rebuild from the original, and the last update
> wins (a spent button can come back); a failed `chat.update` leaves it. The button's signed value stays valid until it
> expires. Handlers must always re-check the item's own state (already assigned, already resolved by X: answer
> ephemerally and change nothing). When concurrent clicks matter, rebuild the message from your own state
> (`new SlackMessage(...)` + `replaceOriginal()`).

Handlers get the clicked message (`$interaction->message`, from the verified payload) and its `response_url`
(`$interaction->responseUrl`, a redacted `SlackSecret`):

```php
#[AsSlackActionHandler('acme.issue.assign')]
final readonly class AssignFromSlack implements SlackActionHandlerInterface
{
    public function handle(SlackInteraction $interaction): SlackInteractionReply
    {
        $issue = $this->assign->toActor($interaction->string('issue'), $interaction->actor);

        return SlackInteractionReply::done()
            // chat.update with the click's installation: drop the spent button, add "Assigned to Ana".
            ->withSpentButtons($interaction, ['acme.issue.assign'], 'Assigned to ' . $issue->assigneeName());
    }
}
```

- `MessageUpdate::withoutSpentButtons($message, $spentActionIds, $context)` builds the same `SlackMessage` yourself
  (empty list: every interactive element goes; an emptied `actions` block is dropped; the context line is escaped).
- `->viaResponseUrl()` sends the ephemeral answer, replacement or deletion to the click's `response_url` instead of
  the Web API (no bot token; works for clicks verified by a host resolver, which never get Web API answers). Without a
  valid `response_url` the Web API is used. `ResponseUrlClientInterface` is public for your own calls.

## Notifier transport

```yaml
nowo_slack_kit:
    notifier:
        enabled: true
framework:
    notifier:
        chatter_transports:
            slack_kit: 'nowo-slack://default?app=default'
```

```php
use Nowo\SlackKitBundle\Notifier\SlackKitOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$message = (new ChatMessage('Build failed'))->options(new SlackKitOptions(SlackChannelId::fromString('C00000001')));
$sent    = $chatter->send($message);   // getMessageId() = "C00000001:<ts>"
```

The DSN never holds a secret (credentials in the DSN are refused); the token comes from the store. A `SlackUserId`
recipient opens a DM first. The `ChatMessage` subject becomes the fallback text and is mrkdwn-escaped like any
`SlackMessage` text. The scheme is `nowo-slack`, so `symfony/slack-notifier` can coexist.

## Credential health (1.14)

SlackKit implements [nowo-tech/credential-health-contract](https://github.com/nowo-tech/credential-health-contract)
0.1: `Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter` is tagged `nowo.credential_health_reporter` (on by
default, [`health.*`](CONFIGURATION.md#health-114)), so a host that collects reporters gets SlackKit's credentials
with no configuration:

```php
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class CredentialHealthPage
{
    /** @param iterable<CredentialHealthReporterInterface> $reporters */
    public function __construct(#[AutowireIterator(CredentialHealthReporterInterface::TAG)] private iterable $reporters)
    {
    }
}
```

What it reports (kit `slack-kit`, provider `slack`, `tenantKey` always null):

| Key | Kind | Source | Status from |
| --- | --- | --- | --- |
| `slack.client_secret.<default_app>` | client secret | `SlackAppConfigProviderInterface`: `db` (Slack settings section), `env` (configuration), `none` | failing when the last "Add to Slack" exchange got `invalid_client` (until one succeeds); else `db` → ok (incomplete set → unknown), `env` → warning, `none` → unknown |
| `slack.bot_token.<default_app>` | OAuth token | `db` when the installation store holds the instance token (an installation stored without a workspace in its key, the Slack settings section) or an outcome was recorded, else `none` | recorded outcomes; a revocation recorded by the store (`revokedAt`) also counts |
| `slack.installation.<app>.<team>` | OAuth token | `db` | recorded outcomes; one row per workspace token used by a call (`<team>` is the workspace id in lower case) |

Status follows the contract: revoked → expired (last failure `token_expired`) → failing (last outcome `auth` /
`revoked` / `quota`, or 3 consecutive recorded transport failures) → warning (source `env`) → ok (a success in the
last 7 days) → unknown. At equal timestamps a failure wins. Labels are constant words (`Slack workspace bot token`):
never a workspace name, an app id or a key. `manageRoute` is `health.manage_route`, by default the Instance Settings
page of the Slack section.

Why no tenant key: an installation can be bound to several owner scopes (`SlackInstallationBindingStoreInterface`),
and the contract allows one tenant key per report. The host maps `slack.installation.<app>.<team>` to its own
organisations through its bindings (the workspace id is in the key) and filters by permission itself. Workspaces
appear once a call used their token: the reporter reads the outcome table only (one query, no outbound call, nothing
memoised), never the host's installation store row by row.

**Recording.** `SlackApiClient` records the outcome of each call that used a bot token:

| Slack answer | Category | Status class | Revocation event |
| --- | --- | --- | --- |
| `ok: true` | success | | |
| `invalid_auth`, `not_authed` | auth | `2xx` | no |
| `token_revoked`, `account_inactive` | revoked | `2xx` | yes, once per transition |
| `token_expired` (the stored expiry passed; no call) | expired | none | no |
| `ratelimited`, HTTP 429 | quota | `2xx` / `4xx` | no |
| `missing_scope` | other | `2xx` | no |
| no answer (DNS, TLS, timeout), HTTP 5xx | transport | `none` / `5xx` | no |
| any other refusal (`channel_not_found`…) | not recorded (not about the token) | | |

Outcome changes are written at once; the same outcome at most once a minute per credential. `CredentialRevokedEvent`
is dispatched only by the worker whose conditional update recorded the revocation, only when an event dispatcher is
wired (a failing listener is logged, never thrown into the call). A success clears the revocation only when its call
started after it (a call in flight when the token was revoked never hides it); the first call of a reinstalled or
rotated token does, and re-arms the event. `SlackInstallationUnhealthyEvent` stays as it was.

The Events API `app_uninstalled` / `tokens_revoked` path (with `ingress.events_enabled`) keeps dispatching
`SlackInstallationRevokedEvent` and now also records the revocation on the installation's health row (`revoked_code`
`app_uninstalled` / `tokens_revoked`) and dispatches `CredentialRevokedEvent` once per transition, with the same
conditional write. The "Add to Slack" callback records the default app's client secret outcome: `invalid_client`
(category auth) on a refusal, a success on a granted exchange; other exchange errors are not about the secret. The
instance token's report reads the store's `revokedAt` when the store keeps it.

Writes go through a dedicated DBAL session of the configured connection's database (one extra connection per worker
process; on PHP-FPM, per request that records an outcome), never inside a transaction of the host ([CONCURRENCY.md](CONCURRENCY.md#credential-health-outcomes-114)).

Known gaps:

- The client secret is only exercised by "Add to Slack": without installs it stays at its configuration state, and an
  install failure other than `invalid_client` (network, `invalid_code`…) is not recorded against it. Saving the app
  credentials in the Slack settings section clears its recorded outcome (1.14.1); credentials changed in the
  environment do not, until the next exchange.
- Rows are never pruned: an uninstalled workspace keeps its `revoked` row (and report) until the host deletes it
  (`DELETE FROM slack_kit_credential_health WHERE credential_key = 'slack.installation.<app>.<team>'`).
- `tenantKey` is always null: the host maps `slack.installation.<app>.<team>` (team id in lower case) to its
  organisations through its binding store.

## Events reference

| Event | When |
| --- | --- |
| `SlackEventReceivedEvent` | A verified, de-duplicated Events API callback |
| `SlackInteractionReceivedEvent` | A verified interaction, before routing (also types 1.0 does not route) |
| `SlackActionHandledEvent` | After a handler returned (action id, actor account id, status, legacy flag) |
| `SlackAccountClaimedEvent` / `SlackAccountVerifiedEvent` / `SlackAccountUnlinkedEvent` | Linking transitions |
| `SlackLinkReleasedEvent` | An unverified link yielded (holder, claimant, Slack id, reason `expired` / `claimed_by_email`) |
| `SlackConfirmationRateLimitedEvent` | A linking limiter refused (account id, limiter) |
| `SlackInstallationRevokedEvent` | `app_uninstalled` / `tokens_revoked`, once per installation, with its `bindings` (1.3) |
| `SlackIdentityLinkedEvent` | An identity was linked from a click (account, team, member, installation, e-mail matched) (1.4) |
| `SlackInstallationCompletedEvent` | "Add to Slack" saved and bound an installation (installation, scope, account id, re-install flag) |
| `SlackInstallationUnhealthyEvent` | Repeated auth errors (at most every 10 min per installation) |
| `SlackEventsRateLimitedEvent` | `app_rate_limited` callback |
| `Nowo\CredentialHealthContract\CredentialRevokedEvent` | Slack answered `token_revoked` / `account_inactive` for a bot token: once per transition, after the revocation is stored (1.14, `health.enabled`) |

No event carries a token, a signature or a raw body.

## Twig functions

| Function | Returns |
| --- | --- |
| `nowo_slack_kit_ingress_url(kind = 'interactions', app = null)` | Absolute URL of the interactions or events endpoint (per app when `app` is given) |
| `nowo_slack_kit_link_card()` | View data of the account card (`status`, `slack_user_id`, `claim_form`, `actions`), or `null` |
| `nowo_slack_kit_install_action(scope_type, scope_id, app = null)` | The "Add to Slack" UiKit `Action` (POST, CSRF) for a scope, or `null` (flow off, nobody signed in, authoriser refuses) |
| `nowo_slack_kit_identities()` | The signed-in account's identities, one per workspace, each with its *Unlink* action (1.4), or `null` |
| `nowo_slack_kit_install_redirect_url()` | Absolute OAuth redirect URL to register in the Slack app, or `null` when the flow is off |

## Using it from a DDD / hexagonal application

SlackKitBundle is an **infrastructure adapter**: outbound it talks to the Slack Web API, inbound it verifies
Slack requests and hands them to your handlers. It has no Doctrine mapping and no entities; everything it needs to
store goes through interfaces you implement, and your accounts are only ever seen as opaque string ids.

**Keep the domain free of the bundle**

- Define your own port in the domain (for example `ChatNotifier`) and implement it in infrastructure with
  `SlackApiClientInterface` (`postMessage()`, `postEphemeral()`, `openDirectMessage()`…). Domain code never sees
  `SlackMessage` or `Blocks`.
- Implement the persistence ports in your infrastructure layer, mapped to your own tables (several workspaces:
  [Several workspaces](#ddd--hexagonal-host)):
  - `SlackIdentityStoreInterface` (`linking.identity_store`) — account links (`SlackLink`) plus account status,
    e-mail and locale lookups by account id;
  - `SlackAccountResolverInterface` (`linking.account_resolver`) — the current account id;
  - `SlackInstallationStoreInterface` (`credentials.store: <service id>`) if you do not use InstanceSettings;
    validate it with `SlackInstallationStoreContractTestCase`;
  - `SlackLinkUnfurlResolverInterface` (`ingress.link_unfurl_resolver`, 1.11) — the read check of link previews: an
    adapter that maps the Slack member to your account and asks your application layer which URLs it may read.
- Application services that sign button values or drive account linking depend on `ButtonValueCodecInterface` and
  `AccountLinkerInterface` (since 1.2), so they can be unit-tested with doubles.
- Treat `#[AsSlackActionHandler]` handlers as driving adapters (like controllers): read `SlackInteraction`
  (`actionId`, `data`, `actor?->accountId`, `interactionId` as idempotency key), call an application command, and
  return a `SlackInteractionReply`.
- React to the bundle's Symfony events in infrastructure listeners and translate them to your own domain events:
  `SlackAccountVerifiedEvent`, `SlackAccountUnlinkedEvent`, `SlackLinkReleasedEvent`, `SlackInstallationRevokedEvent`,
  `SlackInstallationUnhealthyEvent`, `SlackEventReceivedEvent`, `SlackActionHandledEvent`.

**Adapter sketch**

```php
final readonly class SlackApprovalNotifier implements ApprovalNotifier // your domain port
{
    public function __construct(
        private SlackApiClientInterface $slack,
        private ButtonValueCodecInterface $codec,
        private SlackInstallationKey $installation,
    ) {}

    public function askApproval(ApprovalRequest $request, string $slackUserId): void
    {
        $channel = $this->slack->openDirectMessage($this->installation, SlackUserId::fromString($slackUserId));
        $value = $this->codec->sign('acme.approval.approve', ['id' => $request->id()]);
        $this->slack->postMessage($this->installation, $channel, /* SlackMessage built with Blocks and $value */);
    }
}

#[AsSlackActionHandler('acme.approval.approve')]
final readonly class ApproveFromSlack implements SlackActionHandlerInterface
{
    public function __construct(private ApproveRequestHandler $approve) {}

    public function handle(SlackInteraction $interaction): SlackInteractionReply
    {
        ($this->approve)(new ApproveRequest((string) $interaction->string('id'), $interaction->actor?->accountId));

        return SlackInteractionReply::done();
    }
}
```

**Known limitations**

- `IncomingWebhookClient` is final: type-hint `IncomingWebhookClientInterface` (since 1.7; the class id keeps working).
  (`ButtonValueCodecInterface` and `AccountLinkerInterface` cover the codec and the linker since 1.2.)
- `SlackEventReceivedEvent::$event` and `SlackInteractionReceivedEvent::$payload` are raw Slack arrays; parse them in
  the listener, not in the domain.
- The bundle requires FormKit and UiKit even if you only use the API client and the ingress.
