<?php

namespace Tests\Unit\Hygiene;

use PHPUnit\Framework\TestCase;

/**
 * This product was copied from a multi-vertical POS that served real clients. None of their names, and none of the
 * retail-only configuration, may come back into the source — and a default/guessable credential must never be
 * written into code or seeders.
 */
class NoLegacyLeftoversTest extends TestCase
{
    private const SOURCE_DIRS = ['app', 'config', 'database', 'resources', 'routes', 'tests', 'bootstrap'];

    private const EXTENSIONS = ['php', 'vue', 'js', 'json', 'css', 'md'];

    /** @return list<string> absolute paths of every source file under the scanned folders */
    private function sourceFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];

        foreach (self::SOURCE_DIRS as $dir) {
            $path = $root.DIRECTORY_SEPARATOR.$dir;
            if (! is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $name = str_replace('\\', '/', $file->getPathname());
                if (! in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)
                    || str_contains($name, '/node_modules/') || str_contains($name, '/vendor/')
                    || $name === str_replace('\\', '/', __FILE__)) {
                    continue;
                }
                $files[] = $file->getPathname();
            }
        }

        $this->assertNotEmpty($files, 'the scan found no files — the test itself is broken');

        return $files;
    }

    public function test_no_former_client_name_appears_in_the_source(): void
    {
        $forbidden = ['Baby Park', 'BabyPark', 'SEAMAN', 'Seaman Shop', 'Global Touch', 'GlobalTouch'];
        $hits = [];

        foreach ($this->sourceFiles() as $file) {
            $text = (string) file_get_contents($file);
            foreach ($forbidden as $word) {
                if (stripos($text, $word) !== false) {
                    $hits[] = substr($file, strlen(dirname(__DIR__, 3)) + 1)." mentions '{$word}'";
                }
            }
        }

        $this->assertSame([], $hits);
    }

    public function test_no_source_file_contains_garbled_text(): void
    {
        // UTF-8 text that was decoded as Latin-1 and saved again ("à¦¬à¦¾à¦‚" instead of "বাং") shows up on screen as
        // nonsense. These byte sequences never occur in real Bangla or English text.
        $broken = ["\u{00E0}\u{00A6}", "\u{00E0}\u{00A7}", "\u{00E2}\u{20AC}", "\u{00C3}\u{00A2}\u{00E2}"];
        $hits = [];

        foreach ($this->sourceFiles() as $file) {
            $text = (string) file_get_contents($file);
            foreach ($broken as $needle) {
                if (str_contains($text, $needle)) {
                    $hits[] = substr($file, strlen(dirname(__DIR__, 3)) + 1);
                    break;
                }
            }
        }

        $this->assertSame([], $hits, 'these files contain mis-encoded (garbled) text');
    }

    public function test_retail_only_configuration_is_gone(): void
    {
        foreach (['business_types.php', 'pos.php', 'seeding.php'] as $file) {
            $this->assertFileDoesNotExist(dirname(__DIR__, 3).'/config/'.$file, "config/{$file} belongs to the old multi-vertical POS");
        }
    }

    public function test_no_seeder_or_source_file_ships_a_default_credential(): void
    {
        $root = dirname(__DIR__, 3);
        $weak = ["'password' => 'password'", "'password' => '1234'", "'password' => \"1234\"", "'password' => 'admin'", "owner_password: '1234'"];
        $hits = [];

        // tests may create throwaway accounts with simple passwords; only shipped code and seeders are checked
        foreach ($this->sourceFiles() as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen($root) + 1));
            if (str_starts_with($relative, 'tests/')) {
                continue;
            }
            $text = (string) file_get_contents($file);
            foreach ($weak as $needle) {
                if (str_contains($text, $needle)) {
                    $hits[] = "{$relative} contains {$needle}";
                }
            }
        }

        $this->assertSame([], $hits);
    }
}
