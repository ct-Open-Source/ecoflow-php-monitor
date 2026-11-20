<?php

namespace EcoFlow;

class Debug
{
    public static bool $enabled = false;

    public static function log(string $title, mixed $value): void
    {
        if (!self::$enabled) {
            return;
        }

        echo PHP_EOL;
        echo "==================================" . PHP_EOL;
        echo $title . PHP_EOL;
        echo "==================================" . PHP_EOL;

        if (is_array($value)) {

            print_r($value);

        } else {

            var_dump($value);

        }

        echo PHP_EOL;
    }
}