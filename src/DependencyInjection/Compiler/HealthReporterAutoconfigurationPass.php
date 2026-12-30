<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\DependencyInjection\Compiler;

use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tags the autoconfigured implementations of the credential-health contract's reporter interface (1.14.3; it was done by
 * the extension since 1.14.0), while the bundle reports health itself. The interface belongs to the contract, not to
 * this bundle, and ContainerBuilder::merge() refuses an interface registered by two extensions, so it is done here:
 * after the extensions are merged and before ResolveInstanceofConditionalsPass (priority 100). A tag another bundle
 * already added is not added twice.
 *
 * @internal
 */
final class HealthReporterAutoconfigurationPass implements CompilerPassInterface
{
    /** After MergeExtensionConfigurationPass, before ResolveInstanceofConditionalsPass (100). */
    public const PRIORITY = 200;

    /**
     * Registers the interface for autoconfiguration when the bundle's own reporter is there.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(SlackCredentialHealthReporter::class)) {
            return;
        }
        $definition = $container->registerForAutoconfiguration(CredentialHealthReporterInterface::class);
        if (!$definition->hasTag(CredentialHealthReporterInterface::TAG)) {
            $definition->addTag(CredentialHealthReporterInterface::TAG);
        }
    }
}
