<?php
// Seeds the sample hotel (feature db-seed-data). Run from Git Bash after db/schema.sql:
//   php db/seed.php [--config=<path>]
// Loads db/seed.sql and stores each technician's password_hash() from config
// seed.technician_passwords, in one transaction. Refuses (exit 1) before connecting while a
// password is missing, empty or CHANGE_ME, and refuses a non-empty database. Exit 2 on bad
// arguments. Never prints a password or a hash. Not web-reachable (outside public/).

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Config;
use App\Db\SeedError;
use App\Db\Seeder;

$configPath = APP_ROOT . '/config/config.php';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--config=') && strlen($arg) > strlen('--config=')) {
        $configPath = substr($arg, strlen('--config='));
        continue;
    }
    fwrite(STDERR, "Usage: php db/seed.php [--config=<path>]\n");
    exit(2);
}

try {
    $config = Config::load($configPath);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    // A parse error message may quote the config file: print the class only.
    fwrite(STDERR, 'Seed failed: could not load ' . $configPath . ' (' . get_class($e) . ").\n");
    exit(1);
}

try {
    $passwords = Seeder::technicianPasswords($config);

    $db = is_array($config['db'] ?? null) ? $config['db'] : [];
    $name = $db['name'] ?? null;
    if (!is_string($name) || trim($name) === '') {
        throw new SeedError('set db.name in config/config.php.');
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) ($db['host'] ?? '127.0.0.1'),
        (int) ($db['port'] ?? 3306),
        $name
    );
    $pdo = new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $counts = Seeder::run($pdo, APP_ROOT . '/db/seed.sql', $passwords);
    fwrite(STDOUT, Seeder::summary($name, $counts) . "\n");
    exit(0);
} catch (SeedError $e) {
    fwrite(STDERR, 'Seed refused: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
