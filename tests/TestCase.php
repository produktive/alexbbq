<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function loadConfigWithEnv(string $name, array $values): array
    {
        $server = $_SERVER;
        $env = $_ENV;

        try {
            $_SERVER = $values + $server;
            $_ENV = $values + $env;

            return require config_path($name.'.php');
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
