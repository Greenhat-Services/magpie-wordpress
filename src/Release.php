<?php

namespace Magpie\WordPress;

/**
 * Finds the release of the running code when none is configured: the git commit of the checkout.
 */
final class Release
{
    public static function detect(string $basePath): ?string
    {
        $gitDir = $basePath.DIRECTORY_SEPARATOR.'.git';
        $head = self::read($gitDir.DIRECTORY_SEPARATOR.'HEAD');

        if ($head === null) {
            return null;
        }

        if (self::isSha($head)) {
            return $head;
        }

        if (strncmp($head, 'ref: ', 5) !== 0) {
            return null;
        }

        $ref = substr($head, 5);

        // A ref is a path under .git; anything else (such as `../`) is not read.
        if (! preg_match('~^refs/[A-Za-z0-9._/-]+$~', $ref) || strpos($ref, '..') !== false) {
            return null;
        }

        $sha = self::read($gitDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $ref));

        if ($sha !== null && self::isSha($sha)) {
            return $sha;
        }

        foreach (explode("\n", self::read($gitDir.DIRECTORY_SEPARATOR.'packed-refs', 1048576) ?? '') as $line) {
            $line = rtrim($line);

            if (substr($line, -strlen($ref) - 1) === ' '.$ref && self::isSha($candidate = substr($line, 0, 40))) {
                return $candidate;
            }
        }

        return null;
    }

    private static function read(string $file, int $max = 8192): ?string
    {
        if (! @is_file($file) || ! @is_readable($file)) {
            return null;
        }

        $contents = @file_get_contents($file, false, null, 0, $max);

        return $contents === false ? null : trim($contents);
    }

    private static function isSha(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{40}$/', $value);
    }
}
