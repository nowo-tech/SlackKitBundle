<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\DependencyInjection;

use Doctrine\DBAL\Connection;
use LogicException;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\SlackKitBundle\Api\SlackApiClient;
use Nowo\SlackKitBundle\DependencyInjection\Compiler\CredentialHealthStorePass;
use Nowo\SlackKitBundle\DependencyInjection\Compiler\HealthReporterAutoconfigurationPass;
use Nowo\SlackKitBundle\DependencyInjection\Configuration;
use Nowo\SlackKitBundle\DependencyInjection\NowoSlackKitExtension;
use Nowo\SlackKitBundle\Health\CredentialHealthRecorder;
use Nowo\SlackKitBundle\Health\CredentialHealthSchemaListener;
use Nowo\SlackKitBundle\Health\CredentialHealthSettingsListener;
use Nowo\SlackKitBundle\Health\CredentialHealthStoreInterface;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Health\NullCredentialHealthStore;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Ingress\EventsHandler;
use Nowo\SlackKitBundle\Install\InstallController;
use Nowo\SlackKitBundle\NowoSlackKitBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;

use function array_map;
use function is_array;

/**
 * 1.14: the credential health configuration, store choice, recorder and reporter wiring.
 */
final class CredentialHealthWiringTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), []);

        self::assertSame(['enabled' => true, 'connection' => null, 'table' => 'slack_kit_credential_health', 'manage_route' => null, 'manage_route_parameters' => []], $config['health']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        yield 'blank connection' => [['connection' => ' ']];
        yield 'connection not a string' => [['connection' => 5]];
        yield 'unsafe table' => [['table' => 'x; DROP TABLE y']];
        yield 'table not a string' => [['table' => true]];
        yield 'manage route URL' => [['manage_route' => 'https://example.test/admin']];
        yield 'manage route not a string' => [['manage_route' => 5]];
        yield 'integer parameter name' => [['manage_route_parameters' => ['5' => 'x']]];
        yield 'bad parameter name' => [['manage_route_parameters' => ['Bad Name' => 'x']]];
        yield 'non-scalar parameter value' => [['manage_route_parameters' => ['section' => true]]];
    }

    /**
     * @param array<string, mixed> $health
     */
    #[DataProvider('refusals')]
    public function testUnsafeOptionsAreRefused(array $health): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['health' => $health]]);
    }

    public function testEnabledByDefaultTheReporterIsAutoconfiguredWithTheContractTagAndTheClientRecords(): void
    {
        $container = $this->load([]);

        self::assertTrue($container->hasDefinition(SlackCredentialHealthReporter::class));
        self::assertTrue($container->getDefinition(SlackCredentialHealthReporter::class)->isAutoconfigured());
        self::assertArrayNotHasKey(CredentialHealthReporterInterface::class, $container->getAutoconfiguredInstanceof(), 'never registered by the extension: another bundle may do it too');
        (new HealthReporterAutoconfigurationPass())->process($container);
        (new HealthReporterAutoconfigurationPass())->process($container);
        self::assertSame([CredentialHealthReporterInterface::TAG => [[]]], $container->getAutoconfiguredInstanceof()[CredentialHealthReporterInterface::class]->getTags(), 'tagged once');
        (new ResolveInstanceofConditionalsPass())->process($container);
        self::assertArrayHasKey(SlackCredentialHealthReporter::class, $container->findTaggedServiceIds(CredentialHealthReporterInterface::TAG));

        $client = $container->getDefinition(SlackApiClient::class)->getArguments();
        self::assertEquals(new Reference(CredentialHealthRecorder::class), $client[9]);
        self::assertSame('nowo_instance_settings_section', $container->getDefinition(SlackCredentialHealthReporter::class)->getArgument(5), 'default: the Slack settings section page');
        self::assertSame(['section' => 'slack'], $container->getDefinition(SlackCredentialHealthReporter::class)->getArgument(6));
        self::assertSame('doctrine.dbal.default_connection', $container->getParameter(CredentialHealthStorePass::CONNECTION_PARAMETER));
        self::assertFalse($container->getParameter(CredentialHealthStorePass::EXPLICIT_PARAMETER));
    }

    public function testRevocationEventsAndTheOAuthExchangeFeedTheRecorder(): void
    {
        $oauth = [
            'apps'          => ['default' => ['app_id' => 'A00000000', 'client_id' => '1111111111.2222222222', 'client_secret' => '%env(SLACK_CLIENT_SECRET)%']],
            'credentials'   => ['store' => 'app.slack_store'],
            'installations' => ['binding_store' => 'app.bindings', 'oauth' => ['enabled' => true, 'authorizer' => 'app.authorizer', 'account_resolver' => 'app.accounts']],
        ];
        $container = $this->load($oauth);
        self::assertEquals(new Reference(CredentialHealthRecorder::class), $container->getDefinition(EventsHandler::class)->getArgument(5));
        self::assertEquals(new Reference(CredentialHealthRecorder::class), $container->getDefinition(InstallController::class)->getArgument(16));

        $disabled = $this->load(['health' => ['enabled' => false]] + $oauth);
        self::assertCount(5, $disabled->getDefinition(EventsHandler::class)->getArguments());
        self::assertCount(16, $disabled->getDefinition(InstallController::class)->getArguments());
    }

    public function testTheSettingsListenerForgetsTheClientSecretOutcomeOfTheSlackSection(): void
    {
        $listener = $this->load([])->getDefinition(CredentialHealthSettingsListener::class);
        self::assertSame([['event' => SettingsChangedEvent::class]], $listener->getTag('kernel.event_listener'));
        self::assertSame(['slack', 'default'], [$listener->getArgument(1), $listener->getArgument(2)]);

        self::assertFalse($this->load(['credentials' => ['store' => 'memory']], ['kernel.debug' => true, 'kernel.environment' => 'test'])->hasDefinition(CredentialHealthSettingsListener::class), 'no Slack section, no listener');
    }

    public function testAHostRouteWinsAndNoSectionMeansNoDefaultRoute(): void
    {
        $custom = $this->load(['health' => ['manage_route' => 'admin_integrations', 'manage_route_parameters' => ['tab' => 'slack', 'page' => 2]]]);
        self::assertSame(['admin_integrations', ['tab' => 'slack', 'page' => 2]], [$custom->getDefinition(SlackCredentialHealthReporter::class)->getArgument(5), $custom->getDefinition(SlackCredentialHealthReporter::class)->getArgument(6)]);

        $memory = $this->load(['credentials' => ['store' => 'memory']], ['kernel.debug' => true, 'kernel.environment' => 'test']);
        self::assertNull($memory->getDefinition(SlackCredentialHealthReporter::class)->getArgument(5));
        self::assertSame([], $memory->getDefinition(SlackCredentialHealthReporter::class)->getArgument(6));
    }

    public function testDisabledRegistersNothingAndTheClientDoesNotRecord(): void
    {
        $container = $this->load(['health' => ['enabled' => false]]);

        self::assertFalse($container->hasDefinition(SlackCredentialHealthReporter::class));
        self::assertFalse($container->hasDefinition(CredentialHealthRecorder::class));
        (new HealthReporterAutoconfigurationPass())->process($container);
        self::assertArrayNotHasKey(CredentialHealthReporterInterface::class, $container->getAutoconfiguredInstanceof());
        self::assertNull($container->getDefinition(SlackApiClient::class)->getArgument(9));
        (new CredentialHealthStorePass())->process($container); // nothing to do
        self::assertFalse($container->hasAlias(CredentialHealthStoreInterface::class));
    }

    public function testWithoutAConnectionTheNullStoreIsUsed(): void
    {
        $container = $this->load([]);
        (new CredentialHealthStorePass())->process($container);

        self::assertSame(NullCredentialHealthStore::class, (string) $container->getAlias(CredentialHealthStoreInterface::class));
        self::assertFalse($container->hasDefinition(DbalCredentialHealthStore::class));
        self::assertFalse($container->hasDefinition(CredentialHealthStorePass::SCHEMA_LISTENER));
    }

    public function testTheDefaultConnectionSelectsTheDbalStoreAndTheSchemaListener(): void
    {
        $container = $this->load([]);
        $container->setDefinition('doctrine.dbal.default_connection', new Definition(Connection::class));
        (new CredentialHealthStorePass())->process($container);

        self::assertSame(DbalCredentialHealthStore::class, (string) $container->getAlias(CredentialHealthStoreInterface::class));
        self::assertEquals(new Reference('doctrine.dbal.default_connection'), $container->getDefinition(DbalCredentialHealthStore::class)->getArgument(0));
        self::assertSame('slack_kit_credential_health', $container->getDefinition(DbalCredentialHealthStore::class)->getArgument(1));
        self::assertTrue($container->getDefinition(DbalCredentialHealthStore::class)->getArgument(2), 'default connection: a dedicated session (audit ZRB-H1)');
        $listener = $container->getDefinition(CredentialHealthStorePass::SCHEMA_LISTENER);
        self::assertSame(CredentialHealthSchemaListener::class, $listener->getClass());
        self::assertSame([['event' => 'postGenerateSchema']], $listener->getTag('doctrine.event_listener'));
    }

    public function testAnExplicitConnectionAliasIsUsedAndTheListenerNeedsTheOrm(): void
    {
        $container = $this->load(['health' => ['connection' => '@doctrine.dbal.health_connection', 'table' => 'app_slack_health']]);
        $container->setDefinition('real_connection', new Definition(Connection::class));
        $container->setAlias('doctrine.dbal.health_connection', 'real_connection');
        (new CredentialHealthStorePass(schemaEventClass: 'Missing\OrmEvent'))->process($container);

        self::assertTrue($container->getParameter(CredentialHealthStorePass::EXPLICIT_PARAMETER));
        self::assertEquals(new Reference('doctrine.dbal.health_connection'), $container->getDefinition(DbalCredentialHealthStore::class)->getArgument(0));
        self::assertSame('app_slack_health', $container->getDefinition(DbalCredentialHealthStore::class)->getArgument(1));
        self::assertFalse($container->getDefinition(DbalCredentialHealthStore::class)->getArgument(2), 'an explicit connection is used as is');
        self::assertFalse($container->hasDefinition(CredentialHealthStorePass::SCHEMA_LISTENER));
    }

    public function testAnExplicitConnectionThatDoesNotExistFailsTheBuild(): void
    {
        $container = $this->load(['health' => ['connection' => 'doctrine.dbal.missing_connection']]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nowo_slack_kit.health.connection "doctrine.dbal.missing_connection"');
        (new CredentialHealthStorePass())->process($container);
    }

    public function testWithoutDoctrineDbalTheNullStoreIsUsedEvenIfTheServiceExists(): void
    {
        $container = $this->load([]);
        $container->setDefinition('doctrine.dbal.default_connection', new Definition(Connection::class));
        (new CredentialHealthStorePass('Missing\Dbal\Connection'))->process($container);

        self::assertSame(NullCredentialHealthStore::class, (string) $container->getAlias(CredentialHealthStoreInterface::class));
    }

    public function testAMalformedConnectionParameterIsIgnored(): void
    {
        $container = $this->load([]);
        $container->setParameter(CredentialHealthStorePass::CONNECTION_PARAMETER, ['not', 'a', 'string']);
        (new CredentialHealthStorePass())->process($container);

        self::assertSame(NullCredentialHealthStore::class, (string) $container->getAlias(CredentialHealthStoreInterface::class), 'the extension default stays');
    }

    public function testTheBundleRegistersThePassBeforeDoctrineCollectsListeners(): void
    {
        $container = new ContainerBuilder();
        (new NowoSlackKitBundle())->build($container);
        $passes = array_map(static fn (object $p): string => $p::class, $container->getCompilerPassConfig()->getBeforeOptimizationPasses());

        self::assertContains(CredentialHealthStorePass::class, $passes);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $params
     */
    private function load(array $config, array $params = []): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag(['kernel.secret' => 'test-secret-not-real'] + $params));
        $extension = new NowoSlackKitExtension();
        $container->registerExtension($extension);
        $resolved = $container->getParameterBag()->resolveValue($config); // %env()% placeholders, as the kernel does
        $extension->load([is_array($resolved) ? $resolved : []], $container);

        return $container;
    }
}
