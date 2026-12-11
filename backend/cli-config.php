<?php
declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;

// PDO and DBAL use the same libpq connection settings from Docker Compose.
$connection = DriverManager::getConnection([
    'driver' => 'pdo_pgsql',
    'user' => (string) getenv('ATELIER_DB_USER'),
    'password' => (string) getenv('ATELIER_DB_PASSWORD'),
]);

return DependencyFactory::fromConnection(new ConfigurationArray([
    'migrations_paths' => ['Atelier\\Migrations' => __DIR__.'/migrations'],
    'all_or_nothing' => true,
]), new ExistingConnection($connection));
