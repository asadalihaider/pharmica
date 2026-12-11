<?php

namespace Tests\Feature\Engineering;

use App\Modules\Engineering\Exceptions\MigrationChecksumMismatch;
use App\Modules\Engineering\MigrationChecksums;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use ReflectionObject;
use Tests\TestCase;

class MigrationChecksumsTest extends TestCase
{
    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            File::deleteDirectory($this->tmp);
        }

        parent::tearDown();
    }

    /** A copy of the real migrations directory and manifest. */
    private function copyOfMigrations(): array
    {
        $this->tmp = sys_get_temp_dir().'/migrations-'.bin2hex(random_bytes(4));
        File::copyDirectory(database_path('migrations'), $this->tmp.'/migrations');
        File::copy(database_path('migrations.sha256'), $this->tmp.'/migrations.sha256');

        return [$this->tmp.'/migrations', $this->tmp.'/migrations.sha256'];
    }

    private function appliedCount(): int
    {
        return $this->fixture()->table('migrations')->count();
    }

    public function test_ENG_5_manifest_matches_migration_files(): void
    {
        $checksums = new MigrationChecksums(database_path('migrations'), database_path('migrations.sha256'));

        $this->assertNotEmpty(File::files(database_path('migrations')));
        $this->assertSame([], $checksums->problems());
        $this->assertSame(0, Artisan::call('migrations:checksums', ['--check' => true]));

        foreach (File::files(database_path('migrations')) as $file) {
            $this->assertMatchesRegularExpression(
                '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/',
                $file->getFilename(),
                'Migrations are versioned by a timestamped file name.',
            );
        }

        // Every applied migration recorded the checksum of its file at migrate time.
        $applied = $this->fixture()->table('migrations')->pluck('checksum', 'migration');
        $this->assertCount(count(File::files(database_path('migrations'))), $applied);
        foreach ($applied as $name => $checksum) {
            $this->assertSame(hash_file('sha256', database_path("migrations/{$name}.php")), $checksum, $name);
        }
    }

    public function test_ENG_5_changed_or_removed_migration_detected(): void
    {
        [$dir, $manifest] = $this->copyOfMigrations();
        $files = File::files($dir);

        File::append($files[0]->getPathname(), "\n// edited after release\n");
        File::delete($files[1]->getPathname());
        File::put($dir.'/2999_01_01_000000_not_in_manifest.php', "<?php\n");

        $problems = (new MigrationChecksums($dir, $manifest))->problems();

        $this->assertContains("changed: {$files[0]->getFilename()}", $problems);
        $this->assertContains("removed: {$files[1]->getFilename()}", $problems);
        $this->assertContains('not in manifest: 2999_01_01_000000_not_in_manifest.php', $problems);

        // --write adds new files only; it refuses while an existing entry differs (forward-repair only).
        $this->assertSame(1, Artisan::call('migrations:checksums', ['--write' => true, '--path' => $dir, '--manifest' => $manifest]));
        $this->assertStringNotContainsString('2999_01_01_000000', File::get($manifest));

        File::copy(database_path('migrations/'.$files[0]->getFilename()), $files[0]->getPathname());
        File::copy(database_path('migrations/'.$files[1]->getFilename()), $files[1]->getPathname());
        $this->assertSame(0, Artisan::call('migrations:checksums', ['--write' => true, '--path' => $dir, '--manifest' => $manifest]));
        $this->assertStringContainsString('2999_01_01_000000_not_in_manifest.php', File::get($manifest));
        $this->assertSame([], (new MigrationChecksums($dir, $manifest))->problems());
    }

    public function test_ENG_5_applied_checksum_mismatch_refuses_migrate(): void
    {
        [$dir] = $this->copyOfMigrations();
        $files = File::files($dir);
        $before = $this->appliedCount();

        // An already-applied migration whose file has changed.
        File::append($files[0]->getPathname(), "\n// edited after it ran\n");
        try {
            app(Migrator::class)->usingConnection('pgsql_owner', fn () => app(Migrator::class)->run([$dir]));
            $this->fail('migrate ran with a changed applied migration.');
        } catch (MigrationChecksumMismatch $e) {
            $this->assertStringContainsString($files[0]->getFilenameWithoutExtension().' has changed', $e->getMessage());
        }

        // An already-applied migration whose file is gone.
        File::copy(database_path('migrations/'.$files[0]->getFilename()), $files[0]->getPathname());
        File::delete($files[1]->getPathname());
        try {
            app(Migrator::class)->usingConnection('pgsql_owner', fn () => app(Migrator::class)->run([$dir]));
            $this->fail('migrate ran with an applied migration missing.');
        } catch (MigrationChecksumMismatch $e) {
            $this->assertStringContainsString($files[1]->getFilenameWithoutExtension().' was applied but its file is missing', $e->getMessage());
        }

        $this->assertSame($before, $this->appliedCount());
    }

    public function test_ENG_5_rollback_and_fresh_commands_refused(): void
    {
        $before = $this->appliedCount();

        foreach (['migrate:rollback', 'migrate:reset', 'migrate:refresh', 'migrate:fresh', 'db:wipe'] as $command) {
            $exit = Artisan::call($command, ['--database' => 'pgsql_owner', '--force' => true]);
            $this->assertNotSame(0, $exit, "{$command} was allowed.");
        }

        $this->assertSame($before, $this->appliedCount());
        $this->assertGreaterThan(0, $before);
    }

    public function test_ENG_5_migrations_have_no_down_method(): void
    {
        foreach (File::files(database_path('migrations')) as $file) {
            $migration = require $file->getPathname();
            $this->assertFalse(
                (new ReflectionObject($migration))->hasMethod('down'),
                "{$file->getFilename()} has a down() method; migrations are forward-repair only.",
            );
        }
    }
}
