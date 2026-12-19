<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Support;

use Throwable;

use function strstr;

/**
 * Class name of a throwable that is safe to log: an anonymous class name carries a NUL byte followed by the path of
 * the file that defines it, which must not reach the logs.
 */
final class ExceptionClass
{
    /**
     * @return string The class name of the throwable, cut at the first NUL byte
     */
    public static function of(Throwable $e): string
    {
        $class = $e::class;

        return strstr($class, "\0", true) ?: $class;
    }
}
