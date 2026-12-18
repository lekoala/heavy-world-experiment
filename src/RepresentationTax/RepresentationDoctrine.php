<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PDO;
use RuntimeException;

final class RepresentationDoctrine
{
    /** @return array{0:EntityManager,1:DoctrineTransferMeter} */
    public static function connect(string $schema): array
    {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        if (!preg_match('/^pgsql:host=([^;]+);port=(\d+);dbname=([^;]+)$/', $dsn, $matches)) {
            throw new RuntimeException('Unsupported DSN format for representation experiment');
        }

        $meter = new DoctrineTransferMeter();
        $dbalConfig = new DbalConfiguration();
        $dbalConfig->setMiddlewares([$meter]);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $matches[1],
            'port' => (int) $matches[2],
            'dbname' => $matches[3],
            'user' => $user,
            'password' => $password,
        ], $dbalConfig);
        $connection->executeStatement('SET search_path TO ' . $schema);

        $config = ORMSetup::createAttributeMetadataConfiguration([
            dirname(__DIR__, 2) . '/src/RepresentationTax/Entity',
        ], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($connection, $config);
        return [$em, $meter];
    }

    public static function identityMapSize(EntityManager $em): int
    {
        $size = 0;
        foreach ($em->getUnitOfWork()->getIdentityMap() as $entities) {
            $size += count($entities);
        }
        return $size;
    }
}
