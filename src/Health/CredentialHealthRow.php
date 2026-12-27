<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

/**
 * One stored credential outcome (1.14): what the last calls that used a credential said. Dates are Unix timestamps
 * (seconds); the category, status class and code are the raw stored strings, validated again by the reporter. No
 * secret, no person, no provider message.
 */
final readonly class CredentialHealthRow
{
    /**
     * @param string $key credential key ({@see CredentialHealthKeys})
     * @param int|null $lastSuccessAt last call that proved the credential works
     * @param int|null $lastFailureAt last call that failed because of the credential (or transport)
     * @param string|null $failureCategory FailureCategory value of the last failure
     * @param string|null $failureStatusClass `2xx`, `4xx`, `5xx`, `none` of the last failure (null: not HTTP)
     * @param string|null $failureCode Slack machine code of the last failure
     * @param int $transportFailures consecutive recorded transport failures
     * @param int|null $revokedAt when Slack said the token was revoked (`token_revoked`, `account_inactive`)
     * @param string|null $revokedCode the Slack code of that revocation
     */
    public function __construct(
        public string $key,
        public ?int $lastSuccessAt = null,
        public ?int $lastFailureAt = null,
        public ?string $failureCategory = null,
        public ?string $failureStatusClass = null,
        public ?string $failureCode = null,
        public int $transportFailures = 0,
        public ?int $revokedAt = null,
        public ?string $revokedCode = null,
    ) {
    }
}
