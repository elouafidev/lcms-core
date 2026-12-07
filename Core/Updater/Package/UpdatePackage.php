<?php

declare(strict_types=1);

namespace Core\Updater\Package;

/**
 * A Core update package whose signature, file hashes, version and archive
 * layout have been verified, extracted into a private sandbox directory.
 */
final class UpdatePackage
{
    /**
     * @param  array<string, string>  $files  relative path => sha256 (hex), as signed in update.json
     */
    public function __construct(
        public readonly string $version,
        public readonly string $minCoreVersion,
        public readonly array $files,
        public readonly string $sandboxDir,
        public readonly string $signingKeyFingerprint,
    ) {}

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->files);
    }
}
