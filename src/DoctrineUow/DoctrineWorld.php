<?php

declare(strict_types=1);

namespace HeavyWorld\DoctrineUow;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PDO;
use RuntimeException;

/**
 * Disposable PostgreSQL schema plus a metered Doctrine EntityManager for the
 * unit-of-work experiment. Doctrine stays a development dependency: nothing
 * outside this experiment loads these classes.
 */
final class DoctrineWorld
{
    private function __construct(
        public readonly EntityManager $em,
        public readonly Connection $connection,
        public readonly ControlMeter $meter,
        public readonly string $schema,
        private readonly PDO $admin,
    ) {}

    /** @return array{0:DoctrineWorld,1:ControlMeter} */
    public static function create(string $schema): array
    {
        if (!preg_match('/^[a-z0-9_]+$/', $schema) || strlen($schema) > 60) {
            throw new RuntimeException('Invalid doctrine schema name');
        }
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($dsn, $user, $password, $options);
        $admin->exec('CREATE SCHEMA ' . $schema);
        try {
            $installer = new PDO($dsn, $user, $password, $options);
            $installer->exec('SET search_path TO ' . $schema);
            $installer->exec((string) file_get_contents(dirname(__DIR__, 2) . '/schema.sql'));
            return self::connect($schema, $admin);
        } catch (\Throwable $error) {
            $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            throw $error;
        }
    }

    /**
     * Attach a metered EntityManager to a schema that already exists — the
     * experiment builds its reference world through the real kaly services
     * first, then layers Doctrine on the same tables.
     *
     * @return array{0:DoctrineWorld,1:ControlMeter}
     */
    public static function connect(string $schema, ?PDO $admin = null): array
    {
        $dsn = getenv('HEAVY_WORLD_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=heavy_world_test';
        $user = getenv('HEAVY_WORLD_USER') ?: 'heavy';
        $password = getenv('HEAVY_WORLD_PASSWORD') ?: 'heavy';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin ??= new PDO($dsn, $user, $password, $options);
        {
            $meter = new ControlMeter();
            $dbalConfig = new DbalConfiguration();
            $dbalConfig->setMiddlewares([$meter]);
            [$host, $port, $dbname] = self::parseDsn($dsn);
            $connection = DriverManager::getConnection([
                'driver' => 'pdo_pgsql',
                'host' => $host,
                'port' => $port,
                'dbname' => $dbname,
                'user' => $user,
                'password' => $password,
            ], $dbalConfig);
            $connection->executeStatement('SET search_path TO ' . $schema);

            $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/DoctrineUow/Entity'], true);
            $config->enableNativeLazyObjects(true);
            $em = new EntityManager($connection, $config);
            $world = new self($em, $connection, $meter, $schema, $admin);
            return [$world, $meter];
        }
    }

    public function drop(): void
    {
        if ($this->em->isOpen()) {
            $this->em->close();
        }
        $this->admin->exec('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
    }

    /** @return array{0:string,1:int,2:string} */
    private static function parseDsn(string $dsn): array
    {
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^pgsql:/', '', $dsn)) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$key] = $value;
        }
        return [$parts['host'] ?? '127.0.0.1', (int) ($parts['port'] ?? 5432), $parts['dbname'] ?? 'heavy_world_test'];
    }
}
