<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

// Also resolve Laravel's effective configuration: exported variables and
// DB_URL can override a syntactically valid .env.e2e. Do not open a connection.
function assertIsolatedE2eRuntime(bool $allowRelativeTarget = false): void
{
    $target = 'database/e2e.sqlite';
    $absolute = base_path($target);
    $sqlite = config('database.connections.sqlite');
    $allowedTargets = $allowRelativeTarget ? [$target, $absolute] : [$absolute];

    if (! app()->environment('e2e') || config('app.env') !== 'e2e' || app()->environmentFile() !== '.env.e2e'
        || config('database.default') !== 'sqlite' || ($sqlite['driver'] ?? null) !== 'sqlite'
        || ! in_array($sqlite['database'] ?? null, $allowedTargets, true) || ! empty($sqlite['url'])
        || ($sqlite['foreign_key_constraints'] ?? null) !== true
        || app()->configurationIsCached() || realpath(database_path()) !== base_path('database')) {
        throw new RuntimeException('Refusing to run outside the isolated E2E SQLite environment.');
    }

    foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
        $file = base_path($target.$suffix);
        if (is_link($file) || (file_exists($file) && (! is_file($file) || lstat($file)['nlink'] !== 1))) {
            throw new RuntimeException('Refusing a linked or non-regular E2E SQLite file.');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        require __DIR__.'/../vendor/autoload.php';
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        // Check the derived file before the shell pins the absolute path.
        // Fixture code calls the stricter default before opening the DB.
        assertIsolatedE2eRuntime(allowRelativeTarget: true);
    } catch (Throwable $failure) {
        fwrite(STDERR, $failure->getMessage().PHP_EOL);
        exit(1);
    }
}
