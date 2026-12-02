<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\SlackKitBundle\Settings\SlackSettingsSectionInstallation;

/**
 * A host store with `credentials.settings_section: true` (the documented 1.8 pattern): the default installation
 * comes from the InstanceSettings section through {@see SlackSettingsSectionInstallation}; every other installation
 * lives in the host's own storage ({@see HostInstallationStore}).
 */
final readonly class SectionBackedHostStore implements SlackInstallationStoreInterface
{
    public function __construct(
        private SlackSettingsSectionInstallation $section,
        public HostInstallationStore $rows = new HostInstallationStore(),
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
        if (!$this->section->save($installation)) {
            $this->rows->save($installation);
        }
    }

    public function markRevoked(SlackInstallationKey $key, DateTimeImmutable $at): void
    {
        if (!$this->section->markRevoked($key, $at)) {
            $this->rows->markRevoked($key, $at);
        }
    }
}
