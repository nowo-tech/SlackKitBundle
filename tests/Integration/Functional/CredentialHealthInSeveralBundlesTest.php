<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;
use Nowo\SlackKitBundle\Health\SlackCredentialHealthReporter;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\Health\HostReporter;
use Nowo\SlackKitBundle\Tests\Support\Health\OtherKitBundle;
use Nowo\SlackKitBundle\Tests\Support\Health\ReporterCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 1.14.3: a compiled application where another bundle registers the credential-health contract's reporter interface too
 * (two extensions that do it do not compile), registered before or after SlackKit.
 */
final class CredentialHealthInSeveralBundlesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function otherBundles(): iterable
    {
        yield 'in its extension, before' => [false, true];
        yield 'in its extension, after' => [false, false];
        yield 'in a compiler pass, before' => [true, true];
        yield 'in a compiler pass, after' => [true, false];
    }

    #[DataProvider('otherBundles')]
    public function testEachReporterIsCollectedOnce(bool $inPass, bool $first): void
    {
        self::assertSame([SlackCredentialHealthReporter::class, 'host.autoconfigured', 'host.tagged_too'], $this->collected(true, $inPass, $first));
    }

    #[DataProvider('otherBundles')]
    public function testWithHealthOffTheOtherBundleStillCollects(bool $inPass, bool $first): void
    {
        self::assertSame(['host.autoconfigured', 'host.tagged_too'], $this->collected(false, $inPass, $first));
    }

    public function testAlone(): void
    {
        self::assertSame([SlackCredentialHealthReporter::class, 'host.autoconfigured', 'host.tagged_too'], $this->ids($this->bootKernel(build: self::host(...))));
        self::assertSame(['host.tagged_too'], $this->ids($this->bootKernel(['health' => ['enabled' => false]], build: self::host(...))), 'health off: SlackKit registers nothing');
    }

    /**
     * @return list<string>
     */
    private function collected(bool $health, bool $inPass, bool $first): array
    {
        $other = [new OtherKitBundle($inPass)];

        return $this->ids($this->bootKernel(['health' => ['enabled' => $health]], build: self::host(...), before: $first ? $other : [], after: $first ? [] : $other));
    }

    /**
     * @return list<string>
     */
    private function ids(SlackKitTestKernel $kernel): array
    {
        $collector = $this->container($kernel)->get('host.collector');
        self::assertInstanceOf(ReporterCollector::class, $collector);

        return $collector->ids();
    }

    private static function host(ContainerBuilder $container): void
    {
        $container->register('host.autoconfigured', HostReporter::class)->setAutoconfigured(true);
        $container->register('host.tagged_too', HostReporter::class)->setAutoconfigured(true)->addTag(CredentialHealthReporterInterface::TAG);
        $container->register('host.not_autoconfigured', HostReporter::class);
        $container->register('host.collector', ReporterCollector::class)
            ->setArguments([new TaggedIteratorArgument(CredentialHealthReporterInterface::TAG, needsIndexes: true)])
            ->setPublic(true);
    }
}
