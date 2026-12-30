<?php

namespace CoenJacobs\Mozart\Autoload;

/**
 * Normalizes package-relative autoload paths.
 */
final class PathHelper
{
    /**
     * Normalize a path to forward slashes.
     */
    private function normalize(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;

        return $normalized;
    }

    /**
     * Remove redundant ./ segments without resolving parent directories or stripping a trailing slash.
     */
    public function normalizePackagePath(string $path): string
    {
        $normalized = $this->normalize($path);
        return preg_replace('#(^|/)(?:\./)+#', '$1', $normalized) ?? $normalized;
    }
}
