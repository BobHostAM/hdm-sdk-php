<?php
/** For projects without Composer: require this file once. */
spl_autoload_register(static function (string $class): void {
    foreach (['BobFinances\\Hdm\\Sdk\\' => '/src/', 'BobFinances\\Hdm\\Core\\' => '/core/'] as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
