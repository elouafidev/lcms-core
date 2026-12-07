<?php

declare(strict_types=1);

namespace Core\Plugin\Dependencies;

use Core\Contracts\PluginInterface;

/**
 * Requirements report of a plugin (P8-T32, extended by P9-T6 / ADR-0010):
 * platform compatibility, plugin dependencies (presence, activation AND version),
 * Composer packages (presence AND version) and declared conflicts.
 */
readonly class PluginRequirementsHealth
{
    /**
     * @param  array<string, array{required_version: string, is_installed: bool, installed_version?: ?string, version_satisfied?: bool}>  $composerPackages
     * @param  array<string, array{id: string, constraint: string, plugin: ?PluginInterface, status: string, is_installed: bool, is_active: bool, installed_version?: ?string}>  $pluginDependencies
     * @param  array<string, array{constraint: string, current: ?string, checked: bool, satisfied: bool}>  $compatibility
     * @param  array<string, array{id: string, name: ?string, declared_by: string, is_active: bool}>  $conflicts
     */
    public function __construct(
        private string $pluginId,
        private array $composerPackages = [],
        private array $pluginDependencies = [],
        private array $compatibility = [],
        private array $conflicts = []
    ) {}

    public function getPluginId(): string
    {
        return $this->pluginId;
    }

    /**
     * @return array<string, array{required_version: string, is_installed: bool, installed_version?: ?string, version_satisfied?: bool}>
     */
    public function getComposerPackages(): array
    {
        return $this->composerPackages;
    }

    /**
     * @return array<string, array{id: string, constraint: string, plugin: ?PluginInterface, status: string, is_installed: bool, is_active: bool, installed_version?: ?string}>
     */
    public function getPluginDependencies(): array
    {
        return $this->pluginDependencies;
    }

    /**
     * @return array<string, array{constraint: string, current: ?string, checked: bool, satisfied: bool}>
     */
    public function getCompatibility(): array
    {
        return $this->compatibility;
    }

    /**
     * @return array<string, array{id: string, name: ?string, declared_by: string, is_active: bool}>
     */
    public function getConflicts(): array
    {
        return $this->conflicts;
    }

    /**
     * @return array<string, string> List of missing composer packages (package => required_version)
     */
    public function getMissingComposerPackages(): array
    {
        $missing = [];
        foreach ($this->composerPackages as $package => $data) {
            if (! $data['is_installed']) {
                $missing[$package] = $data['required_version'];
            }
        }

        return $missing;
    }

    /**
     * @return array<string, array{required: string, installed: ?string}> Installed packages whose version does not satisfy the constraint
     */
    public function getOutdatedComposerPackages(): array
    {
        $outdated = [];
        foreach ($this->composerPackages as $package => $data) {
            if ($data['is_installed'] && ($data['version_satisfied'] ?? true) === false) {
                $outdated[$package] = ['required' => $data['required_version'], 'installed' => $data['installed_version'] ?? null];
            }
        }

        return $outdated;
    }

    /**
     * @return array<string, string> List of missing plugin IDs (plugin_id => constraint)
     */
    public function getMissingPluginDependencies(): array
    {
        $missing = [];
        foreach ($this->pluginDependencies as $depId => $data) {
            if ($data['status'] === 'missing') {
                $missing[$depId] = $data['constraint'];
            }
        }

        return $missing;
    }

    /**
     * @return array<string, string> List of inactive plugin IDs (plugin_id => constraint)
     */
    public function getInactivePluginDependencies(): array
    {
        $inactive = [];
        foreach ($this->pluginDependencies as $depId => $data) {
            if (in_array($data['status'], ['disabled', 'available'], true)) {
                $inactive[$depId] = $data['constraint'];
            }
        }

        return $inactive;
    }

    /**
     * @return array<string, array{constraint: string, installed: ?string}> Dependencies present in a version outside the declared constraint
     */
    public function getIncompatiblePluginDependencies(): array
    {
        $incompatible = [];
        foreach ($this->pluginDependencies as $depId => $data) {
            if ($data['status'] === 'incompatible') {
                $incompatible[$depId] = ['constraint' => $data['constraint'], 'installed' => $data['installed_version'] ?? null];
            }
        }

        return $incompatible;
    }

    /**
     * @return array<string, array{constraint: string, current: ?string}> Platform constraints (cms, php, laravel) not satisfied
     */
    public function getUnsatisfiedCompatibility(): array
    {
        $unsatisfied = [];
        foreach ($this->compatibility as $platform => $data) {
            if ($data['checked'] && ! $data['satisfied']) {
                $unsatisfied[$platform] = ['constraint' => $data['constraint'], 'current' => $data['current']];
            }
        }

        return $unsatisfied;
    }

    /**
     * @return array<string, array{id: string, name: ?string, declared_by: string, is_active: bool}> Conflicting plugins currently active
     */
    public function getActiveConflicts(): array
    {
        return array_filter($this->conflicts, static fn (array $conflict): bool => $conflict['is_active']);
    }

    public function hasComposerIssues(): bool
    {
        return ! empty($this->getMissingComposerPackages()) || ! empty($this->getOutdatedComposerPackages());
    }

    public function hasPluginIssues(): bool
    {
        return ! empty($this->getMissingPluginDependencies())
            || ! empty($this->getInactivePluginDependencies())
            || ! empty($this->getIncompatiblePluginDependencies());
    }

    public function hasCompatibilityIssues(): bool
    {
        return ! empty($this->getUnsatisfiedCompatibility());
    }

    public function hasConflicts(): bool
    {
        return ! empty($this->getActiveConflicts());
    }

    public function isSatisfied(): bool
    {
        return ! $this->hasCompatibilityIssues()
            && ! $this->hasConflicts()
            && ! $this->hasComposerIssues()
            && ! $this->hasPluginIssues();
    }

    /**
     * Get a human-readable summary of missing requirements.
     */
    public function getSummaryMessage(): string
    {
        if ($this->isSatisfied()) {
            return $this->trans('All requirements (Composer and extensions) are satisfied.');
        }

        /** @var list<string> $parts */
        $parts = [];

        $unsatisfied = $this->getUnsatisfiedCompatibility();
        if (! empty($unsatisfied)) {
            $items = [];
            foreach ($unsatisfied as $platform => $data) {
                $items[] = "{$platform} {$data['constraint']} (".($data['current'] ?? '?').')';
            }
            $parts[] = $this->trans('Incompatible platform: :items', ['items' => implode(', ', $items)]);
        }

        $conflicts = $this->getActiveConflicts();
        if (! empty($conflicts)) {
            $parts[] = $this->trans('Conflicting active plugin(s) to deactivate first: :plugins', [
                'plugins' => implode(', ', array_keys($conflicts)),
            ]);
        }

        $missingComposer = $this->getMissingComposerPackages();
        if (! empty($missingComposer)) {
            $pkgs = [];
            foreach ($missingComposer as $pkg => $ver) {
                $pkgs[] = "{$pkg} ({$ver})";
            }
            $cmd = 'composer require '.implode(' ', array_keys($missingComposer));
            $parts[] = $this->trans('Missing Composer package(s): :packages. Run: :cmd', [
                'packages' => implode(', ', $pkgs),
                'cmd' => $cmd,
            ]);
        }

        $outdatedComposer = $this->getOutdatedComposerPackages();
        if (! empty($outdatedComposer)) {
            $pkgs = [];
            foreach ($outdatedComposer as $pkg => $data) {
                $pkgs[] = "{$pkg} {$data['required']} (".($data['installed'] ?? '?').')';
            }
            $parts[] = $this->trans('Composer package(s) in an incompatible version: :packages', ['packages' => implode(', ', $pkgs)]);
        }

        $missingPlugins = $this->getMissingPluginDependencies();
        if (! empty($missingPlugins)) {
            $parts[] = $this->trans('Missing plugin(s): :plugins', [
                'plugins' => implode(', ', array_keys($missingPlugins)),
            ]);
        }

        $incompatiblePlugins = $this->getIncompatiblePluginDependencies();
        if (! empty($incompatiblePlugins)) {
            $items = [];
            foreach ($incompatiblePlugins as $depId => $data) {
                $items[] = "{$depId} {$data['constraint']} (".($data['installed'] ?? '?').')';
            }
            $parts[] = $this->trans('Prerequisite plugin(s) in an incompatible version: :plugins', ['plugins' => implode(', ', $items)]);
        }

        $inactivePlugins = $this->getInactivePluginDependencies();
        if (! empty($inactivePlugins)) {
            $parts[] = $this->trans('Inactive prerequisite plugin(s) to activate first: :plugins', [
                'plugins' => implode(', ', array_keys($inactivePlugins)),
            ]);
        }

        return implode(' | ', $parts);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function trans(string $key, array $replace = []): string
    {
        $translated = __($key, $replace);

        return is_string($translated) ? $translated : $key;
    }
}
