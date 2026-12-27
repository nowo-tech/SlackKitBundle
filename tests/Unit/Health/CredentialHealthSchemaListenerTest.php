<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Health;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\SlackKitBundle\Health\CredentialHealthSchemaListener;
use Nowo\SlackKitBundle\Health\DbalCredentialHealthStore;
use PHPUnit\Framework\TestCase;

final class CredentialHealthSchemaListenerTest extends TestCase
{
    public function testTheTableIsAddedOnlyToTheSchemaOfTheStoreConnection(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $other      = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $listener   = new CredentialHealthSchemaListener(new DbalCredentialHealthStore($connection), $connection);

        $mine = $this->createStub(EntityManagerInterface::class);
        $mine->method('getConnection')->willReturn($connection);
        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($mine, $schema));
        self::assertTrue($schema->hasTable('slack_kit_credential_health'));
        self::assertTrue($schema->getTable('slack_kit_credential_health')->hasColumn('last_failure_at'));

        $theirs = $this->createStub(EntityManagerInterface::class);
        $theirs->method('getConnection')->willReturn($other);
        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($theirs, $schema));
        self::assertFalse($schema->hasTable('slack_kit_credential_health'));
    }
}
