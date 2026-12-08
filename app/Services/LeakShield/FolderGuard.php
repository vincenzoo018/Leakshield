<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Folder;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Keeps scanning inside the approved folders: a folder must lie under one of config('leakshield.allowed_roots'),
 * and every file listed must really be inside its folder (symbolic links leading elsewhere are skipped).
 */
class FolderGuard
{
    /** @return string[] real paths of the allowed roots that exist */
    public function roots(): array
    {
        $roots = [];
        foreach ((array) config('leakshield.allowed_roots', []) as $root) {
            if (is_string($root) && $root !== '') {
                if (!is_dir($root)) {
                    @mkdir($root, 0775, true);
                }
                if ($real = realpath($root)) {
                    $roots[] = $real;
                }
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * The real path of a folder an Administrator wants to approve, or an error message.
     * A relative path is taken from the first allowed root.
     *
     * @return array{0: ?string, 1: ?string} [real path, error]
     */
    public function resolve(string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            return [null, 'Enter the folder path.'];
        }
        if (str_contains($path, "\0")) {
            return [null, 'The path is not valid.'];
        }

        $roots = $this->roots();
        if (!$this->isAbsolute($path) && $roots) {
            $path = $roots[0] . DIRECTORY_SEPARATOR . ltrim($path, '\\/');
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            return [null, 'The folder does not exist on the server.'];
        }
        if (!is_readable($real)) {
            return [null, 'The folder cannot be read by the web server.'];
        }
        if (!$this->insideRoots($real)) {
            return [null, 'Only folders inside the approved LeakShield roots may be registered: ' . implode('; ', $roots) . '.'];
        }

        return [$real, null];
    }

    public function insideRoots(string $realPath): bool
    {
        foreach ($this->roots() as $root) {
            if ($this->within($realPath, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Files of an approved folder that the scan may read.
     *
     * @return array{files: array<int, array{path: string, relative: string, name: string, ext: string, size: int}>, skipped: array<int, array{relative: string, reason: string}>}
     */
    public function listFiles(Folder $folder, int $limit): array
    {
        $files = [];
        $skipped = [];
        $base = realpath($folder->path);
        if ($base === false || !is_dir($base) || !$this->insideRoots($base)) {
            return ['files' => [], 'skipped' => [['relative' => $folder->path, 'reason' => 'Folder missing or outside the approved roots']]];
        }

        $allowed = array_map('strtolower', (array) $folder->allowed_extensions);
        $maxBytes = max(1, (int) config('leakshield.max_file_mb', 20)) * 1024 * 1024;

        $iterator = $folder->recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS))
            : new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS);

        /** @var SplFileInfo $info */
        foreach ($iterator as $info) {
            if (!$info->isFile()) {
                continue;
            }
            $real = $info->getRealPath();
            $relative = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($base))), '/');
            if ($real === false || !$this->within($real, $base)) {
                $skipped[] = ['relative' => $relative, 'reason' => 'Link to a location outside the folder'];
                continue;
            }
            if (str_starts_with($info->getFilename(), '~$') || str_starts_with($info->getFilename(), '.')) {
                continue; // Office lock files and hidden files
            }
            $ext = strtolower($info->getExtension());
            if (!in_array($ext, $allowed, true)) {
                continue; // Not an allowed type for this folder: not part of the scan at all
            }
            if ($info->getSize() > $maxBytes) {
                $skipped[] = ['relative' => $relative, 'reason' => 'Larger than ' . config('leakshield.max_file_mb') . ' MB'];
                continue;
            }
            if (count($files) >= $limit) {
                $skipped[] = ['relative' => $relative, 'reason' => "Scan limit of {$limit} files reached"];
                continue;
            }
            $files[] = ['path' => $real, 'relative' => $relative, 'name' => $info->getFilename(), 'ext' => $ext, 'size' => (int) $info->getSize()];
        }

        usort($files, fn ($a, $b) => strcmp($a['relative'], $b['relative']));

        return ['files' => $files, 'skipped' => $skipped];
    }

    private function within(string $path, string $root): bool
    {
        $norm = fn (string $p) => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p), '/');
        $p = $norm($path);
        $r = $norm($root);

        return $p === $r || str_starts_with($p, $r . '/');
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || (bool) preg_match('/^[A-Za-z]:[\\\\\/]/', $path);
    }
}
