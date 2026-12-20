<?php

/** A cached config ignores the test database in phpunit.xml, so tests would hit the real one. */
if (is_file(dirname(__DIR__).'/bootstrap/cache/config.php')) {
    fwrite(STDERR, PHP_EOL.'Config is cached: run php artisan config:clear. Tests would hit the real database.'.PHP_EOL);
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
