<?php

/*
 * The two edits a developer makes to the blog to add a Filament panel: register the panel provider and let the
 * blog's users into it (FilamentUser). Idempotent; fails loudly when the blog changed shape.
 */

$root = $argv[1] ?? '.';

$providers = "{$root}/bootstrap/providers.php";
$source = file_get_contents($providers);
if (! str_contains($source, 'AdminPanelProvider')) {
    $source = str_replace("return [\n", "return [\n    App\\Providers\\Filament\\AdminPanelProvider::class,\n", $source, $count);
    if ($count !== 1) {
        fwrite(STDERR, "bootstrap/providers.php: unexpected shape\n");
        exit(1);
    }
    file_put_contents($providers, $source);
}

$user = "{$root}/app/User.php";
$source = file_get_contents($user);
if (! str_contains($source, 'FilamentUser')) {
    $source = preg_replace('/class User extends Eloquent implements ([^\n{]+)/', 'class User extends Eloquent implements \\Filament\\Models\\Contracts\\FilamentUser, $1', $source, 1, $count);
    if ($count !== 1) {
        fwrite(STDERR, "app/User.php: unexpected shape\n");
        exit(1);
    }
    $source = preg_replace('/\n}\s*$/', <<<'PHP'


    /**
     * Every user of the blog may administer it (the blog has no roles); a user without an email is refused.
     */
    public function canAccessPanel(\Filament\Panel $panel): bool
    {
        return filled($this->email);
    }
}

PHP, $source, 1);
    file_put_contents($user, $source);
}
