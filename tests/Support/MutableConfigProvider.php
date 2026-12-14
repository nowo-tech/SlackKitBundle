<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Nowo\SlackKitBundle\Settings\SlackKitConfig;
use Nowo\SlackKitBundle\Settings\SlackKitConfigProviderInterface;

/**
 * A provider whose settings a test changes between two uses (a value saved in the database while a worker runs).
 */
final class MutableConfigProvider implements SlackKitConfigProviderInterface
{
    public int $reads = 0;

    public function __construct(
        public SlackKitConfig $config = new SlackKitConfig(),
    ) {
    }

    public function current(): SlackKitConfig
    {
        ++$this->reads;

        return $this->config;
    }
}
