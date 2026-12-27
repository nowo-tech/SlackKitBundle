<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\DependencyInjection;

use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

use function array_filter;
use function array_keys;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function trim;

/**
 * `nowo_slack_kit` configuration tree (contract §14, REQ-SF-006: strict, safe defaults).
 */
final class Configuration implements ConfigurationInterface
{
    /** Extension alias. */
    public const ALIAS = 'nowo_slack_kit';

    /**
     * Builds the tree.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder(self::ALIAS);
        $root = $tree->getRootNode();

        $root
            ->children()
                ->scalarNode('default_locale')->defaultValue('en')->cannotBeEmpty()->info('Locale of Slack-side texts when the account has none.')->end()
                ->arrayNode('runtime_settings')
                    ->info('1.10 (REQ-RUNTIME-004): where the runtime settings (default_locale, api.*, rate_limit.*, channels.cache_ttl / max_pages) come from. Env-only: compile-time wiring.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('source')
                            ->info('config = bundle configuration and env, the 1.9 behaviour; instance_settings = the "slack_kit" section of nowo-tech/instance-settings-bundle over the bundle configuration. A host can also alias SlackKitConfigProviderInterface to its own provider.')
                            ->values(['config', 'instance_settings'])
                            ->defaultValue('config')
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('http_client')
                    ->defaultNull()
                    ->info('1.12: service id of the HttpClient of the Slack Web API calls (https://slack.com/api/, bot token in the Authorization header). null = the framework http_client. Incoming webhooks, response_url replies and the OAuth exchange always use the logger-free nowo_slack_kit.webhook_http_client (their URL or body is a secret). The bundle still sets its own URL, max_redirects 0, timeouts, TLS verification and response cap on every call. The client must not log the Authorization header or bodies, and must not use retry_failed. Compile-time only.')
                    ->validate()->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim(ltrim($v, '@')) === ''))->thenInvalid('http_client must be null or a service id.')->end()
                ->end()
                ->arrayNode('api')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->floatNode('timeout')->defaultValue(5.0)->min(1.0)->max(30.0)->info('Idle timeout of Slack calls (REQ-RUNTIME-001).')->end()
                        ->floatNode('max_duration')->defaultValue(10.0)->min(1.0)->max(30.0)->info('Total duration cap of a Slack call.')->end()
                        ->integerNode('max_response_bytes')->defaultValue(1_048_576)->min(65_536)->max(8_388_608)->end()
                    ->end()
                ->end()
                ->scalarNode('default_app')->defaultValue(SlackInstallationKey::DEFAULT_APP)
                    ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(SlackInstallationKey::APP_PATTERN, $v) !== 1)->thenInvalid('default_app must match ^[a-z0-9_]{1,32}$.')->end()
                ->end()
                ->arrayNode('apps')
                    ->info('Slack apps by name (REQ-CFG-001). Secrets only as %env()% placeholders.')
                    ->useAttributeAsKey('name')
                    ->defaultValue([SlackInstallationKey::DEFAULT_APP => ['app_id' => null, 'signing_secret' => null, 'client_id' => null, 'client_secret' => null]])
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('app_id')->defaultNull()->info('When set, api_app_id of every request must match (unless the installation records its own app id). Required for "Add to Slack". For the default app, an app id, client id and client secret saved together in the Slack settings section replace these three values.')->end()
                            ->scalarNode('signing_secret')->defaultNull()->info('%env(SLACK_SIGNING_SECRET)% or null (read from the installation store).')->end()
                            ->scalarNode('client_id')->defaultNull()->info('OAuth client id of an app distributed with "Add to Slack" (installations.oauth).')->end()
                            ->scalarNode('client_secret')->defaultNull()->info('%env(SLACK_CLIENT_SECRET)% only: OAuth client secret of the app. For the default app, an app id, client id and client secret saved together in the Slack settings section replace these three values.')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('credentials')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')->defaultValue('instance_settings')->cannotBeEmpty()->info('instance_settings | memory (tests and demos only, never in production: refused outside kernel.debug and the test env) | <service id implementing SlackInstallationStoreInterface>.')->end()
                        ->scalarNode('settings_section')->defaultValue('slack')->cannotBeEmpty()
                            ->info('Section name of the instance_settings store (default slack). With a host store service: true keeps the InstanceSettings Slack section (named slack) and Test connection as its default installation (1.8; requires nowo-tech/instance-settings-bundle); false or a name: no section (unchanged).')
                            ->beforeNormalization()->ifTrue(static fn (mixed $v): bool => $v === false)->then(static fn (): string => 'slack')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('installations')
                    ->info('Several workspaces (spec 237): owner-scope bindings and "Add to Slack".')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('binding_store')->defaultNull()->info('Service id implementing SlackInstallationBindingStoreInterface, or memory (tests and demos only).')->end()
                        ->booleanNode('own_app_actors')->defaultFalse()->info('Resolve actors for clicks verified with an installation own-app secret. Whoever holds that secret can sign clicks as any linked member of the workspace: pair it with actor_filter.')->end()
                        ->scalarNode('actor_filter')->defaultNull()->info('Service id implementing SlackActorFilterInterface: the last word on which linked account may act for a click on an installation.')->end()
                        ->arrayNode('oauth')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultFalse()->info('Mount "Add to Slack" (needs a multi-installation credentials.store, binding_store, authorizer, and apps.<name> app_id, client_id and client_secret).')->end()
                                ->scalarNode('authorizer')->defaultNull()->info('Service id implementing SlackInstallAuthorizerInterface: who may install for a scope.')->end()
                                ->scalarNode('account_resolver')->defaultNull()->info('Service id implementing SlackAccountResolverInterface (default: linking.account_resolver).')->end()
                                ->arrayNode('scopes')
                                    ->info('Required bot scopes; a grant without one of them is refused.')
                                    ->scalarPrototype()
                                        ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[a-z][a-z0-9_.:]{0,63}$/', $v) !== 1)->thenInvalid('Invalid Slack scope %s.')->end()
                                    ->end()
                                    ->defaultValue(['chat:write', 'channels:read', 'groups:read', 'users:read'])
                                ->end()
                                ->arrayNode('optional_scopes')
                                    ->info('Bot scopes requested but not required (chat:write.public, users:read.email…).')
                                    ->scalarPrototype()
                                        ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[a-z][a-z0-9_.:]{0,63}$/', $v) !== 1)->thenInvalid('Invalid Slack scope %s.')->end()
                                    ->end()
                                ->end()
                                ->integerNode('state_ttl')->defaultValue(600)->min(60)->max(600)->info('Lifetime of the install state, in seconds (at most 10 minutes).')->end()
                                ->scalarNode('return_route')->defaultNull()->info('Route the install flow ends on (null: /).')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ingress')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('prefix')->defaultValue('/slack')->cannotBeEmpty()->end()
                        ->scalarNode('interactions_path')->defaultNull()->info('Full path override, e.g. /hooks/slack/interactions.')->end()
                        ->scalarNode('events_path')->defaultNull()->end()
                        ->booleanNode('events_enabled')->defaultFalse()->end()
                        ->integerNode('max_body_bytes')->defaultValue(1_048_576)->min(16_384)->max(4_194_304)->end()
                        ->integerNode('max_skew_seconds')->defaultValue(300)->min(30)->max(300)->end()
                        ->scalarNode('replay_lock_factory')->defaultValue('lock.factory')->cannotBeEmpty()->info('symfony/lock LockFactory service of the atomic replay memory; use a Redis or DBAL store in production (local stores fail the build outside debug and test).')->end()
                        ->integerNode('max_secret_candidates')->defaultValue(2)->min(1)->max(5)->end()
                        ->scalarNode('signing_secret_resolver')->defaultNull()->info('Service id implementing SigningSecretResolverInterface.')->end()
                        ->booleanNode('resolver_actors')->defaultFalse()->info('Resolve actors for clicks verified with a host secret bound to the click workspace (ResolvedSigningSecret). Trusts every holder of every such secret.')->end()
                        ->scalarNode('link_unfurl_resolver')->defaultNull()->info('Service id implementing SlackLinkUnfurlResolverInterface: unfurls link_shared events (1.11, requires events_enabled). Off when null.')->end()
                        ->booleanNode('async')->defaultFalse()->info('Dispatch Events API callbacks to Messenger (requires symfony/messenger).')->end()
                        ->scalarNode('transport')->defaultValue('async')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->arrayNode('interactions')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('value_ttl')->defaultValue('P30D')->info('Lifetime of signed button values (ISO-8601 duration).')
                            ->validate()->ifTrue(static fn (mixed $v): bool => !self::isDuration($v))->thenInvalid('value_ttl must be an ISO-8601 duration such as P30D.')->end()
                        ->end()
                        ->arrayNode('previous_secrets')->info('Earlier kernel.secret values (%env()% only): verify-only keys after a rotation.')->scalarPrototype()->end()->end()
                        ->scalarNode('legacy_value_key')->defaultNull()->info('Key of the action name in legacy unsigned JSON values (Beacon: a).')->end()
                        ->arrayNode('legacy_action_map')->useAttributeAsKey('name')->scalarPrototype()->end()->end()
                        ->scalarNode('legacy_until')->defaultNull()->info('Strict ISO-8601 UTC instant (2026-12-05T00:00:00Z) or %env()%; legacy values are refused from then on. Anything else disables legacy mode.')->end()
                    ->end()
                ->end()
                ->arrayNode('linking')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('identity_store')->defaultNull()->info('Service id implementing SlackIdentityStoreInterface.')->end()
                        ->scalarNode('account_resolver')->defaultNull()->info('Service id implementing SlackAccountResolverInterface.')->end()
                        ->scalarNode('claim_ttl')->defaultValue('PT24H')
                            ->validate()->ifTrue(static fn (mixed $v): bool => !self::isDuration($v))->thenInvalid('claim_ttl must be an ISO-8601 duration.')->end()
                        ->end()
                        ->scalarNode('confirmation_ttl')->defaultValue('PT24H')
                            ->validate()->ifTrue(static fn (mixed $v): bool => !self::isDuration($v))->thenInvalid('confirmation_ttl must be an ISO-8601 duration.')->end()
                        ->end()
                        ->booleanNode('email_lookup')->defaultFalse()->end()
                        ->scalarNode('return_route')->defaultNull()->info('Route the account link actions redirect to (null: /).')->end()
                        ->scalarNode('rate_limiter_cache_pool')->defaultValue('cache.app')->cannotBeEmpty()
                            ->info('Cache pool service id that stores the linking limiter counters (for example cache.rate_limiter, or a persistent pool in tests).')
                            ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || ltrim($v, '@') === '')->thenInvalid('rate_limiter_cache_pool must be a cache pool service id.')->end()
                        ->end()
                        ->append($this->limit('claim_per_account', 10, '1 hour'))
                        ->append($this->limit('email_lookup_per_account', 5, '1 hour'))
                        ->append($this->limit('confirmation_per_account', 3, '1 hour'))
                        ->append($this->limit('confirmation_per_target', 3, '1 hour'))
                        ->arrayNode('from_click')
                            ->info('1.4 (spec 237): several identities per account, linked from a click in Slack. Needs linking.identity_store implementing SlackIdentityLinksInterface.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultFalse()->end()
                                ->scalarNode('email_checker')->defaultNull()->info('Service id implementing SlackVerifiedEmailCheckerInterface (required when enabled).')->end()
                                ->integerNode('ttl')->defaultValue(600)->min(60)->max(600)->info('Lifetime of the signed link, in seconds (at most 10 minutes).')->end()
                                ->scalarNode('manage_route')->defaultNull()->info('Route of the host page that lists and unlinks identities (the "not you? Unlink" link of the DM, and where the actions end).')->end()
                                ->scalarNode('layout')->defaultNull()->info('UiKit layout of the confirm page (null: nowo_ui_layout.admin).')->end()
                                ->booleanNode('allow_http')->defaultFalse()->info('Allow http:// link URLs in Slack messages (development and tests only).')->end()
                                ->append($this->limit('rate_limit', 10, '1 hour'))
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('test_connection')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->append($this->limit('rate_limit', 5, '1 minute'))
                    ->end()
                ->end()
                ->arrayNode('rate_limit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_retry_after')->defaultValue(300)->min(1)->max(3600)->end()
                        ->integerNode('max_attempts')->defaultValue(3)->min(1)->max(20)->info('Deliveries of a rate-limited Messenger message before the retry middleware gives up.')->end()
                    ->end()
                ->end()
                ->arrayNode('channels')
                    ->info('Channel picker of bound workspaces (1.9, SlackChannelDirectoryInterface; needs installations.binding_store).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('cache_ttl')->defaultValue(120)->min(0)->max(3600)->info('Seconds a workspace channel list stays cached per owner scope; 0 disables the cache.')->end()
                        ->integerNode('max_pages')->defaultValue(10)->min(1)->max(50)->info('conversations.list pages (200 channels each) read at most per list.')->end()
                        ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->info('Cache pool service id of the channel lists (shared between workers).')->end()
                    ->end()
                ->end()
                ->arrayNode('health')
                    ->info('1.14 (nowo-tech/credential-health-contract): the credential health reporter (tag nowo.credential_health_reporter) and the outcome of the Web API calls per credential.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->info('Register the reporter and record call outcomes (Q-CH-10: on by default; a host without a collector never calls it).')->end()
                        ->scalarNode('connection')->defaultNull()
                            ->info('DBAL connection service id of the outcome table. null = doctrine.dbal.default_connection when it exists, else outcomes are not recorded (reports keep the configuration state). An explicit id that does not exist fails the build.')
                            ->validate()->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim(ltrim($v, '@')) === ''))->thenInvalid('health.connection must be null or a service id.')->end()
                        ->end()
                        ->scalarNode('table')->defaultValue(DbalCredentialHealthStore::DEFAULT_TABLE)->info('Outcome table name.')
                            ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(DbalCredentialHealthStore::TABLE_PATTERN, $v) !== 1)->thenInvalid('health.table must match ^[a-z][a-z0-9_]{0,62}$.')->end()
                        ->end()
                        ->scalarNode('manage_route')->defaultNull()
                            ->info('Route name of the page where a person fixes a Slack credential (reports\' manageRoute). null = nowo_instance_settings_section with section=<Slack section> when the Slack settings section is registered, else none.')
                            ->validate()->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match(CredentialHealthReport::ROUTE_PATTERN, $v) !== 1))->thenInvalid('health.manage_route must be null or a route name.')->end()
                        ->end()
                        ->arrayNode('manage_route_parameters')
                            ->info('Scalar parameters of health.manage_route (no secret, no person id).')
                            ->useAttributeAsKey('name')
                            ->scalarPrototype()
                                ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) && !is_int($v))->thenInvalid('health.manage_route_parameters values must be strings or integers.')->end()
                            ->end()
                            ->validate()->ifTrue(static fn (mixed $v): bool => is_array($v) && array_filter(array_keys($v), static fn (int|string $k): bool => preg_match(CredentialHealthReport::KEY_PATTERN, (string) $k) !== 1 || preg_match('/^[0-9]+$/', (string) $k) === 1) !== [])->thenInvalid('health.manage_route_parameters names must match ^[a-z0-9][a-z0-9_.:-]{0,63}$ and not be integers.')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('notifier')
                    ->addDefaultsIfNotSet()
                    ->children()->booleanNode('enabled')->defaultFalse()->end()->end()
                ->end()
                ->arrayNode('ui')
                    ->addDefaultsIfNotSet()
                    ->children()->scalarNode('prefix')->defaultValue('/slack-kit')->cannotBeEmpty()->end()->end()
                ->end()
            ->end();

        return $tree;
    }

    /**
     * Whether the value is an ISO-8601 duration.
     */
    public static function isDuration(mixed $value): bool
    {
        return is_string($value) && preg_match('/^P(?!$)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', trim($value)) === 1;
    }

    private function limit(string $name, int $limit, string $interval): ArrayNodeDefinition
    {
        $node = (new TreeBuilder($name))->getRootNode();
        $node->addDefaultsIfNotSet()
            ->children()
                ->integerNode('limit')->defaultValue($limit)->min(1)->end()
                ->scalarNode('interval')->defaultValue($interval)->cannotBeEmpty()->end()
            ->end();

        return $node;
    }
}
