<?php

namespace App\Modules\Engineering;

use RuntimeException;
use Symfony\Component\Finder\Finder;

/**
 * The committed checksum manifest for server migrations (ENG-5, Q-032), in sha256sum
 * format. Migrations are forward-repair only: an entry is never changed or removed,
 * and new migrations are appended.
 */
final class MigrationChecksums
{
    private const LINE = '/^([0-9a-f]{64})  (\S+\.php)$/';

    public function __construct(
        private readonly string $migrationsDir,
        private readonly string $manifestFile,
    ) {}

    /** @return list<string> every way the directory and the manifest disagree */
    public function problems(): array
    {
        [$manifest, $problems] = $this->readManifest();
        $files = $this->files();

        foreach ($manifest as $name => $checksum) {
            if (! isset($files[$name])) {
                $problems[] = "removed: {$name}";
            } elseif (! hash_equals($checksum, $files[$name])) {
                $problems[] = "changed: {$name}";
            }
        }

        foreach (array_keys(array_diff_key($files, $manifest)) as $name) {
            $problems[] = "not in manifest: {$name}";
        }

        return $problems;
    }

    /**
     * Appends new migrations to the manifest. Refuses while any existing entry is
     * changed, removed or unreadable.
     *
     * @return list<string> the files added
     */
    public function appendNew(): array
    {
        $blocking = array_values(array_filter($this->problems(), fn (string $p) => ! str_starts_with($p, 'not in manifest: ')));

        if ($blocking !== []) {
            throw new RuntimeException("Manifest not updated; existing migrations must not change:\n".implode("\n", $blocking));
        }

        [$manifest] = $this->readManifest();
        $new = array_diff_key($this->files(), $manifest);
        ksort($new);

        $lines = '';
        foreach ($new as $name => $checksum) {
            $lines .= "{$checksum}  {$name}\n";
        }

        if ($lines !== '') {
            file_put_contents($this->manifestFile, $lines, FILE_APPEND | LOCK_EX);
        }

        return array_keys($new);
    }

    /** @return array<string, string> file name => sha256 */
    private function files(): array
    {
        $files = [];

        foreach (Finder::create()->files()->in($this->migrationsDir)->depth(0)->name('*.php') as $file) {
            $files[$file->getFilename()] = hash_file('sha256', $file->getPathname());
        }

        ksort($files);

        return $files;
    }

    /** @return array{0: array<string, string>, 1: list<string>} */
    private function readManifest(): array
    {
        if (! is_file($this->manifestFile)) {
            return [[], ['manifest not found']];
        }

        $entries = [];
        $problems = [];

        foreach (file($this->manifestFile, FILE_IGNORE_NEW_LINES) as $i => $line) {
            if ($line === '') {
                continue;
            }

            if (! preg_match(self::LINE, $line, $m) || isset($entries[$m[2]])) {
                $problems[] = 'invalid manifest line '.($i + 1);

                continue;
            }

            $entries[$m[2]] = $m[1];
        }

        return [$entries, $problems];
    }
}
