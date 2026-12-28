<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Nowo\InstanceSettingsBundle\Event\SettingsChangedEvent;
use Nowo\SlackKitBundle\Settings\SlackAppConfigProvider;
use Nowo\SlackKitBundle\Support\ExceptionClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_intersect;

/**
 * Forgets the default app's client secret outcome when the Slack settings section saves new app credentials (1.14.1,
 * audit ZRB-v-L3): an `invalid_client` recorded for the old secret no longer describes the new one, so the report
 * goes back to the configuration state until the next "Add to Slack" exchange. Listens to Instance Settings'
 * {@see SettingsChangedEvent}, dispatched after the save committed. A store failure is logged (exception class only).
 * Stateless.
 */
final readonly class CredentialHealthSettingsListener
{
    /** Fields of the app credentials in the Slack settings section. */
    public const FIELDS = [SlackAppConfigProvider::APP_ID, SlackAppConfigProvider::CLIENT_ID, SlackAppConfigProvider::CLIENT_SECRET];

    /**
     * @param CredentialHealthStoreInterface $store outcome store (only a {@see ForgettableCredentialHealthStoreInterface} forgets)
     * @param string $section Slack settings section name
     * @param string $defaultApp `default_app`
     * @param LoggerInterface $logger PSR-3 logger (store failures: exception class only)
     */
    public function __construct(
        private CredentialHealthStoreInterface $store,
        private string $section,
        private string $defaultApp,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * `SettingsChangedEvent`.
     */
    public function __invoke(SettingsChangedEvent $event): void
    {
        if ($event->section !== $this->section || array_intersect($event->changedFields, self::FIELDS) === [] || !$this->store instanceof ForgettableCredentialHealthStoreInterface) {
            return;
        }
        try {
            $this->store->forget(CredentialHealthKeys::clientSecret($this->defaultApp));
        } catch (Throwable $e) {
            // 1.14.2 (audit ZRD-I3): the store failed to delete the recorded outcome; nothing was recorded here.
            $this->logger->warning('Slack client secret health outcome could not be cleared after the app credentials changed ({exception_class}).', ['exception_class' => ExceptionClass::of($e)]);
        }
    }
}
