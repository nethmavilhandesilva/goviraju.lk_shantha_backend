<?php
// Uploaded by the GitHub Actions pipeline next to deploy.zip.
// Extracts the release, clears caches and runs migrations.

$token = '__DEPLOY_TOKEN__';

// Buffer output so the status code can still be changed after echoing progress
ob_start();
header('Content-Type: text/plain');

if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || ! hash_equals($token, $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '')) {
    http_response_code(403);
    exit("Forbidden\n");
}

set_time_limit(600);
ignore_user_abort(true);

$base = __DIR__;
$zipFile = $base . '/deploy.zip';

if (! is_file($zipFile)) {
    http_response_code(500);
    exit("deploy.zip not found\n");
}

$zip = new ZipArchive();
if ($zip->open($zipFile) !== true) {
    http_response_code(500);
    exit("Could not open deploy.zip\n");
}
if (! $zip->extractTo($base)) {
    http_response_code(500);
    exit("Could not extract deploy.zip\n");
}
$zip->close();
unlink($zipFile);
echo "Extracted release\n";

// Extracting a release does not delete files that were removed from the project
foreach (['app/Http/Controllers/WhatsAppController.php', 'app/Services/WhatsAppService.php',
          'database/migrations/2026_12_18_000000_create_whatsapp_tables.php'] as $file) {
    if (is_file($base . '/' . $file)) {
        unlink($base . '/' . $file);
        echo "Removed $file\n";
    }
}

// Stale package/service/config caches can reference dev-only classes
foreach (glob($base . '/bootstrap/cache/*.php') as $file) {
    unlink($file);
}

foreach (['storage/framework/cache/data', 'storage/framework/sessions',
          'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
    if (! is_dir($base . '/' . $dir)) {
        mkdir($base . '/' . $dir, 0775, true);
    }
}

try {
    require $base . '/vendor/autoload.php';
    $app = require $base . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

    // Tables created outside migrations already exist on the server: only add what is missing
    $kernel->call('migrate:safe');
    echo $kernel->output();

    $kernel->call('optimize:clear');
    echo $kernel->output();

    // Make PHP load the newly uploaded code instead of cached copies of the old files
    if (function_exists('opcache_reset')) {
        opcache_reset();
        echo "OPcache cleared\n";
    }

    if (! file_exists($base . '/public/storage')) {
        $kernel->call('storage:link');
        echo $kernel->output();
    }
} catch (Throwable $e) {
    http_response_code(500);
    exit('Artisan failed: ' . $e->getMessage() . "\n");
}

echo "Deploy finished\n";
