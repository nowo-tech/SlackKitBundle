<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Sets SLACK_APP_MODE for the test kernel only (no superglobals touched).
 */
final class SlackAppModeEnvLoader implements EnvVarLoaderInterface
{
    public function __construct(private readonly string $mode)
    {
    }

    /**
     * @return array<string, string>
     */
    public function loadEnvVars(): array
    {
        return ['SLACK_APP_MODE' => $this->mode];
    }
}
