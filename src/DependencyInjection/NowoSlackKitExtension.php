<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\DependencyInjection;

use DateInterval;
use DateTimeImmutable;
use LogicException;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Security\InstanceSettingsAccessCheckerInterface;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SlackKitBundle\Api\ApiPolicy;
use Nowo\SlackKitBundle\Api\ClientMemory;
use Nowo\SlackKitBundle\Api\IncomingWebhookClient;
use Nowo\SlackKitBundle\Api\IncomingWebhookClientInterface;
use Nowo\SlackKitBundle\Api\ResponseUrlClient;
use Nowo\SlackKitBundle\Api\ResponseUrlClientInterface;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\Api\SlackApiClientInterface;
use Nowo\SlackKitBundle\Api\SlackChannelListerInterface;
use Nowo\SlackKitBundle\Api\SlackUserDirectoryInterface;
use Nowo\SlackKitBundle\Channel\SlackChannelDirectory;
use Nowo\SlackKitBundle\Channel\SlackChannelDirectoryInterface;
use Nowo\SlackKitBundle\Controller\AccountLinkController;
use Nowo\SlackKitBundle\Controller\ClickLinkController;
use Nowo\SlackKitBundle\Controller\TestConnectionController;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationBindingStore;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStore;
use Nowo\SlackKitBundle\Credentials\InMemoryInstallationStoreBoundaryListener;
use Nowo\SlackKitBundle\Credentials\InstanceSettingsInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackAppRegistry;
use Nowo\SlackKitBundle\Credentials\SlackInstallationBindingStoreInterface;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\DependencyInjection\Compiler\CredentialHealthStorePass;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Health\CredentialHealthSettingsListener;
use Nowo\SlackKitBundle\Health\CredentialHealthStoreInterface;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Health\NullCredentialHealthStore;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Ingress\EventsHandler;
use Nowo\SlackKitBundle\Ingress\IngressController;
use Nowo\SlackKitBundle\Ingress\ReplayGuard;
use Nowo\SlackKitBundle\Ingress\SignatureVerifier;
use Nowo\SlackKitBundle\Install\InstallController;
use Nowo\SlackKitBundle\Install\InstallStateStore;
use Nowo\SlackKitBundle\Install\SlackInstallAuthorizerInterface;
use Nowo\SlackKitBundle\Install\SlackOAuthClient;
use Nowo\SlackKitBundle\Install\SlackOAuthClientInterface;
use Nowo\SlackKitBundle\Interaction\ActorResolver;
use Nowo\SlackKitBundle\Interaction\AsSlackActionHandler;
use Nowo\SlackKitBundle\Interaction\ButtonValueCodec;
use Nowo\SlackKitBundle\Interaction\ButtonValueCodecInterface;
use Nowo\SlackKitBundle\Interaction\InteractionRouter;
use Nowo\SlackKitBundle\Interaction\LegacyValuePolicy;
use Nowo\SlackKitBundle\Interaction\ReplyDispatcher;
use Nowo\SlackKitBundle\Linking\AccountLinker;
use Nowo\SlackKitBundle\Linking\AccountLinkerInterface;
use Nowo\SlackKitBundle\Linking\ClickLinker;
use Nowo\SlackKitBundle\Linking\ClickLinkerInterface;
use Nowo\SlackKitBundle\Linking\ClickLinkSigner;
use Nowo\SlackKitBundle\Linking\ConfirmLinkHandler;
use Nowo\SlackKitBundle\Linking\SlackAccountResolverInterface;
use Nowo\SlackKitBundle\Linking\SlackIdentityStoreInterface;
use Nowo\SlackKitBundle\Messenger\RateLimitRetryMiddleware;
use Nowo\SlackKitBundle\Notifier\SlackKitTransportFactory;
use Nowo\SlackKitBundle\NowoSlackKitBundle;
use Nowo\SlackKitBundle\Routing\SlackKitRouteLoader;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\ConfiguredSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\InstanceSettingsSlackKitConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackKitConfig;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackKitRuntimeSettingsSection;
use Nowo\SlackKitBundle\Settings\SlackKitSettings;
use Nowo\SlackKitBundle\Settings\SlackSettingsNoticeProviderInterface;
use Nowo\SlackKitBundle\Settings\SlackSettingsSection;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;
use Nowo\SlackKitBundle\Twig\SlackKitTwigExtension;
use Nowo\SlackKitBundle\Unfurl\LinkUnfurler;
use Nowo\SlackKitBundle\Unfurl\SlackUnfurlApiInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Transport\TransportFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_values;
use function class_exists;
use function in_array;
use function interface_exists;
use function is_bool;
use function is_string;
use function ltrim;
use function sprintf;
use function str_contains;
use function trim;

/**
 * Loads `nowo_slack_kit`: credentials store, Web API client, signed ingress, button-value codec, interactions router,
 * account linking, settings section, routes, Twig, and the optional Notifier transport and Messenger middleware.
 */
final class NowoSlackKitExtension extends Extension implements PrependExtensionInterface
{
    /** Service id of the rate-limit retry middleware. */
    public const RETRY_MIDDLEWARE = 'nowo_slack_kit.messenger.rate_limit_retry';

    /** Service id of the logger-free HttpClient of incoming webhooks. */
    public const WEBHOOK_HTTP_CLIENT = 'nowo_slack_kit.webhook_http_client';

    /** Service id of the button key. */
    public const BUTTON_KEY = 'nowo_slack_kit.button_key';

    /** Default credential health manage route (1.14): the Instance Settings section page (parameter `section`). */
    public const SETTINGS_ROUTE = 'nowo_instance_settings_section';

    /** Name of the InstanceSettings section a host store keeps with `credentials.settings_section: true`. */
    public const HOST_SECTION = 'slack';

    /**
     * @param string $instanceSettingsInterface InstanceSettings interface (overridable in tests)
     * @param string $messageBusInterface Messenger bus interface (overridable in tests)
     * @param string $notifierFactoryInterface Notifier transport factory interface (overridable in tests)
     */
    public function __construct(
        private readonly string $instanceSettingsInterface = InstanceSettingsInterface::class,
        private readonly string $messageBusInterface = MessageBusInterface::class,
        private readonly string $notifierFactoryInterface = TransportFactoryInterface::class,
    ) {
    }

    /**
     * `nowo_slack_kit`.
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Registers the `@NowoSlackKitBundle` Twig namespace (REQ-TWIG-002).
     */
    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('twig')) {
            $container->prependExtensionConfig('twig', ['paths' => [__DIR__ . '/../Resources/views' => 'NowoSlackKitBundle']]);
        }
    }

    /**
     * Registers the services from the processed configuration.
     *
     * @param array<array<string, mixed>> $configs raw configuration blocks
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{default_locale: string, runtime_settings: array{source: string}, http_client: string|null, api: array{timeout: float, max_duration: float, max_response_bytes: int}, default_app: string, apps: array<string, array{app_id: string|null, signing_secret: string|null, client_id: string|null, client_secret: string|null}>, credentials: array{store: string, settings_section: string|true}, installations: array{binding_store: string|null, own_app_actors: bool, actor_filter: string|null, oauth: array{enabled: bool, authorizer: string|null, account_resolver: string|null, scopes: list<string>, optional_scopes: list<string>, state_ttl: int, return_route: string|null}}, ingress: array{enabled: bool, prefix: string, interactions_path: string|null, events_path: string|null, events_enabled: bool, max_body_bytes: int, max_skew_seconds: int, replay_lock_factory: string, max_secret_candidates: int, signing_secret_resolver: string|null, resolver_actors: bool, link_unfurl_resolver: string|null, async: bool, transport: string}, interactions: array{value_ttl: string, previous_secrets: list<string>, legacy_value_key: string|null, legacy_action_map: array<string, string>, legacy_until: string|null}, linking: array{enabled: bool, identity_store: string|null, account_resolver: string|null, claim_ttl: string, confirmation_ttl: string, email_lookup: bool, return_route: string|null, rate_limiter_cache_pool: string, claim_per_account: array{limit: int, interval: string}, email_lookup_per_account: array{limit: int, interval: string}, confirmation_per_account: array{limit: int, interval: string}, confirmation_per_target: array{limit: int, interval: string}, from_click: array{enabled: bool, email_checker: string|null, ttl: int, manage_route: string|null, layout: string|null, allow_http: bool, rate_limit: array{limit: int, interval: string}}}, test_connection: array{enabled: bool, rate_limit: array{limit: int, interval: string}}, rate_limit: array{max_retry_after: int, max_attempts: int}, channels: array{cache_ttl: int, max_pages: int, cache_pool: string}, health: array{enabled: bool, connection: string|null, table: string, manage_route: string|null, manage_route_parameters: array<string, int|string>}, notifier: array{enabled: bool}, ui: array{prefix: string}} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);
        $this->assertLiteralBooleans($config);
        $this->assertSecretsFromEnvironment($container, $config);
        if (!isset($config['apps'][$config['default_app']])) {
            throw new InvalidConfigurationException(sprintf('nowo_slack_kit.default_app "%s" is not a key of nowo_slack_kit.apps.', $config['default_app']));
        }

        $container->registerAttributeForAutoconfiguration(AsSlackActionHandler::class, static function (ChildDefinition $definition, AsSlackActionHandler $attribute): void {
            $definition->addTag(NowoSlackKitBundle::HANDLER_TAG, ['action' => $attribute->action, 'requires_actor' => $attribute->requiresActor]);
        });
        $container->registerForAutoconfiguration(SlackSettingsNoticeProviderInterface::class)->addTag(NowoSlackKitBundle::NOTICE_TAG);

        $this->registerConfigProvider($container, $config);
        $instanceSettings = $this->registerStore($container, $config['credentials'], $config['default_app']);
        $hostSection      = $this->registerHostSection($container, $config['credentials'], $config['default_app']);
        $bindings         = $this->registerBindings($container, $config['installations']['binding_store']);
        $this->registerBoundaries($container);
        $this->registerAppConfig($container, $config, $instanceSettings || $hostSection, $hostSection);
        $health = $this->registerHealth($container, $config, $instanceSettings || $hostSection ? ($hostSection ? self::HOST_SECTION : (string) $config['credentials']['settings_section']) : null);
        $this->registerClient($container, $config, $health);
        if ($bindings) {
            $this->registerChannelDirectory($container, $config['channels']);
        }
        $this->registerInteractions($container, $config);
        $ingress = $this->registerIngress($container, $config, $bindings);
        $this->registerLinking($container, $config);
        $clickLink = $this->registerClickLinking($container, $config);
        $install   = $this->registerInstall($container, $config, $instanceSettings, $bindings);
        if ($health) {
            // 1.14 (audit ZRB-M2, L6): revocation events and the OAuth exchange feed the credential health recorder.
            foreach ([EventsHandler::class => 5, InstallController::class => 16] as $service => $index) {
                if ($container->hasDefinition($service)) {
                    $container->getDefinition($service)->setArgument($index, new Reference(CredentialHealthRecorder::class));
                }
            }
        }
        $testConnection = ($instanceSettings || $hostSection) && $config['test_connection']['enabled'];
        $this->registerSettings($container, $config, $instanceSettings || $hostSection, $testConnection, $ingress['enabled'] ? IngressController::INTERACTIONS_ROUTE : null, $hostSection);

        $container->setDefinition(SlackKitRouteLoader::class, (new Definition(SlackKitRouteLoader::class, [
            $ingress,
            $config['ui']['prefix'],
            $testConnection,
            $config['linking']['enabled'],
            null,
            $install !== null,
            $clickLink,
        ]))->addTag('routing.loader'));

        $container->setDefinition(SlackKitTwigExtension::class, (new Definition(SlackKitTwigExtension::class, [
            new Reference('router'),
            $config['linking']['enabled'] ? new Reference(AccountLinkerInterface::class) : null,
            $config['linking']['enabled'] ? new Reference((string) $config['linking']['account_resolver']) : null,
            new Reference('form.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(CsrfOnlyFormFactory::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $install !== null ? new Reference(SlackAppRegistry::class) : null,
            $install !== null ? new Reference($install['authorizer']) : null,
            $install !== null ? new Reference($install['account_resolver']) : null,
            $clickLink ? new Reference(ClickLinkerInterface::class) : null,
        ]))->addTag('twig.extension'));

        if ($config['notifier']['enabled']) {
            if (!interface_exists($this->notifierFactoryInterface)) {
                throw new LogicException('NowoSlackKitBundle: nowo_slack_kit.notifier.enabled requires symfony/notifier.');
            }
            $container->setDefinition(SlackKitTransportFactory::class, (new Definition(SlackKitTransportFactory::class, [new Reference(SlackApiClientInterface::class), $config['default_app']]))
                ->addTag('chatter.transport_factory'));
        }
        if (interface_exists($this->messageBusInterface)) {
            $container->setDefinition(self::RETRY_MIDDLEWARE, new Definition(RateLimitRetryMiddleware::class, [$config['rate_limit']['max_attempts'], new Reference(SlackKitConfigProviderInterface::class)]));
        }
    }

    /**
     * 1.10 (REQ-RUNTIME-004): the settings port. {@see ConfiguredSlackKitConfigProvider} reads the processed
     * configuration (an `%env()%` value is resolved at runtime, never decided here); with
     * `runtime_settings.source: instance_settings` the Instance Settings provider and its `slack_kit` section are
     * registered on top of it. The alias is set here, so a host alias in its own services wins.
     *
     * @param array<string, mixed> $config
     */
    private function registerConfigProvider(ContainerBuilder $container, array $config): void
    {
        /* @var array{default_locale: string, runtime_settings: array{source: string}, credentials: array{settings_section: string|true}, api: array{timeout: float, max_duration: float, max_response_bytes: int}, rate_limit: array{max_retry_after: int, max_attempts: int}, channels: array{cache_ttl: int, max_pages: int}} $config */
        $container->setDefinition(ConfiguredSlackKitConfigProvider::class, new Definition(ConfiguredSlackKitConfigProvider::class, [
            $config['default_locale'],
            $config['api']['timeout'],
            $config['api']['max_duration'],
            $config['api']['max_response_bytes'],
            $config['rate_limit']['max_retry_after'],
            $config['rate_limit']['max_attempts'],
            $config['channels']['cache_ttl'],
            $config['channels']['max_pages'],
        ]));
        $default = ConfiguredSlackKitConfigProvider::class;
        if ($config['runtime_settings']['source'] === 'instance_settings') {
            if (!interface_exists($this->instanceSettingsInterface)) {
                throw new InvalidConfigurationException('nowo_slack_kit.runtime_settings.source is "instance_settings", but nowo-tech/instance-settings-bundle is not installed. Install and enable it, or use source "config".');
            }
            if ($config['credentials']['settings_section'] === SlackKitSettings::SECTION) {
                // Audit ZJP-I1: the credentials section and the runtime settings section would share one name.
                throw new InvalidConfigurationException(sprintf('nowo_slack_kit.credentials.settings_section cannot be "%s" with runtime_settings.source: instance_settings: that name is the runtime settings section. Choose another section name.', SlackKitSettings::SECTION));
            }
            $container->setDefinition(InstanceSettingsSlackKitConfigProvider::class, (new Definition(InstanceSettingsSlackKitConfigProvider::class, [
                new Reference(InstanceSettingsInterface::class),
                new Reference(ConfiguredSlackKitConfigProvider::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))->addTag('monolog.logger', ['channel' => 'slack']));
            $container->setDefinition(SlackKitRuntimeSettingsSection::class, (new Definition(SlackKitRuntimeSettingsSection::class))->addTag(NowoInstanceSettingsBundle::SECTION_TAG));
            $default = InstanceSettingsSlackKitConfigProvider::class;
        }
        $container->setAlias(SlackKitConfigProviderInterface::class, $default)->setPublic(true);
    }

    /**
     * @param array{store: string, settings_section: string|true} $credentials
     *
     * @return bool whether the InstanceSettings store is used
     */
    private function registerStore(ContainerBuilder $container, array $credentials, string $defaultApp): bool
    {
        $store = $credentials['store'];
        if ($store === 'instance_settings') {
            if (!interface_exists($this->instanceSettingsInterface)) {
                throw new LogicException('NowoSlackKitBundle: credentials.store: instance_settings requires nowo-tech/instance-settings-bundle (or set credentials.store to your SlackInstallationStoreInterface service).');
            }
            $container->setDefinition(InstanceSettingsInstallationStore::class, new Definition(InstanceSettingsInstallationStore::class, [
                new Reference(InstanceSettingsInterface::class),
                $credentials['settings_section'] === true ? self::HOST_SECTION : $credentials['settings_section'],
                $defaultApp,
            ]));
            $container->setAlias(SlackInstallationStoreInterface::class, InstanceSettingsInstallationStore::class)->setPublic(true);

            return true;
        }
        if ($store === 'memory') {
            // Tests and demos only: installations live in the worker's memory and are restored at every boundary.
            $this->assertTestOnly($container, 'credentials.store: memory');
            $container->setDefinition(InMemoryInstallationStore::class, (new Definition(InMemoryInstallationStore::class))->addTag('kernel.reset', ['method' => 'reset']));
            $container->setAlias(SlackInstallationStoreInterface::class, InMemoryInstallationStore::class)->setPublic(true);

            return false;
        }
        $container->setAlias(SlackInstallationStoreInterface::class, $store)->setPublic(true);

        return false;
    }

    /**
     * `credentials.settings_section: true` with a host store service (1.8): the Slack section stays and
     * {@see SlackSettingsSectionInstallation} reads it for the host store. Refused with the bundle's own stores and
     * without InstanceSettingsBundle.
     *
     * @param array{store: string, settings_section: string|true} $credentials
     *
     * @return bool whether the host store keeps the settings section
     */
    private function registerHostSection(ContainerBuilder $container, array $credentials, string $defaultApp): bool
    {
        if ($credentials['settings_section'] !== true) {
            return false;
        }
        if ($credentials['store'] === 'instance_settings' || $credentials['store'] === 'memory') {
            throw new InvalidConfigurationException(sprintf('nowo_slack_kit.credentials.settings_section: true is for a host credentials.store service; the %s store %s. Set settings_section to a section name, or point credentials.store at your SlackInstallationStoreInterface service.', $credentials['store'], $credentials['store'] === 'memory' ? 'has no settings section' : 'always has the section (its name is settings_section)'));
        }
        if (!interface_exists($this->instanceSettingsInterface)) {
            throw new LogicException('NowoSlackKitBundle: credentials.settings_section: true requires nowo-tech/instance-settings-bundle (composer require nowo-tech/instance-settings-bundle), or set it to false.');
        }
        $container->setDefinition(SlackSettingsSectionInstallation::class, (new Definition(SlackSettingsSectionInstallation::class, [
            new Reference(InstanceSettingsInterface::class),
            self::HOST_SECTION,
            $defaultApp,
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'slack']));

        return true;
    }

    /**
     * Refuses an in-memory store outside kernel.debug and the test env.
     */
    private function assertTestOnly(ContainerBuilder $container, string $what): void
    {
        if ($container->hasParameter('kernel.debug') && $container->getParameter('kernel.debug') === false
            && $container->hasParameter('kernel.environment') && $container->getParameter('kernel.environment') !== 'test') {
            throw new LogicException(sprintf('NowoSlackKitBundle: %s is for tests and demos only, never in production (refused outside kernel.debug and the test env). Use your own store service.', $what));
        }
    }

    /**
     * `installations.binding_store`: null, `memory` (tests and demos) or a service id.
     *
     * @return bool whether a binding store is registered
     */
    private function registerBindings(ContainerBuilder $container, ?string $store): bool
    {
        if ($store === null) {
            return false;
        }
        if ($store === 'memory') {
            $this->assertTestOnly($container, 'installations.binding_store: memory');
            $container->setDefinition(InMemoryInstallationBindingStore::class, (new Definition(InMemoryInstallationBindingStore::class))->addTag('kernel.reset', ['method' => 'reset']));
            $container->setAlias(SlackInstallationBindingStoreInterface::class, InMemoryInstallationBindingStore::class)->setPublic(true);

            return true;
        }
        $container->setAlias(SlackInstallationBindingStoreInterface::class, $store)->setPublic(true);

        return true;
    }

    /**
     * REQ-RUNTIME-002: the in-memory stores go back to their initial state at the request / message / console
     * boundaries too. A lazy iterator of IGNORE_ON_UNINITIALIZED references: a boundary never builds a store.
     */
    private function registerBoundaries(ContainerBuilder $container): void
    {
        $stores = [];
        foreach ([InMemoryInstallationStore::class, InMemoryInstallationBindingStore::class] as $id) {
            if ($container->hasDefinition($id)) {
                $stores[] = new Reference($id, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
            }
        }
        if ($stores === []) {
            return;
        }
        $container->setDefinition(InMemoryInstallationStoreBoundaryListener::class, (new Definition(InMemoryInstallationStoreBoundaryListener::class, [
            new IteratorArgument($stores),
        ]))->addTag('kernel.event_subscriber'));
    }

    /**
     * "Add to Slack" (`installations.oauth`).
     *
     * @param array<string, mixed> $config
     *
     * @return array{authorizer: string, account_resolver: string}|null the authoriser and account resolver ids, or
     *                                                                  null when the flow is off
     */
    private function registerInstall(ContainerBuilder $container, array $config, bool $instanceSettings, bool $bindings): ?array
    {
        /** @var array{default_app: string, linking: array{account_resolver: string|null}, ingress: array{replay_lock_factory: string}, installations: array{oauth: array{enabled: bool, authorizer: string|null, account_resolver: string|null, scopes: list<string>, optional_scopes: list<string>, state_ttl: int, return_route: string|null}}} $config */
        $oauth = $config['installations']['oauth'];
        if (!$oauth['enabled']) {
            return null;
        }
        $accounts = $oauth['account_resolver'] ?? $config['linking']['account_resolver'];
        if ($instanceSettings) {
            throw new InvalidConfigurationException('nowo_slack_kit.installations.oauth needs a credentials.store that keeps several installations (your SlackInstallationStoreInterface service); the instance_settings store holds one.');
        }
        if (!$bindings) {
            throw new InvalidConfigurationException('nowo_slack_kit.installations.oauth needs installations.binding_store.');
        }
        if (!is_string($oauth['authorizer']) || !is_string($accounts)) {
            throw new InvalidConfigurationException('nowo_slack_kit.installations.oauth needs installations.oauth.authorizer (SlackInstallAuthorizerInterface) and an account resolver (installations.oauth.account_resolver or linking.account_resolver).');
        }
        if ($oauth['scopes'] === []) {
            throw new InvalidConfigurationException('nowo_slack_kit.installations.oauth.scopes cannot be empty.');
        }

        $container->setAlias(SlackInstallAuthorizerInterface::class, $oauth['authorizer']);
        $container->setDefinition(SlackOAuthClient::class, new Definition(SlackOAuthClient::class, [new Reference(self::WEBHOOK_HTTP_CLIENT), new Reference(ApiPolicy::class), new Reference(SlackKitConfigProviderInterface::class)]));
        $container->setAlias(SlackOAuthClientInterface::class, SlackOAuthClient::class);
        $container->setDefinition(InstallStateStore::class, new Definition(InstallStateStore::class, [
            (new Definition(SlackSecret::class))->setFactory([InstallStateStore::class, 'deriveKey'])->setArguments(['%kernel.secret%']),
            new Reference($config['ingress']['replay_lock_factory']),
            new Reference('clock'),
            $oauth['state_ttl'],
        ]));
        $container->setDefinition(InstallController::class, (new Definition(InstallController::class, [
            new Reference(SlackAppRegistry::class),
            new Reference($oauth['authorizer']),
            new Reference($accounts),
            new Reference(InstallStateStore::class),
            new Reference(SlackOAuthClientInterface::class),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(SlackInstallationBindingStoreInterface::class),
            new Reference(CsrfOnlyFormFactory::class),
            new Reference('router'),
            new Reference('clock'),
            array_values($oauth['scopes']),
            array_values($oauth['optional_scopes']),
            $oauth['return_route'],
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setAutoconfigured(false)->setPublic(true)->addTag('controller.service_arguments')->addTag('monolog.logger', ['channel' => 'slack']));

        return ['authorizer' => $oauth['authorizer'], 'account_resolver' => $accounts];
    }

    /**
     * 1.13: the default app's credentials (`app_id`, `client_id`, `client_secret`), `db_then_env` as a unit: the Slack
     * settings section when the bundle has one (InstanceSettings store, or a host store with
     * `credentials.settings_section: true`), else the configuration only. The configured values stay `%env()%`
     * placeholders here, resolved when the service is created; the section is read on every use. The alias is set
     * here, so a host alias in its own services wins.
     *
     * @param array<string, mixed> $config
     */
    private function registerAppConfig(ContainerBuilder $container, array $config, bool $section, bool $hostSection): void
    {
        /** @var array{default_app: string, apps: array<string, array{app_id: string|null, client_id: string|null, client_secret: string|null}>, credentials: array{settings_section: string|true}} $config */
        $app = $config['apps'][$config['default_app']];
        $container->setDefinition(SlackAppConfigProvider::class, (new Definition(SlackAppConfigProvider::class, [
            $section ? new Reference(InstanceSettingsInterface::class) : null,
            $hostSection ? self::HOST_SECTION : (is_string($config['credentials']['settings_section']) ? $config['credentials']['settings_section'] : self::HOST_SECTION),
            $app['app_id'],
            $app['client_id'],
            $app['client_secret'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
        $container->setAlias(SlackAppConfigProviderInterface::class, SlackAppConfigProvider::class)->setPublic(true);
    }

    /**
     * 1.14 (credential-health-contract, Q-CH-9 / Q-CH-10): the outcome store, the recorder the Web API client feeds and
     * the reporter, autoconfigured with the contract tag. {@see CredentialHealthStorePass} picks the DBAL store when
     * the connection exists, else the null store.
     *
     * @param array<string, mixed> $config
     * @param string|null $section Slack settings section name, when the section is registered (default manage route)
     */
    private function registerHealth(ContainerBuilder $container, array $config, ?string $section): bool
    {
        /** @var array{default_app: string, health: array{enabled: bool, connection: string|null, table: string, manage_route: string|null, manage_route_parameters: array<string, int|string>}} $config */
        $health = $config['health'];
        if (!$health['enabled']) {
            return false;
        }
        $connection = $health['connection'] !== null ? ltrim($health['connection'], '@') : 'doctrine.dbal.default_connection';
        $container->setParameter(CredentialHealthStorePass::CONNECTION_PARAMETER, $connection);
        $container->setParameter(CredentialHealthStorePass::EXPLICIT_PARAMETER, $health['connection'] !== null);
        $container->setDefinition(NullCredentialHealthStore::class, new Definition(NullCredentialHealthStore::class));
        // Audit ZRB-H1: without an explicit connection, writes go through a dedicated session of the default
        // connection's database, never inside a host transaction.
        $container->setDefinition(DbalCredentialHealthStore::class, (new Definition(DbalCredentialHealthStore::class, [
            new Reference($connection),
            $health['table'],
            $health['connection'] === null,
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
        $container->setAlias(CredentialHealthStoreInterface::class, NullCredentialHealthStore::class);
        $container->setDefinition(CredentialHealthRecorder::class, (new Definition(CredentialHealthRecorder::class, [
            new Reference(CredentialHealthStoreInterface::class),
            new Reference('clock'),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));

        if ($section !== null && class_exists(SettingsChangedEvent::class)) {
            // 1.14.1 (audit ZRB-v-L3): new app credentials saved in the Slack section forget the client secret outcome.
            $container->setDefinition(CredentialHealthSettingsListener::class, (new Definition(CredentialHealthSettingsListener::class, [
                new Reference(CredentialHealthStoreInterface::class),
                $section,
                $config['default_app'],
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))->addTag('kernel.event_listener', ['event' => SettingsChangedEvent::class])->addTag('monolog.logger', ['channel' => 'slack']));
        }

        $route      = $health['manage_route'];
        $parameters = $health['manage_route_parameters'];
        if ($route === null && $section !== null) {
            $route      = self::SETTINGS_ROUTE;
            $parameters = ['section' => $section];
        }
        $container->registerForAutoconfiguration(CredentialHealthReporterInterface::class)->addTag(CredentialHealthReporterInterface::TAG);
        $container->setDefinition(SlackCredentialHealthReporter::class, (new Definition(SlackCredentialHealthReporter::class, [
            new Reference(CredentialHealthStoreInterface::class),
            new Reference(SlackAppConfigProviderInterface::class),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference('clock'),
            $config['default_app'],
            $route,
            $route !== null ? $parameters : [],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setAutoconfigured(true)->setPublic(true)->addTag('monolog.logger', ['channel' => 'slack']));

        return true;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerClient(ContainerBuilder $container, array $config, bool $health = false): void
    {
        /* @var array{default_app: string, apps: array<string, array{app_id: string|null, signing_secret: string|null}>, api: array{timeout: float, max_duration: float, max_response_bytes: int}, rate_limit: array{max_retry_after: int, max_attempts: int}} $config */
        $container->setDefinition(SlackAppRegistry::class, new Definition(SlackAppRegistry::class, [
            $config['default_app'],
            $config['apps'],
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(SlackAppConfigProviderInterface::class),
        ]));
        $container->setDefinition(ApiPolicy::class, new Definition(ApiPolicy::class, [
            $config['api']['timeout'],
            $config['api']['max_duration'],
            $config['api']['max_response_bytes'],
            $config['rate_limit']['max_retry_after'],
        ]));
        $container->setDefinition(ClientMemory::class, new Definition(ClientMemory::class, [new Reference('cache.app')]));
        // 1.12 (spec 223 E): a host client (e.g. a scoped or decorated one) for the Web API calls only (the bot token
        // travels in a header). Every call still sets its own URL, max_redirects 0, timeouts, TLS verification and
        // response cap. Webhooks, response_url and OAuth always stay on the logger-free client below (audit ZNB-M1).
        /** @var string|null $hostClient */
        $hostClient = $config['http_client'];
        $hostClient = $hostClient !== null ? ltrim($hostClient, '@') : null;
        $container->setDefinition(SlackApiClient::class, (new Definition(SlackApiClient::class, [
            new Reference($hostClient ?? 'http_client'),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(ApiPolicy::class),
            new Reference(ClientMemory::class),
            new Reference('clock'),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            SlackApiClient::USER_AGENT,
            new Reference(SlackKitConfigProviderInterface::class),
            $health ? new Reference(CredentialHealthRecorder::class) : null,
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
        $container->setAlias(SlackApiClientInterface::class, SlackApiClient::class)->setPublic(true);
        // Low-level page reader (1.9): no scope or binding check; multi-tenant hosts use SlackChannelDirectoryInterface.
        $container->setAlias(SlackChannelListerInterface::class, SlackApiClient::class)->setPublic(true);
        $container->setAlias(SlackUnfurlApiInterface::class, SlackApiClient::class)->setPublic(true);
        // Audit FS-L2: the webhook URL is a bearer secret; its client has no logger and is not traced by the profiler.
        $container->setDefinition(self::WEBHOOK_HTTP_CLIENT, (new Definition(HttpClientInterface::class))->setFactory([HttpClient::class, 'create']));
        $container->setDefinition(IncomingWebhookClient::class, (new Definition(IncomingWebhookClient::class, [
            new Reference(self::WEBHOOK_HTTP_CLIENT),
            new Reference(ApiPolicy::class),
            new Reference(SlackKitConfigProviderInterface::class),
        ]))->setPublic(true));
        $container->setAlias(IncomingWebhookClientInterface::class, IncomingWebhookClient::class)->setPublic(true);
        // Spec 237 T000c: the response_url is a credential too (same logger-free client).
        $container->setDefinition(ResponseUrlClient::class, new Definition(ResponseUrlClient::class, [
            new Reference(self::WEBHOOK_HTTP_CLIENT),
            new Reference(ApiPolicy::class),
            new Reference(SlackKitConfigProviderInterface::class),
        ]));
        $container->setAlias(ResponseUrlClientInterface::class, ResponseUrlClient::class)->setPublic(true);
    }

    /**
     * Channel picker of bound workspaces (1.9, Symfony Beacon spec 275).
     *
     * @param array{cache_ttl: int, max_pages: int, cache_pool: string} $channels
     */
    private function registerChannelDirectory(ContainerBuilder $container, array $channels): void
    {
        $container->setDefinition(SlackChannelDirectory::class, (new Definition(SlackChannelDirectory::class, [
            new Reference(SlackApiClient::class),
            new Reference(SlackInstallationBindingStoreInterface::class),
            new Reference(ltrim($channels['cache_pool'], '@')),
            new Reference('clock'),
            $channels['cache_ttl'],
            $channels['max_pages'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(SlackKitConfigProviderInterface::class),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
        $container->setAlias(SlackChannelDirectoryInterface::class, SlackChannelDirectory::class)->setPublic(true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerInteractions(ContainerBuilder $container, array $config): void
    {
        /** @var array{default_locale: string, interactions: array{value_ttl: string, previous_secrets: list<string>, legacy_value_key: string|null, legacy_action_map: array<string, string>, legacy_until: string|null}, linking: array{enabled: bool, identity_store: string|null}, installations: array{actor_filter: string|null, own_app_actors: bool}} $config */
        $interactions = $config['interactions'];
        $container->setDefinition(self::BUTTON_KEY, (new Definition())->setClass(SlackSecret::class)->setFactory([ButtonValueCodec::class, 'deriveCheckedKey'])->setArguments(['%kernel.secret%', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        $previous = [];
        foreach (array_values($interactions['previous_secrets']) as $i => $secret) {
            $id = self::BUTTON_KEY . '.previous.' . $i;
            $container->setDefinition($id, (new Definition())->setClass(SlackSecret::class)->setFactory([ButtonValueCodec::class, 'deriveKey'])->setArguments([$secret]));
            $previous[] = new Reference($id);
        }
        $container->setDefinition(ButtonValueCodec::class, (new Definition(ButtonValueCodec::class, [
            new Reference(self::BUTTON_KEY),
            $previous,
            new Reference('clock'),
            $this->seconds($interactions['value_ttl']),
        ]))->setPublic(true));
        // Documented API (1.2, DDD P2): the router and the linker use the interface id.
        $container->setAlias(ButtonValueCodecInterface::class, ButtonValueCodec::class)->setPublic(true);

        $until = null;
        if ($interactions['legacy_until'] !== null) {
            // Audit FS-L4: a strict UTC instant only (a relative string would roll forward on every boot). An
            // %env()% value is parsed at runtime by the same rule; anything else there turns legacy mode off.
            if (!$this->isEnvPlaceholder($container, $interactions['legacy_until']) && !LegacyValuePolicy::parseUntil($interactions['legacy_until']) instanceof DateTimeImmutable) {
                throw new InvalidConfigurationException('nowo_slack_kit.interactions.legacy_until must be a UTC instant such as 2026-12-05T00:00:00Z.');
            }
            $until = $interactions['legacy_until'];
        }
        if (in_array(AccountLinker::CONFIRM_ACTION, $interactions['legacy_action_map'], true)) {
            // Audit FS-I4: confirmations are bound to the claim time; unsigned ones are never accepted.
            throw new InvalidConfigurationException('nowo_slack_kit.interactions.legacy_action_map cannot map to nowo_slack_kit.link.confirm.');
        }
        $key = $interactions['legacy_value_key'];
        if ($key !== null && ($until === null || $interactions['legacy_action_map'] === [])) {
            throw new InvalidConfigurationException('nowo_slack_kit.interactions.legacy_value_key needs legacy_until and legacy_action_map (legacy mode is always time-boxed).');
        }
        $container->setParameter('nowo_slack_kit.interactions.legacy_action_map', $key !== null ? $interactions['legacy_action_map'] : []);
        $container->setDefinition(LegacyValuePolicy::class, new Definition(LegacyValuePolicy::class, [
            $key,
            $interactions['legacy_action_map'],
            $until,
            new Reference('clock'),
        ]));

        $identities = $config['linking']['enabled'] && is_string($config['linking']['identity_store']) ? new Reference($config['linking']['identity_store']) : null;
        $filter     = $config['installations']['actor_filter'];
        if ($config['installations']['own_app_actors'] && !is_string($filter)) {
            // Audit PZ-L6: without a filter, whoever holds an own-app secret could act as any linked member.
            throw new InvalidConfigurationException('nowo_slack_kit.installations.own_app_actors needs installations.actor_filter (SlackActorFilterInterface): whoever holds an own-app signing secret can sign clicks as any member of that workspace, so limit actors to the accounts of the scopes bound to the installation.');
        }
        $container->setDefinition(ActorResolver::class, new Definition(ActorResolver::class, [$identities, is_string($filter) ? new Reference($filter) : null]));
        $container->setDefinition(ReplyDispatcher::class, (new Definition(ReplyDispatcher::class, [
            new Reference(SlackApiClientInterface::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(ResponseUrlClientInterface::class),
        ]))
            ->addTag('monolog.logger', ['channel' => 'slack'])
            ->addTag('kernel.reset', ['method' => 'reset'])
            ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'flush'])
            ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'flush']));
        $container->setDefinition(InteractionRouter::class, (new Definition(InteractionRouter::class, [
            new ServiceLocatorArgument([]),
            [],
            new Reference(ButtonValueCodecInterface::class),
            new Reference(LegacyValuePolicy::class),
            new Reference(ActorResolver::class),
            new Reference(ReplyDispatcher::class),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['default_locale'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            null,
            new Reference(SlackKitConfigProviderInterface::class),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{enabled: bool, interactions: string, events: string|null}
     */
    private function registerIngress(ContainerBuilder $container, array $config, bool $bindings = false): array
    {
        /** @var array{ingress: array{enabled: bool, prefix: string, interactions_path: string|null, events_path: string|null, events_enabled: bool, max_body_bytes: int, max_skew_seconds: int, replay_lock_factory: string, max_secret_candidates: int, signing_secret_resolver: string|null, resolver_actors: bool, link_unfurl_resolver: string|null, async: bool, transport: string}, installations: array{own_app_actors: bool}} $config */
        $ingress = $config['ingress'];
        $prefix  = '/' . trim($ingress['prefix'], '/');
        $paths   = [
            'enabled'      => $ingress['enabled'],
            'interactions' => $ingress['interactions_path'] ?? $prefix . '/interactions',
            'events'       => $ingress['events_enabled'] ? ($ingress['events_path'] ?? $prefix . '/events') : null,
        ];
        if (!$ingress['enabled']) {
            return $paths;
        }
        if ($ingress['async'] && !interface_exists($this->messageBusInterface)) {
            throw new LogicException('NowoSlackKitBundle: nowo_slack_kit.ingress.async requires symfony/messenger.');
        }

        $container->setDefinition(SignatureVerifier::class, new Definition(SignatureVerifier::class, [new Reference('clock'), $ingress['max_skew_seconds']]));
        $container->setDefinition(ReplayGuard::class, new Definition(ReplayGuard::class, [new Reference($ingress['replay_lock_factory']), $ingress['max_skew_seconds'], null, false]));
        $unfurler = null;
        if (is_string($ingress['link_unfurl_resolver'])) {
            if (!$ingress['events_enabled']) {
                throw new LogicException('NowoSlackKitBundle: nowo_slack_kit.ingress.link_unfurl_resolver requires nowo_slack_kit.ingress.events_enabled.');
            }
            $container->setDefinition(LinkUnfurler::class, (new Definition(LinkUnfurler::class, [
                new Reference($ingress['link_unfurl_resolver']),
                new Reference(SlackUnfurlApiInterface::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $ingress['async'] ? null : LinkUnfurler::INLINE_RESOLVER_BUDGET,
            ]))->addTag('monolog.logger', ['channel' => 'slack']));
            $unfurler = new Reference(LinkUnfurler::class);
        }
        $events = (new Definition(EventsHandler::class, [
            new Reference(SlackInstallationStoreInterface::class),
            new Reference('event_dispatcher'),
            new Reference('clock'),
            $bindings ? new Reference(SlackInstallationBindingStoreInterface::class) : null,
            $unfurler,
        ]));
        if ($ingress['async']) {
            // REQ-MSG-001: registered as a Messenger handler only with `ingress.async: true`, from its #[AsMessageHandler].
            $events->setAutoconfigured(true);
        }
        $container->setDefinition(EventsHandler::class, $events);
        $container->setDefinition(IngressController::class, (new Definition(IngressController::class, [
            new Reference(SignatureVerifier::class),
            new Reference(ReplayGuard::class),
            new Reference(SlackAppRegistry::class),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(InteractionRouter::class),
            new Reference(EventsHandler::class),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            is_string($ingress['signing_secret_resolver']) ? new Reference($ingress['signing_secret_resolver']) : null,
            $ingress['async'] ? new Reference('messenger.default_bus') : null,
            $ingress['transport'],
            $ingress['max_body_bytes'],
            $ingress['max_secret_candidates'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $ingress['resolver_actors'],
            $config['installations']['own_app_actors'],
        ]))
            ->addTag('monolog.logger', ['channel' => 'slack'])
            ->setAutoconfigured(false)
            ->setPublic(true)
            ->addTag('controller.service_arguments'));

        return $paths;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerLinking(ContainerBuilder $container, array $config): void
    {
        /** @var array{default_locale: string, default_app: string, ingress: array{replay_lock_factory: string}, linking: array{enabled: bool, identity_store: string|null, account_resolver: string|null, claim_ttl: string, confirmation_ttl: string, email_lookup: bool, return_route: string|null, rate_limiter_cache_pool: string, claim_per_account: array{limit: int, interval: string}, email_lookup_per_account: array{limit: int, interval: string}, confirmation_per_account: array{limit: int, interval: string}, confirmation_per_target: array{limit: int, interval: string}}} $config */
        $linking = $config['linking'];
        if (!$linking['enabled']) {
            return;
        }
        if (!is_string($linking['identity_store']) || !is_string($linking['account_resolver'])) {
            throw new InvalidConfigurationException('nowo_slack_kit.linking.enabled needs linking.identity_store (SlackIdentityStoreInterface) and linking.account_resolver (SlackAccountResolverInterface) service ids.');
        }
        $container->setAlias(SlackIdentityStoreInterface::class, $linking['identity_store']);
        $container->setAlias(SlackAccountResolverInterface::class, $linking['account_resolver']);

        $limiters = [];
        foreach (['claim_per_account', 'email_lookup_per_account', 'confirmation_per_account', 'confirmation_per_target'] as $name) {
            $limiters[$name] = $this->limiter($container, 'nowo_slack_kit.linking.' . $name, $linking[$name], ltrim($linking['rate_limiter_cache_pool'], '@'));
        }
        $container->setDefinition(AccountLinker::class, (new Definition(AccountLinker::class, [
            new Reference($linking['identity_store']),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(SlackApiClientInterface::class),
            new Reference(ButtonValueCodecInterface::class),
            new Reference('clock'),
            $limiters,
            $this->seconds($linking['claim_ttl']),
            $this->seconds($linking['confirmation_ttl']),
            $linking['email_lookup'],
            new Definition(SlackInstallationKey::class, [$config['default_app']]),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['default_locale'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(LegacyValuePolicy::class),
            new Reference($config['ingress']['replay_lock_factory']),
            new Reference(SlackKitConfigProviderInterface::class),
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'slack']));
        // Documented API (1.2, DDD P2): the bundle's own services use the interface id, so a host replacement applies everywhere.
        $container->setAlias(AccountLinkerInterface::class, AccountLinker::class)->setPublic(true);
        $container->setDefinition(ConfirmLinkHandler::class, (new Definition(ConfirmLinkHandler::class, [new Reference(AccountLinkerInterface::class)]))
            ->addTag(NowoSlackKitBundle::HANDLER_TAG, ['action' => AccountLinker::CONFIRM_ACTION, 'requires_actor' => false]));
        $container->setDefinition(AccountLinkController::class, (new Definition(AccountLinkController::class, [
            new Reference(AccountLinkerInterface::class),
            new Reference($linking['account_resolver']),
            new Reference('form.factory'),
            new Reference(CsrfOnlyFormFactory::class),
            new Reference('router'),
            $linking['return_route'],
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setAutoconfigured(false)->setPublic(true)->addTag('controller.service_arguments'));
    }

    /**
     * Link-from-click (`linking.from_click`, 1.4).
     *
     * @param array<string, mixed> $config
     *
     * @return bool whether it is enabled
     */
    private function registerClickLinking(ContainerBuilder $container, array $config): bool
    {
        /** @var array{default_locale: string, api: array{max_duration: float}, ingress: array{replay_lock_factory: string}, linking: array{enabled: bool, identity_store: string|null, account_resolver: string|null, return_route: string|null, rate_limiter_cache_pool: string, from_click: array{enabled: bool, email_checker: string|null, ttl: int, manage_route: string|null, layout: string|null, allow_http: bool, rate_limit: array{limit: int, interval: string}}}} $config */
        $click = $config['linking']['from_click'];
        if (!$click['enabled']) {
            return false;
        }
        if (!$config['linking']['enabled'] || !is_string($config['linking']['identity_store']) || !is_string($config['linking']['account_resolver'])) {
            throw new InvalidConfigurationException('nowo_slack_kit.linking.from_click needs linking.enabled with identity_store (SlackIdentityLinksInterface) and account_resolver.');
        }
        if (!is_string($click['email_checker'])) {
            throw new InvalidConfigurationException('nowo_slack_kit.linking.from_click needs linking.from_click.email_checker (SlackVerifiedEmailCheckerInterface): links are confirmed only with a verified e-mail match by default.');
        }
        $container->setDefinition(ClickLinkSigner::class, new Definition(ClickLinkSigner::class, [
            (new Definition(SlackSecret::class))->setFactory([ClickLinkSigner::class, 'deriveKey'])->setArguments(['%kernel.secret%']),
            new Reference('clock'),
            $click['ttl'],
        ]));
        $container->setDefinition(ClickLinker::class, (new Definition(ClickLinker::class, [
            new Reference($config['linking']['identity_store']),
            new Reference($click['email_checker']),
            new Reference(SlackInstallationStoreInterface::class),
            new Reference(SlackApiClientInterface::class),
            new Reference(SlackApiClient::class),
            new Reference(ClickLinkSigner::class),
            new Reference($config['ingress']['replay_lock_factory']),
            $this->limiter($container, 'nowo_slack_kit.linking.from_click', $click['rate_limit'], ltrim($config['linking']['rate_limiter_cache_pool'], '@')),
            new Reference('router'),
            new Reference('clock'),
            $click['manage_route'],
            $click['allow_http'],
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['default_locale'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $click['ttl'],
            $config['api']['max_duration'] + SlackKitConfig::LOCK_MARGIN,
            new Reference(SlackKitConfigProviderInterface::class),
        ]))->addTag('monolog.logger', ['channel' => 'slack']));
        $container->setAlias(ClickLinkerInterface::class, ClickLinker::class)->setPublic(true);
        $container->setAlias(SlackUserDirectoryInterface::class, SlackApiClient::class)->setPublic(true);
        $container->getDefinition(InteractionRouter::class)->replaceArgument(10, new Reference(ClickLinkerInterface::class));
        $container->setDefinition(ClickLinkController::class, (new Definition(ClickLinkController::class, [
            new Reference(ClickLinkerInterface::class),
            new Reference($config['linking']['account_resolver']),
            new Reference(CsrfOnlyFormFactory::class),
            new Reference('router'),
            new Reference('twig'),
            $click['manage_route'] ?? $config['linking']['return_route'],
            $click['layout'],
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setAutoconfigured(false)->setPublic(true)->addTag('controller.service_arguments'));

        return true;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerSettings(ContainerBuilder $container, array $config, bool $instanceSettings, bool $testConnection, ?string $interactivityRoute, bool $hostSection = false): void
    {
        /* @var array{default_app: string, credentials: array{settings_section: string|true}, test_connection: array{rate_limit: array{limit: int, interval: string}}} $config */
        if (!$instanceSettings) {
            return;
        }
        $section   = $hostSection ? self::HOST_SECTION : (string) $config['credentials']['settings_section'];
        $arguments = [
            $section,
            new Reference(SlackInstallationStoreInterface::class),
            new TaggedIteratorArgument(NowoSlackKitBundle::NOTICE_TAG),
            new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(CsrfOnlyFormFactory::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $testConnection,
            $interactivityRoute,
        ];
        $arguments[] = $hostSection;
        $arguments[] = $config['default_app'];
        $arguments[] = new Reference(SlackAppConfigProviderInterface::class);
        // 1.13.1: the partial app-credentials check reads whether a client secret is stored, and translates its error.
        $arguments[] = new Reference(InstanceSettingsInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $arguments[] = new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setDefinition(SlackSettingsSection::class, (new Definition(SlackSettingsSection::class, $arguments))->addTag(NowoInstanceSettingsBundle::SECTION_TAG));
        if (!$testConnection) {
            return;
        }
        $container->setDefinition(TestConnectionController::class, (new Definition(TestConnectionController::class, [
            new Reference(InstanceSettingsAccessCheckerInterface::class),
            new Reference(CsrfOnlyFormFactory::class),
            new Reference(SlackApiClientInterface::class),
            new Reference(SlackInstallationStoreInterface::class),
            $this->limiter($container, 'nowo_slack_kit.test_connection.rate_limiter', $config['test_connection']['rate_limit']),
            new Reference('router'),
            $section,
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['default_app'],
        ]))->setAutoconfigured(false)->setPublic(true)->addTag('controller.service_arguments'));
    }

    /**
     * @param array{limit: int, interval: string} $budget
     * @param string $cachePool cache pool service id behind the limiter storage
     */
    private function limiter(ContainerBuilder $container, string $id, array $budget, string $cachePool = 'cache.app'): Reference
    {
        $container->setDefinition($id . '.storage', new Definition(CacheStorage::class, [new Reference($cachePool)]));
        $container->setDefinition($id, new Definition(RateLimiterFactory::class, [
            ['id' => $id, 'policy' => 'fixed_window', 'limit' => $budget['limit'], 'interval' => $budget['interval']],
            new Reference($id . '.storage'),
        ]));

        return new Reference($id);
    }

    /**
     * Seconds of an ISO-8601 duration (months as 30 days, years as 365).
     */
    private function seconds(string $duration): int
    {
        $i = new DateInterval(trim($duration));

        return (($i->y * 365 + $i->m * 30 + (int) $i->d) * 24 + $i->h) * 3600 + $i->i * 60 + $i->s;
    }

    /**
     * Security switches must be literal booleans (an `%env(bool:…)%` placeholder reads as true while building).
     *
     * @param array<string, mixed> $config
     */
    private function assertLiteralBooleans(array $config): void
    {
        /** @var array<string, array<string, mixed>> $config */
        $switches = [
            'ingress.enabled'               => $config['ingress']['enabled'] ?? null,
            'ingress.events_enabled'        => $config['ingress']['events_enabled'] ?? null,
            'ingress.async'                 => $config['ingress']['async'] ?? null,
            'linking.enabled'               => $config['linking']['enabled'] ?? null,
            'linking.email_lookup'          => $config['linking']['email_lookup'] ?? null,
            'test_connection.enabled'       => $config['test_connection']['enabled'] ?? null,
            'notifier.enabled'              => $config['notifier']['enabled'] ?? null,
            'installations.oauth.enabled'   => $config['installations']['oauth']['enabled'] ?? null,
            'installations.own_app_actors'  => $config['installations']['own_app_actors'] ?? null,
            'linking.from_click.enabled'    => $config['linking']['from_click']['enabled'] ?? null,
            'linking.from_click.allow_http' => $config['linking']['from_click']['allow_http'] ?? null,
        ];
        foreach ($switches as $path => $value) {
            if (!is_bool($value)) {
                throw new InvalidConfigurationException(sprintf('nowo_slack_kit.%s must be a literal boolean (true or false); environment placeholders are not supported for security switches.', $path));
            }
        }
    }

    /**
     * Secrets in the configuration must be `%env()%` placeholders: a literal would end up in VCS.
     *
     * @param array<string, mixed> $config
     */
    private function assertSecretsFromEnvironment(ContainerBuilder $container, array $config): void
    {
        /** @var array{apps: array<string, array{signing_secret: string|null, client_secret?: string|null}>, interactions: array{previous_secrets: list<string>}} $config */
        $values = [];
        foreach ($config['apps'] as $name => $app) {
            $values['apps.' . $name . '.signing_secret'] = $app['signing_secret'];
            $values['apps.' . $name . '.client_secret']  = $app['client_secret'] ?? null;
        }
        foreach ($config['interactions']['previous_secrets'] as $i => $secret) {
            $values['interactions.previous_secrets.' . $i] = $secret;
        }
        foreach ($values as $path => $value) {
            if ($value === null) {
                continue;
            }
            if (!$this->isEnvPlaceholder($container, $value)) {
                throw new InvalidConfigurationException(sprintf('nowo_slack_kit: the secret at "%s" must come from the environment (%%env(...)%%), never a literal in configuration.', $path));
            }
        }
    }

    /**
     * Whether the value contains an `%env()%` placeholder of this container.
     */
    private function isEnvPlaceholder(ContainerBuilder $container, string $value): bool
    {
        $bag = $container->getParameterBag();
        if (!$bag instanceof EnvPlaceholderParameterBag) {
            return false;
        }
        foreach ($bag->getEnvPlaceholders() as $list) {
            foreach ($list as $placeholder) {
                if (is_string($placeholder) && str_contains($value, $placeholder)) {
                    return true;
                }
            }
        }

        return false;
    }
}
