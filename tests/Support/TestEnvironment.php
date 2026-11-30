<?php

namespace AmeiseTests\Support;

use Illuminate\Container\Container;

/**
 * Gemeinsamer Zustand der globalen Stubs (storage_path, config, auth …).
 */
class TestEnvironment
{
    /** @var string */
    public static $storage;

    /** @var array */
    public static $config = [];

    /** @var Container */
    public static $app;

    /** @var object|null */
    public static $user;
}
