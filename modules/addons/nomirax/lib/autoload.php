<?php
/**
 * PSR-4 style autoloader for NomiraX\Whmcs\* (no Composer needed on the WHMCS server).
 */
spl_autoload_register(function ($class) {
    $prefix = 'NomiraX\\Whmcs\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
