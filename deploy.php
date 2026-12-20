<?php

/*
 * Deployment recipe for Deployer 7 (https://deployer.org), run by the `deploy`
 * job of .github/workflows/ci.yml after the tests pass on `master`.
 *
 * This file is public and holds nothing about the server: host, user and path
 * come from the environment, which the workflow fills from the secrets of the
 * GitHub Environment `deployment`. To deploy by hand, export the same variables:
 *
 *   DEPLOY_HOST=… DEPLOY_USER=… DEPLOY_PATH=… dep deploy prod
 *
 * The server serves <deploy path>/current/public through nginx and PHP-FPM, and
 * holds <deploy path>/shared/.env.local with APP_ENV=prod and APP_SECRET.
 */

declare(strict_types=1);

namespace Deployer;

require 'recipe/symfony.php';

/**
 * A setting that only the environment may provide. Failing loudly beats
 * connecting to an empty hostname.
 */
function fromEnv(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if (false !== $value && '' !== $value) {
        return $value;
    }

    if (null !== $default) {
        return $default;
    }

    throw new \RuntimeException(sprintf('Set the environment variable %s (a secret of the GitHub Environment "deployment").', $name));
}

// The repository is public, so the server clones it over HTTPS without a deploy key.
set('repository', 'https://github.com/luklewluk/theta-master.git');
set('keep_releases', 3);

// PHP-FPM runs as the deploy user, which therefore already owns var/.
set('writable_mode', 'skip');

set('bin/php', fn (): string => fromEnv('DEPLOY_PHP', '/usr/bin/php8.5'));

// The server-wide composer can be too old for this PHP (composer 2.6 fails on
// PHP 8.5 in RemoteFilesystem), so the deploy keeps its own Composer 2 in .dep,
// checked against the published checksum on download and updated on every run.
set('bin/composer', static function (): string {
    $custom = getenv('DEPLOY_COMPOSER');
    if (false !== $custom && '' !== $custom) {
        return $custom;
    }

    $phar = '{{deploy_path}}/.dep/composer.phar';
    $url = 'https://getcomposer.org/download/latest-2.x/composer.phar';
    if (test("[ -f $phar ]")) {
        run("{{bin/php}} $phar self-update --2 --no-interaction");
    } else {
        run("curl -fsSL -o $phar.download $url && echo \"\$(curl -fsSL $url.sha256)  $phar.download\" | sha256sum -c - && mv $phar.download $phar");
    }

    return "{{bin/php}} $phar";
});
set('composer_options', '--verbose --prefer-dist --no-progress --no-interaction --no-dev --optimize-autoloader --classmap-authoritative');

// shared_files ['.env.local'] and shared_dirs ['var/log'] come from the Symfony recipe.
// var/share holds the downloaded market data and the game sessions: both must
// survive a release.
add('shared_dirs', ['var/share']);

host('prod')
    ->setHostname(fromEnv('DEPLOY_HOST', '-'))
    ->setRemoteUser(fromEnv('DEPLOY_USER', '-'))
    ->setDeployPath(fromEnv('DEPLOY_PATH', '-'))
    ->set('labels', ['stage' => 'prod']);

// The hostname is read lazily above so `dep tree` works anywhere; a real run
// must have every value.
task('deploy:check_env', static function (): void {
    foreach (['DEPLOY_HOST', 'DEPLOY_USER', 'DEPLOY_PATH'] as $name) {
        fromEnv($name);
    }
})->desc('Checks that the server settings came from the environment');
before('deploy:info', 'deploy:check_env');

// The composer scripts download the importmap packages; production serves the
// compiled files from public/assets, so they are built before `current` switches.
desc('Compiles the assets');
task('deploy:asset_map', static function (): void {
    run('{{bin/console}} asset-map:compile {{console_options}}');
});
after('deploy:vendors', 'deploy:asset_map');

// No PHP-FPM reload and no sudo: nginx passes $realpath_root, so every release
// is a new path and opcache compiles it fresh even with validate_timestamps
// off. Old releases' entries stay in opcache memory until PHP-FPM restarts.

after('deploy:failed', 'deploy:unlock');
