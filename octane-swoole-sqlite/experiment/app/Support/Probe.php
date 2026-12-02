<?php

namespace App\Support;

use WeakMap;

/**
 * Gives every object a stable serial number for as long as it lives in this worker.
 * spl_object_id() can be reused after an object is freed, so it can't prove identity.
 * Same number across requests = the exact same object in memory.
 */
final class Probe
{
    private static ?WeakMap $ids = null;

    private static int $next = 0;

    public static function id(object $object): int
    {
        self::$ids ??= new WeakMap;

        return self::$ids[$object] ??= ++self::$next;
    }
}
