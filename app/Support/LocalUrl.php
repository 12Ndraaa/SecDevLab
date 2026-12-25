<?php

namespace App\Support;

class LocalUrl
{
    /**
     * Returns $url only when it is a path on this site. Browsers read a backslash as a slash and
     * drop tabs and newlines, so those are rejected as well as "//host".
     */
    public static function path(mixed $url, string $fallback): string
    {
        $url = is_string($url) ? trim($url, ' ') : '';

        return preg_match('#^/(?!/)[^\\\\\x00-\x1f\x7f]*\z#', $url) === 1 ? $url : $fallback;
    }

    /** The previous page, unless the Referer header names another site. */
    public static function previous(string $fallback): string
    {
        $previous = url()->previous($fallback);

        return str_starts_with($previous.'/', url('/').'/') ? $previous : $fallback;
    }
}
