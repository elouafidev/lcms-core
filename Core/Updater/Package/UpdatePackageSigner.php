<?php

declare(strict_types=1);

namespace Core\Updater\Package;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Builds signed Core update packages (P9-T5, ADR-0009).
 *
 * Meant to run on the release machine that holds the private key; the
 * CMS itself only ever needs the public key to verify packages.
 */
class UpdatePackageSigner
{
    /**
     * @return array{public_key: string, secret_key: string} base64-encoded Ed25519 key pair
     */
    public function generateKeyPair(): array
    {
        $keyPair = sodium_crypto_sign_keypair();

        return [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
            'secret_key' => base64_encode(sodium_crypto_sign_secretkey($keyPair)),
        ];
    }

    /**
     * Build a signed package from in-memory files.
     *
     * @param  array<string, string>  $files  relative path => content
     * @param  array<string, mixed>  $manifest  extra manifest fields (version, min_core_version, ...)
     */
    public function buildFromFiles(array $files, array $manifest, string $secretKey, string $outputZip): string
    {
        $hashes = [];
        foreach ($files as $path => $content) {
            $this->assertPackagePath($path);
            $hashes[$path] = hash('sha256', $content);
        }
        ksort($hashes);

        [$manifestJson, $signature] = $this->signManifest($manifest, $hashes, $secretKey);

        $zip = $this->openOutput($outputZip);
        $zip->addFromString(UpdatePackageVerifier::MANIFEST, $manifestJson);
        $zip->addFromString(UpdatePackageVerifier::SIGNATURE, $signature);
        foreach ($files as $path => $content) {
            $zip->addFromString($path, $content);
        }
        $this->closeOutput($zip, $outputZip);

        return $outputZip;
    }

    /**
     * Build a signed package from a source directory laid out like the
     * application root (Core/..., config/cms.php, database/migrations/...).
     *
     * @param  array<string, mixed>  $manifest
     */
    public function buildFromDirectory(string $sourceDir, array $manifest, string $secretKey, string $outputZip): string
    {
        $sourceDir = rtrim($sourceDir, '/\\');
        if (! is_dir($sourceDir)) {
            throw new InvalidArgumentException("Répertoire source introuvable : {$sourceDir}");
        }

        $paths = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($sourceDir) + 1));
            if (in_array($relative, [UpdatePackageVerifier::MANIFEST, UpdatePackageVerifier::SIGNATURE], true)) {
                continue;
            }

            $this->assertPackagePath($relative);
            $paths[$relative] = $file->getPathname();
        }

        if ($paths === []) {
            throw new InvalidArgumentException('Aucun fichier à empaqueter (attendus : Core/, config/cms.php, database/migrations/).');
        }

        $hashes = [];
        foreach ($paths as $relative => $absolute) {
            $hash = hash_file('sha256', $absolute);
            if ($hash === false) {
                throw new RuntimeException("Lecture impossible : {$absolute}");
            }
            $hashes[$relative] = $hash;
        }
        ksort($hashes);

        [$manifestJson, $signature] = $this->signManifest($manifest, $hashes, $secretKey);

        $zip = $this->openOutput($outputZip);
        $zip->addFromString(UpdatePackageVerifier::MANIFEST, $manifestJson);
        $zip->addFromString(UpdatePackageVerifier::SIGNATURE, $signature);
        foreach ($paths as $relative => $absolute) {
            $zip->addFile($absolute, $relative);
        }
        $this->closeOutput($zip, $outputZip);

        return $outputZip;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $hashes
     * @return array{0: string, 1: string} manifest JSON and base64 signature
     */
    public function signManifest(array $manifest, array $hashes, string $secretKey): array
    {
        $rawSecret = base64_decode(trim($secretKey), true);
        if ($rawSecret === false || strlen($rawSecret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Clé privée Ed25519 invalide (base64 de 64 octets attendue).');
        }

        $manifest['name'] = 'lcms-core';
        $manifest['files'] = $hashes;

        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [$json, base64_encode(sodium_crypto_sign_detached($json, $rawSecret))];
    }

    private function assertPackagePath(string $path): void
    {
        if (! UpdatePackageVerifier::isSafeRelativePath($path) || ! UpdatePackageVerifier::isAllowedTarget($path)) {
            throw new InvalidArgumentException("Chemin non autorisé dans un paquet Core : {$path}");
        }
    }

    private function openOutput(string $outputZip): ZipArchive
    {
        $directory = dirname($outputZip);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Impossible de créer le répertoire de sortie : {$directory}");
        }

        $zip = new ZipArchive;
        if ($zip->open($outputZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Impossible de créer l'archive : {$outputZip}");
        }

        return $zip;
    }

    private function closeOutput(ZipArchive $zip, string $outputZip): void
    {
        if (! $zip->close()) {
            throw new RuntimeException("Échec de l'écriture de l'archive : {$outputZip}");
        }
    }
}
