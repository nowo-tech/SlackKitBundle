<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingFallback;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionEnvLocksInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A host application section attached to the Slack page (docs/USAGE.md). Needs InstanceSettings 1.28: load it only
 * after checking that {@see SettingsSectionEnvLocksInterface} exists.
 */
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
