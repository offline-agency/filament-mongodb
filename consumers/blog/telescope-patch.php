<?php

/*
 * After `php artisan telescope:install`: Telescope stores its entries in its own SQLite connection (registered by
 * App\Providers\TelescopeServiceProvider), never in the blog's MongoDB database. Idempotent.
 */

$file = ($argv[1] ?? '.').'/config/telescope.php';
$source = file_get_contents($file);
$from = "'connection' => env('DB_CONNECTION', 'mysql'),";
$to = "'connection' => env('TELESCOPE_DB_CONNECTION', 'telescope'),";

if (! str_contains($source, $to)) {
    if (substr_count($source, $from) !== 1) {
        fwrite(STDERR, "config/telescope.php: unexpected shape\n");
        exit(1);
    }
    file_put_contents($file, str_replace($from, $to, $source));
}
