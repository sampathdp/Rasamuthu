<?php
/**
 * One-shot release installer for shared hosting (uploaded by .github/workflows/deploy.yml).
 *
 * CI uploads release.zip (next to the document root, never inside it) and this file (into the document
 * root), POSTs here with the deploy token over HTTPS, and this script unpacks the release, swaps the code
 * directories in place, migrates the database, rebuilds the Laravel caches and deletes itself and the zip.
 *
 * Layout on the server (all relative to the document root, i.e. the folder this file is in):
 *   .                      static Next.js export (site/ in the zip) + laravel.php, the API entry point
 *   downloads/mobile       Android APK + latest.json, published by the workflow; never touched here
 *   __APP_DIR_REL__        Laravel application (app/ in the zip), outside the document root; its .env
 *                          is created by hand on the server and is never written or overwritten here
 *   ../release.zip         the uploaded release
 *
 * - Directories in SITE_REPLACE / APP_REPLACE are swapped whole (no stale files left behind).
 * - Everything else is merged: files are overwritten, nothing on the server is deleted. That keeps
 *   storage/ (uploads, logs, sessions) and downloads/ intact.
 *
 * POST fields (all optional): first_install=1, admin_username, admin_email
 *   first_install runs DatabaseSeeder (production-safe reference data, roles and permissions, never demo
 *   data). With admin_username it also creates the super administrator with a generated password that is
 *   printed once in the log; the account must change it at first sign-in. Both steps refuse to run once
 *   any user exists.
 *
 * __TOKEN_SHA256__ and __APP_DIR_REL__ are replaced at build time.
 */

declare(strict_types=1);

const EXPECTED_TOKEN_HASH = '__TOKEN_SHA256__';
const APP_DIR_REL = '__APP_DIR_REL__';
const ZIP_REL = '../release.zip';

const SITE_REPLACE = ['_next'];
const APP_REPLACE = ['app', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes', 'vendor'];
const APP_WRITABLE = [
    'storage/app/private', 'storage/app/public', 'storage/framework/cache/data', 'storage/framework/sessions',
    'storage/framework/views', 'storage/logs', 'bootstrap/cache',
];

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$root = __DIR__;
$zip = $root . '/' . ZIP_REL;
$appDir = $root . '/' . APP_DIR_REL;

$given = (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || strlen(EXPECTED_TOKEN_HASH) !== 64
    || !hash_equals(EXPECTED_TOKEN_HASH, hash('sha256', $given))) {
    http_response_code(404);
    exit;
}

ignore_user_abort(true);
@set_time_limit(0);
@ini_set('memory_limit', '512M');

$log = [];

function rrmdir(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            rrmdir($path . '/' . $entry);
        }
    }
    @rmdir($path);
}

function ensure_dir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create $dir");
    }
}

/** Moves the release tree $src onto the live tree $dst. $rel is the path relative to the tree root. */
function install_tree(string $src, string $dst, string $rel, array $replace): void
{
    ensure_dir($dst);
    foreach (scandir($src) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.env') {
            continue;
        }
        $from = "$src/$entry";
        $to = "$dst/$entry";
        $path = $rel === '' ? $entry : "$rel/$entry";

        if (is_dir($from) && in_array($path, $replace, true)) {
            $old = "$dst/_old_{$entry}_" . bin2hex(random_bytes(4));
            if (file_exists($to) && !rename($to, $old)) {
                throw new RuntimeException("Cannot move aside $path");
            }
            if (!rename($from, $to)) {
                if (file_exists($old)) {
                    rename($old, $to); // roll this directory back
                }
                throw new RuntimeException("Cannot install $path");
            }
            rrmdir($old);
        } elseif (is_dir($from)) {
            install_tree($from, $to, $path, $replace);
        } elseif (!rename($from, $to)) {
            throw new RuntimeException("Cannot write $path");
        }
    }
}

/**
 * Database and caches, in-process (shared hosting often disables exec()).
 * A failed migration or seeding step fails the deploy. Failing to build the caches does not: the partial
 * caches are removed and Laravel runs uncached. The config cache bakes in the .env file, so after editing
 * the server's .env, deploy again (or delete bootstrap/cache/config.php) for the change to take effect.
 */
function finish_laravel(string $app, array &$log): void
{
    if (!is_file("$app/.env")) {
        $log[] = 'WARNING: no .env in the app folder - migrations and caches skipped; the API will not work until it exists';
        return;
    }
    require_once "$app/vendor/autoload.php";
    $laravel = require "$app/bootstrap/app.php";
    $kernel = $laravel->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    $run = static function (string $command, array $options = []) use ($kernel): string {
        if ($kernel->call($command, $options) !== 0) {
            throw new RuntimeException("$command failed: " . trim($kernel->output()));
        }
        return trim($kernel->output());
    };

    $log[] = 'migrate: ' . $run('migrate', ['--force' => true]);

    if (($_POST['first_install'] ?? '') === '1') {
        if (App\Modules\Identity\Models\User::withTrashed()->exists()) {
            $log[] = 'first install skipped: users already exist';
        } else {
            $run('db:seed', ['--force' => true]);
            $log[] = 'seeded reference data, roles and permissions';
            $username = trim((string) ($_POST['admin_username'] ?? ''));
            if ($username !== '') {
                $options = ['--username' => $username, '--generate-password' => true];
                $email = strtolower(trim((string) ($_POST['admin_email'] ?? '')));
                if ($email !== '') {
                    $options['--email'] = $email;
                }
                $log[] = 'create-admin: ' . $run('erp:create-admin', $options);
            }
        }
    }

    try {
        foreach (['config:cache', 'route:cache', 'event:cache'] as $command) {
            $run($command);
        }
        $log[] = 'built Laravel config, route and event caches';
    } catch (Throwable $e) {
        foreach (glob("$app/bootstrap/cache/{config,routes-v7,events}.php", GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        $log[] = 'WARNING: Laravel caches not built (' . $e->getMessage() . '); the API runs uncached';
    }
    try {
        Illuminate\Support\Facades\Cache::flush();
    } catch (Throwable) {
        // the cache store may be the database before its table exists; not worth failing a deploy for
    }
}

$stage = dirname($root) . '/_release_' . bin2hex(random_bytes(6));
$status = 200;

try {
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('PHP zip extension (ZipArchive) is not available');
    }
    $archive = new ZipArchive();
    if ($archive->open($zip) !== true) {
        throw new RuntimeException('Cannot open release.zip');
    }
    if (!$archive->extractTo($stage)) {
        throw new RuntimeException('Extraction failed');
    }
    $archive->close();

    // MultiPHP Manager keeps the domain's PHP version in a managed block of the document root .htaccess;
    // the release ships its own .htaccess, so carry that block over or the site falls back to the default PHP.
    $phpBlock = '';
    if (is_file("$root/.htaccess") && preg_match('/^# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler, do not edit\R?/ms', (string) file_get_contents("$root/.htaccess"), $m) === 1) {
        $phpBlock = $m[0];
    }

    install_tree("$stage/site", $root, '', SITE_REPLACE);
    if ($phpBlock !== '' && is_file("$root/.htaccess") && !str_contains((string) file_get_contents("$root/.htaccess"), 'cPanel-generated handler')) {
        file_put_contents("$root/.htaccess", "\n" . $phpBlock, FILE_APPEND);
        $log[] = 'kept the cPanel PHP handler block in .htaccess';
    }
    install_tree("$stage/app", $appDir, '', APP_REPLACE);
    foreach (APP_WRITABLE as $dir) {
        ensure_dir("$appDir/$dir");
        @chmod("$appDir/$dir", 0775);
    }
    $log[] = 'installed site and application files';

    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    finish_laravel($appDir, $log);

    foreach ($log as $line) {
        echo "- $line\n";
    }
    echo "OK: release installed\n";
} catch (Throwable $e) {
    $status = 500;
    foreach ($log as $line) {
        echo "- $line\n";
    }
    echo 'FAILED: ' . mb_substr($e->getMessage(), 0, 1500) . "\n";
} finally {
    rrmdir($stage);
    @unlink($zip);
    @unlink(__FILE__);
}

http_response_code($status);
