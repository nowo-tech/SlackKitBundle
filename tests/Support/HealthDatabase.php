<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Support;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use PDO;

use function getenv;
use function is_string;
use function sys_get_temp_dir;

/**
 * Connections to the credential health test database (1.14): `SLACK_KIT_TEST_DATABASE_URL` (MySQL, MariaDB,
 * PostgreSQL in CI: `mysql://…`, `postgresql://…`), else a SQLite file in the system temp directory, so two
 * connections (and two processes) share one database.
 */
final class HealthDatabase
{
    /** Table of the tests. */
    public const TABLE = 'slack_kit_credential_health_test';

    /**
     * The database parameters.
     *
     * @return array<string, mixed>
     */
    public static function params(): array
    {
        $url = getenv('SLACK_KIT_TEST_DATABASE_URL');
        if (is_string($url) && $url !== '') {
            return (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse($url);
        }

        return ['driver' => 'pdo_sqlite', 'path' => sys_get_temp_dir() . '/slack-kit-health-test.sqlite', 'driverOptions' => [PDO::ATTR_TIMEOUT => 10]];
    }

    /**
     * A new connection, optionally with a statement hook, optionally persistent (`persistent: true`, 1.14.1).
     */
    public static function connect(?SqlHookMiddleware $hook = null, bool $persistent = false): Connection
    {
        $configuration = new Configuration();
        if ($hook instanceof SqlHookMiddleware) {
            $configuration->setMiddlewares([$hook]);
        }

        $params = self::params();
        if ($persistent) {
            $params['persistent'] = true;
        }

        return DriverManager::getConnection($params, $configuration); // @phpstan-ignore argument.type
    }

    /**
     * Drops and creates the test table.
     */
    public static function reset(Connection $connection, string $table = self::TABLE): DbalCredentialHealthStore
    {
        $store   = new DbalCredentialHealthStore($connection, $table);
        $manager = $connection->createSchemaManager();
        if ($manager->tablesExist([$table])) {
            $connection->executeStatement('DROP TABLE ' . $table);
        }
        $schema = new Schema();
        $store->defineSchema($schema);
        foreach ($connection->getDatabasePlatform()->getCreateTableSQL($schema->getTable($table)) as $sql) {
            $connection->executeStatement($sql);
        }

        return $store;
    }
}
