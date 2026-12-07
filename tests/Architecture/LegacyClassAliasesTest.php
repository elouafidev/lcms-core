<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Support\Compat\LegacyClassAliases;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Tests\TestCase;

class LegacyClassAliasesTest extends TestCase
{
    /**
     * Every former name is declared at boot and points to its current class.
     */
    public function test_every_legacy_name_is_an_eager_alias_of_its_current_class(): void
    {
        foreach (LegacyClassAliases::MAP as $legacy => $current) {
            $this->assertTrue(class_exists($current), "Alias target {$current} does not exist.");

            // autoload=false: `catch` and `instanceof` never autoload, the alias must already exist.
            $this->assertTrue(class_exists($legacy, false), "Legacy name {$legacy} is not declared at boot.");
            $this->assertSame($current, (new ReflectionClass($legacy))->getName());
        }
    }

    /**
     * Resolving a former name through the container returns the same shared instance.
     */
    public function test_legacy_names_resolve_the_same_container_instance(): void
    {
        $sharedBindings = 0;

        foreach (LegacyClassAliases::MAP as $legacy => $current) {
            $this->assertSame($current, $this->app->getAlias($legacy), "{$legacy} is not a container alias of {$current}.");

            if ($this->app->isShared($current)) {
                $this->assertSame($this->app->make($current), $this->app->make($legacy));
                $sharedBindings++;
            }
        }

        $this->assertGreaterThan(0, $sharedBindings);
    }

    /**
     * Repository code uses current names only: the aliases exist for external code.
     */
    public function test_repository_code_does_not_use_legacy_names(): void
    {
        $ignored = [
            realpath((string) (new ReflectionClass(LegacyClassAliases::class))->getFileName()),
            realpath(__FILE__),
        ];

        $patterns = [];
        foreach (array_keys(LegacyClassAliases::MAP) as $legacy) {
            $segments = array_map(static fn (string $segment): string => preg_quote($segment, '/'), explode('\\', $legacy));
            // Single or escaped backslashes, optionally fully qualified, never as the tail of a longer name.
            $patterns[$legacy] = '/(?<![\w\\\\])\\\\{0,2}'.implode('\\\\{1,2}', $segments).'(?![\w\\\\])/';
        }

        foreach (['Core', 'Plugins', 'themes', 'bootstrap', 'config', 'database', 'tests'] as $dir) {
            foreach ($this->phpFiles(base_path($dir)) as $file) {
                if (in_array($file->getRealPath(), $ignored, true)) {
                    continue;
                }

                $content = file_get_contents($file->getPathname());
                $this->assertIsString($content);

                foreach ($patterns as $legacy => $pattern) {
                    $this->assertDoesNotMatchRegularExpression(
                        $pattern,
                        $content,
                        "{$file->getPathname()} uses the legacy name {$legacy}: use the current class instead."
                    );
                }
            }
        }
    }

    /**
     * @return list<SplFileInfo>
     */
    private function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            if (! $item instanceof SplFileInfo || ! $item->isFile() || $item->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $item->getPathname());
            if (str_contains($path, '/vendor/') || str_contains($path, '/node_modules/') || str_contains($path, '/bootstrap/cache/')) {
                continue;
            }

            $files[] = $item;
        }

        return $files;
    }
}
