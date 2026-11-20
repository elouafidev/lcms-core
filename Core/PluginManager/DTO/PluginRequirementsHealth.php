<?php

declare(strict_types=1);

namespace Core\PluginManager\DTO;

use Core\Contracts\PluginInterface;

readonly class PluginRequirementsHealth
{
    /**
     * @param  array<string, array{required_version: string, is_installed: bool}>  $composerPackages
     * @param  array<string, array{id: string, constraint: string, plugin: ?PluginInterface, status: string, is_installed: bool, is_active: bool}>  $pluginDependencies
     */
    public function __construct(
        private string $pluginId,
        private array $composerPackages = [],
        private array $pluginDependencies = []
    ) {}

    public function getPluginId(): string
    {
        return $this->pluginId;
    }

    /**
     * @return array<string, array{required_version: string, is_installed: bool}>
     */
    public function getComposerPackages(): array
    {
        return $this->composerPackages;
    }

    /**
     * @return array<string, array{id: string, constraint: string, plugin: ?PluginInterface, status: string, is_installed: bool, is_active: bool}>
     */
    public function getPluginDependencies(): array
    {
        return $this->pluginDependencies;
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
            if ($data['status'] !== 'satisfied' && $data['status'] !== 'missing') {
                $inactive[$depId] = $data['constraint'];
            }
        }

        return $inactive;
    }

    public function hasComposerIssues(): bool
    {
        return ! empty($this->getMissingComposerPackages());
    }

    public function hasPluginIssues(): bool
    {
        return ! empty($this->getMissingPluginDependencies()) || ! empty($this->getInactivePluginDependencies());
    }

    public function isSatisfied(): bool
    {
        return ! $this->hasComposerIssues() && ! $this->hasPluginIssues();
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

        $missingPlugins = $this->getMissingPluginDependencies();
        if (! empty($missingPlugins)) {
            $parts[] = $this->trans('Missing plugin(s): :plugins', [
                'plugins' => implode(', ', array_keys($missingPlugins)),
            ]);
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
