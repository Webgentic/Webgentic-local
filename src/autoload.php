<?php

declare(strict_types=1);

/**
 * Fallback PSR-4 autoloader.
 *
 * Composer is the documented way to install (see INSTALL.md) and `composer.json` carries the
 * same PSR-4 map. This file lets a clone run without `composer install`, so the code and the
 * test suite work on a fresh clone with no network.
 *
 * If Composer's autoloader is present, it is used and this file does nothing else.
 */

if (!defined('WGL_ROOT')) {
    define('WGL_ROOT', dirname(__DIR__));
}

$composer = WGL_ROOT . '/vendor/autoload.php';
if (is_file($composer)) {
    require $composer;
    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Webgentic\\Local\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = WGL_ROOT . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
