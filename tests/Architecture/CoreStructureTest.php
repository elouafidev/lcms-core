<?php

declare(strict_types=1);

namespace Tests\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Organisation of Core/ (ADR-0016): the Laravel entry layer (Http, Console, resources,
 * routes) on one side, one module per core responsibility on the other.
 */
class CoreStructureTest extends TestCase
{
    /**
     * Top-level entries of Core/. A new one is an architecture decision: update ADR-0016 first.
     */
    private const TOP_LEVEL = [
        // Public API and composition root.
        'Contracts', 'CoreServiceProvider.php',
        // Modules: what the core does.
        'Admin', 'Audit', 'Auth', 'Content', 'Hooks', 'Plugin', 'RBAC', 'Settings', 'System', 'Theme', 'Updater',
        // Laravel entry layer: how the core is called.
        'Console', 'Http', 'resources', 'routes',
        // Technical helpers without business state.
        'Support',
    ];

    /**
     * Entry layer and composition root: the only places allowed to reference Core\Http and Core\Console.
     */
    private const ENTRY_LAYER = ['Console', 'Http', 'resources', 'routes', 'CoreServiceProvider.php'];

    public function test_core_top_level_entries_belong_to_the_closed_list(): void
    {
        $entries = array_values(array_diff(scandir(base_path('Core')) ?: [], ['.', '..']));

        $unexpected = array_values(array_diff($entries, self::TOP_LEVEL));
        $this->assertSame([], $unexpected, 'Unexpected entries in Core/: '.implode(', ', $unexpected).'. See ADR-0016.');

        $missing = array_values(array_diff(self::TOP_LEVEL, $entries));
        $this->assertSame([], $missing, 'Missing entries in Core/: '.implode(', ', $missing).'.');
    }

    public function test_services_dto_and_middleware_folders_only_exist_in_the_entry_layer(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path('Core'), RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (! $item instanceof SplFileInfo || ! $item->isDir()) {
                continue;
            }

            $relative = $this->relativeToCore($item->getPathname());

            $this->assertNotContains(
                $item->getFilename(),
                ['Services', 'DTO'],
                "Core/{$relative}: put the class at the root of its module or in the part it belongs to (ADR-0016)."
            );

            if ($item->getFilename() === 'Middleware') {
                $this->assertSame('Http/Middleware', $relative, "Core/{$relative}: every middleware lives in Core/Http/Middleware (ADR-0016).");
            }
        }
    }

    public function test_modules_never_depend_on_the_entry_layer(): void
    {
        $checked = 0;

        foreach ($this->phpFiles(base_path('Core')) as $file) {
            $relative = $this->relativeToCore($file->getPathname());
            $topLevel = explode('/', $relative)[0];

            // The compatibility map is part of the composition root: it names entry-layer classes on purpose.
            if (in_array($topLevel, self::ENTRY_LAYER, true) || $relative === 'Support/Compat/LegacyClassAliases.php') {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            $this->assertIsString($content);

            $this->assertDoesNotMatchRegularExpression(
                '/(?<![\w\\\\])\\\\?Core\\\\(Http|Console)\\\\/',
                $content,
                "Core/{$relative} is a module and must not depend on Core\\Http or Core\\Console (ADR-0016)."
            );
            $checked++;
        }

        $this->assertGreaterThan(0, $checked);
    }

    private function relativeToCore(string $path): string
    {
        $core = str_replace('\\', '/', base_path('Core')).'/';

        return substr(str_replace('\\', '/', $path), strlen($core));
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
            if ($item instanceof SplFileInfo && $item->isFile() && $item->getExtension() === 'php') {
                $files[] = $item;
            }
        }

        return $files;
    }
}
