<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

/**
 * An outcome store that can drop a credential's row (1.14.1), so a report falls back to the configuration state: used
 * when the app credentials are saved again ({@see CredentialHealthSettingsListener}). A separate interface keeps
 * {@see CredentialHealthStoreInterface} unchanged for custom stores.
 */
interface ForgettableCredentialHealthStoreInterface
{
    /**
     * Deletes the stored row of the credential, if any. Never inside (or aborting) a host transaction.
     */
    public function forget(string $key): void;
}
