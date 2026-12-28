<?php

namespace Siberian;

/**
 * A path that came from outside, resolved and kept inside the directories it may name.
 *
 * Why: checking that a path starts with "/var/tmp" is not enough, "/var/tmp/../../app/configs/app.ini" starts with it
 * too. The check has to be on the real path, after the dots and the symbolic links are resolved.
 */
class SafePath
{
    /**
     * @param mixed $path as received
     * @param string[] $roots the directories it may be in (a root that does not exist allows nothing)
     * @param string[]|null $extensions lowercase, without the dot; null allows any (the caller already limits where
     *     the file can be, so this is only needed when the roots alone are wider than what should be served)
     * @return string|null the real path of an existing file below one of the roots, null otherwise
     */
    public static function file($path, array $roots, $extensions = null)
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return null;
        }

        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            return null;
        }

        if ($extensions !== null) {
            $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));
            if (!in_array($extension, $extensions, true)) {
                return null;
            }
        }

        foreach ($roots as $root) {
            $realRoot = is_string($root) ? realpath($root) : false;
            if ($realRoot === false) {
                continue;
            }
            $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strpos($real, $prefix) === 0) {
                return $real;
            }
        }

        return null;
    }

    /**
     * A name for the Content-Disposition header: no directory, no quote, no control character.
     *
     * @param mixed $name
     * @param string $default
     * @return string
     */
    public static function downloadName($name, $default = 'download')
    {
        $name = is_string($name) ? basename(str_replace('\\', '/', $name)) : '';
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f"\\\\;]+/', '', $name));

        return $name === '' || $name === '.' || $name === '..' ? $default : $name;
    }

    /**
     * The no-directory-component form of a name, for concatenating onto an already-trusted base
     * directory (e.g. "$knownSafeDir . '/' . SafePath::baseName($userValue)"). Unlike a bare
     * basename() call, a value that IS a traversal segment once the directory part is stripped
     * ("..", ".", "") is refused rather than passed through: basename('..') returns '..'
     * unchanged, which would still climb one directory when concatenated.
     *
     * @param mixed $name
     * @return string|null the safe name, or null if there is none to use
     */
    public static function baseName($name)
    {
        if (!is_string($name) || $name === '' || strpos($name, "\0") !== false) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $name));

        return $name === '' || $name === '.' || $name === '..' ? null : $name;
    }

    /**
     * A candidate directory, possibly not created yet, kept inside the directories it may be in.
     *
     * Unlike self::file(), the target is not required to already exist (callers often mkdir() it
     * on first use), so it cannot be run through realpath() directly. Instead the path is
     * resolved lexically -- "." and ".." segments are collapsed as plain string arithmetic,
     * without touching the filesystem -- and the result is checked against the REAL (symlink
     * resolved) path of each allowed root. Only the roots need to exist.
     *
     * @param mixed $path as received
     * @param string[] $roots the directories it may be in, or below (a root that does not exist
     *     allows nothing)
     * @return string|null the resolved absolute path, with a trailing separator, if it is one of
     *     the roots or below one of them; null otherwise
     */
    public static function dir($path, array $roots)
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return null;
        }

        $normalized = self::collapse($path);
        if ($normalized === null) {
            return null;
        }

        foreach ($roots as $root) {
            $realRoot = is_string($root) ? realpath($root) : false;
            if ($realRoot === false) {
                continue;
            }
            $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR);
            if ($normalized === $realRoot || strpos($normalized . DIRECTORY_SEPARATOR, $realRoot . DIRECTORY_SEPARATOR) === 0) {
                return $normalized . DIRECTORY_SEPARATOR;
            }
        }

        return null;
    }

    /**
     * Collapse "." and ".." segments of an absolute path by plain string arithmetic (no
     * filesystem access, the path may not exist). A relative path, or one whose ".." climbs
     * above the root, has no absolute collapsed form and returns null.
     *
     * @param string $path
     * @return string|null
     */
    private static function collapse($path)
    {
        $path = str_replace('\\', '/', $path);
        if (strpos($path, '/') !== 0) {
            return null;
        }

        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (empty($kept)) {
                    return null;
                }
                array_pop($kept);
                continue;
            }
            $kept[] = $segment;
        }

        return '/' . implode('/', $kept);
    }
}
