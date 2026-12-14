<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

/**
 * Source of the env-style runtime settings of the bundle (1.10, REQ-RUNTIME-004): the Slack call timeouts and caps,
 * the `Retry-After` and Messenger retry limits, the channel picker cache, and the default locale of the Slack-side
 * texts. The full list, env-only settings included, is {@see SlackKitSettings::SETTINGS}.
 *
 * The bundle asks the port on every use (each Slack call, each channel list, each failed Messenger delivery, each
 * translated Slack text), never once when the container is built, so a value changed in the database applies to the
 * next use without a cache clear or a worker restart. The returned {@see SlackKitConfig} clamps every number itself:
 * an implementation is never trusted. A provider that reads a locale from the database overlays it with
 * {@see SlackKitConfig::with()} (or checks {@see SlackKitConfig::isLocale()}), as
 * {@see InstanceSettingsSlackKitConfigProvider} does.
 *
 * Default implementations: {@see ConfiguredSlackKitConfigProvider} (bundle configuration and env, the 1.9 behaviour)
 * and, when the host sets `runtime_settings.source: instance_settings`, {@see InstanceSettingsSlackKitConfigProvider}
 * (the `slack_kit` Instance Settings section over the bundle configuration). A host serves the settings from its own
 * store by aliasing this interface to its service. An implementation must be worker-safe: do not memoize across
 * requests, or reset the memo with `kernel.reset`.
 */
interface SlackKitConfigProviderInterface
{
    /**
     * Effective settings for a use happening now.
     */
    public function current(): SlackKitConfig;
}
