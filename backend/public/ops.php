<?php

/*
|--------------------------------------------------------------------------
| Deploy-time maintenance endpoint
|--------------------------------------------------------------------------
| Shared cPanel hosting gives no SSH, so the GitHub Actions deploy calls this
| file over HTTPS to run the few artisan commands a release needs.
|
| Authentication: the X-Ops-Token header must equal OPS_TOKEN from the server's
| .env (config erp.ops_token). A query-string token is never accepted, so it
| cannot leak into access logs. With OPS_TOKEN unset or shorter than 32
| characters every request is refused, which is the case on development machines.
|
| Actions (?action=...):
|   GET  reset         clear config/route/view/event caches and reset OPcache (default)
|   GET  fix-storage   create the storage/ and bootstrap/cache directories Laravel writes to
|   POST migrate       migrate --force for the files in the "paths" form field (comma separated)
|   POST migrate-all   migrate --force for every pending migration (first install)
|   POST seed          db:seed --force (DatabaseSeeder runs production-safe seeders only)
|   POST create-admin  erp:create-admin with a generated password ("username", optional "email")
*/

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function ops_reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$expected = (string) config('erp.ops_token', '');
$given = (string) ($_SERVER['HTTP_X_OPS_TOKEN'] ?? '');
if (strlen($expected) < 32 || ! hash_equals($expected, $given)) {
    ops_reply(403, ['error' => 'forbidden']);
}

$action = (string) ($_GET['action'] ?? 'reset');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$writeActions = ['migrate', 'migrate-all', 'seed', 'create-admin'];
if (in_array($action, $writeActions, true) && $method !== 'POST') {
    ops_reply(405, ['error' => "action {$action} requires POST"]);
}

/** Runs an artisan command and returns [exit code, output]. */
$artisan = function (string $command, array $parameters = []) use ($kernel): array {
    $code = $kernel->call($command, $parameters);

    return [$code, trim($kernel->output())];
};

try {
    switch ($action) {
        case 'reset':
            $results = [];
            foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
                [$code] = $artisan($command);
                $results[$command] = $code === 0 ? 'ok' : "exit {$code}";
            }
            $results['opcache_reset'] = function_exists('opcache_reset') ? (opcache_reset() ? 'ok' : 'failed') : 'not available';
            ops_reply(200, ['action' => 'reset', 'results' => $results]);

            // no break: ops_reply exits
        case 'fix-storage':
            $created = [];
            foreach ([
                'storage/app/private',
                'storage/app/public',
                'storage/framework/cache/data',
                'storage/framework/sessions',
                'storage/framework/testing',
                'storage/framework/views',
                'storage/logs',
                'bootstrap/cache',
            ] as $dir) {
                $path = base_path($dir);
                if (! is_dir($path)) {
                    if (! mkdir($path, 0755, true) && ! is_dir($path)) {
                        ops_reply(500, ['error' => "could not create {$dir}"]);
                    }
                    $created[] = $dir;
                }
            }
            ops_reply(200, ['action' => 'fix-storage', 'created' => $created]);

            // no break: ops_reply exits
        case 'migrate':
            $paths = array_values(array_filter(array_map('trim', explode(',', (string) ($_POST['paths'] ?? '')))));
            if ($paths === []) {
                ops_reply(422, ['error' => 'no migration paths given']);
            }
            foreach ($paths as $path) {
                if (preg_match('#^database/migrations/[A-Za-z0-9_.\-]+\.php$#', $path) !== 1 || ! is_file(base_path($path))) {
                    ops_reply(422, ['error' => "invalid or missing migration path: {$path}"]);
                }
            }
            [$code, $output] = $artisan('migrate', ['--force' => true, '--path' => $paths]);
            ops_reply(200, $code === 0
                ? ['action' => 'migrate', 'paths' => $paths, 'output' => $output]
                : ['action' => 'migrate', 'paths' => $paths, 'output' => $output, 'error' => "migrate exited with {$code}"]);

            // no break: ops_reply exits
        case 'migrate-all':
            [$code, $output] = $artisan('migrate', ['--force' => true]);
            ops_reply(200, $code === 0
                ? ['action' => 'migrate-all', 'output' => $output]
                : ['action' => 'migrate-all', 'output' => $output, 'error' => "migrate exited with {$code}"]);

            // no break: ops_reply exits
        case 'seed':
            [$code, $output] = $artisan('db:seed', ['--force' => true]);
            ops_reply(200, $code === 0
                ? ['action' => 'seed', 'output' => $output]
                : ['action' => 'seed', 'output' => $output, 'error' => "db:seed exited with {$code}"]);

            // no break: ops_reply exits
        case 'create-admin':
            $parameters = ['--username' => (string) ($_POST['username'] ?? ''), '--generate-password' => true];
            $email = trim((string) ($_POST['email'] ?? ''));
            if ($email !== '') {
                $parameters['--email'] = $email;
            }
            [$code, $output] = $artisan('erp:create-admin', $parameters);
            ops_reply(200, $code === 0
                ? ['action' => 'create-admin', 'output' => $output]
                : ['action' => 'create-admin', 'output' => $output, 'error' => "erp:create-admin exited with {$code}"]);

            // no break: ops_reply exits
        default:
            ops_reply(400, ['error' => "unknown action {$action}"]);
    }
} catch (Throwable $e) {
    ops_reply(500, ['action' => $action, 'error' => get_class($e).': '.$e->getMessage()]);
}
