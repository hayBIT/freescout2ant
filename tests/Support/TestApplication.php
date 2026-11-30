<?php

namespace AmeiseTests\Support;

use Illuminate\Container\Container;

/**
 * Laravel fragt bei Konsolen-Befehlen danach; FreeScout-Code ebenso.
 */
class TestApplication extends Container
{
    public function runningInConsole()
    {
        return true;
    }
}
