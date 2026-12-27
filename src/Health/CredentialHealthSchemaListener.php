<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Health;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Adds the credential health table to the schema the ORM generates for the entity manager on the store's connection
 * (1.14), so `doctrine:migrations:diff` / `doctrine:schema:update` create it and never propose to drop it. Registered
 * only when doctrine/orm is installed.
 */
final readonly class CredentialHealthSchemaListener
{
    /**
     * @param DbalCredentialHealthStore $store the store whose table is added
     * @param Connection $connection the store's connection
     */
    public function __construct(
        private DbalCredentialHealthStore $store,
        private Connection $connection,
    ) {
    }

    /**
     * `postGenerateSchema`.
     */
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if ($args->getEntityManager()->getConnection() !== $this->connection) {
            return;
        }
        $this->store->defineSchema($args->getSchema());
    }
}
