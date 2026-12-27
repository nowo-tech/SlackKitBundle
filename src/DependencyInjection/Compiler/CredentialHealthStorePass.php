<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\DependencyInjection\Compiler;

use LogicException;
use Nowo\SlackKitBundle\Health\CredentialHealthSchemaListener;
use Nowo\SlackKitBundle\Health\CredentialHealthStoreInterface;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use Nowo\SlackKitBundle\Health\NullCredentialHealthStore;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function class_exists;
use function is_string;
use function sprintf;

/**
 * Picks the credential health outcome store (1.14): the DBAL store on `health.connection` (default
 * `doctrine.dbal.default_connection`) when that connection exists, else the null store (reports keep the
 * configuration state, no outcome is recorded). An explicit `health.connection` that does not exist fails the build.
 * With doctrine/orm, the table is added to the generated schema (`doctrine:migrations:diff`). Runs before DoctrineBundle
 * collects its event listeners.
 */
final class CredentialHealthStorePass implements CompilerPassInterface
{
    /** Parameter: connection service id of the DBAL store. */
    public const CONNECTION_PARAMETER = 'nowo_slack_kit.health.connection';

    /** Parameter: whether `health.connection` was set explicitly. */
    public const EXPLICIT_PARAMETER = 'nowo_slack_kit.health.connection_explicit';

    /** Service id of the schema listener. */
    public const SCHEMA_LISTENER = 'nowo_slack_kit.health.schema_listener';

    /**
     * @param string $connectionClass DBAL connection class (overridable in tests)
     * @param string $schemaEventClass ORM schema event class (overridable in tests)
     */
    public function __construct(
        private readonly string $connectionClass = 'Doctrine\DBAL\Connection',
        private readonly string $schemaEventClass = 'Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs',
    ) {
    }

    /**
     * Aliases the store and registers the schema listener.
     *
     * @throws LogicException when an explicit `health.connection` does not exist
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(DbalCredentialHealthStore::class) || !$container->hasParameter(self::CONNECTION_PARAMETER)) {
            return;
        }
        $connection = $container->getParameter(self::CONNECTION_PARAMETER);
        if (!is_string($connection)) {
            return;
        }
        $explicit  = $container->hasParameter(self::EXPLICIT_PARAMETER) && $container->getParameter(self::EXPLICIT_PARAMETER) === true;
        $available = class_exists($this->connectionClass) && ($container->hasDefinition($connection) || $container->hasAlias($connection));
        if (!$available) {
            if ($explicit) {
                throw new LogicException(sprintf('NowoSlackKitBundle: nowo_slack_kit.health.connection "%s" is not a DBAL connection service (install doctrine/dbal and configure the connection, or remove the option).', $connection));
            }
            $container->removeDefinition(DbalCredentialHealthStore::class);
            $container->setAlias(CredentialHealthStoreInterface::class, NullCredentialHealthStore::class);

            return;
        }
        $container->getDefinition(DbalCredentialHealthStore::class)->replaceArgument(0, new Reference($connection));
        $container->setAlias(CredentialHealthStoreInterface::class, DbalCredentialHealthStore::class);
        if (class_exists($this->schemaEventClass)) {
            $container->setDefinition(self::SCHEMA_LISTENER, (new Definition(CredentialHealthSchemaListener::class, [
                new Reference(DbalCredentialHealthStore::class),
                new Reference($connection),
            ]))->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']));
        }
    }
}
