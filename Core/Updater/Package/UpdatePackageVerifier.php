<?php

declare(strict_types=1);

namespace Core\Updater\Package;

use Core\Updater\Exceptions\InvalidUpdatePackageException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use Throwable;
use ZipArchive;

/**
 * Authenticates and safely extracts a Core update package (P9-T5, ADR-0009).
 *
 * Package format (a ZIP archive):
 *   update.json  {"name":"lcms-core","version":"x.y.z","min_core_version":"x.y.z",
 *                 "files":{"Core/...": "<sha256 hex>", ...}}
 *   update.sig   base64 Ed25519 detached signature of the exact bytes of update.json
 *   <files>      exactly the files listed in update.json, nothing else
 *
 * Nothing outside the sandbox directory is written by this class.
 */
class UpdatePackageVerifier
{
    public const MANIFEST = 'update.json';

    public const SIGNATURE = 'update.sig';

    private const MAX_MANIFEST_BYTES = 1048576;

    private const RATIO_CHECK_MIN_BYTES = 1048576;

    private const SEMVER = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    /**
     * Paths a Core update may write to.
     *
     * @var list<string>
     */
    private const ALLOWED_PREFIXES = [
        'Core/',
        'database/migrations/',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_FILES = [
        'config/cms.php',
    ];

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly Filesystem $files,
    ) {}

    /**
     * Verify the package and extract its files into a new directory under $sandboxRoot.
     *
     * @throws InvalidUpdatePackageException when the package must not be applied
     */
    public function verifyAndExtract(string $zipPath, string $currentVersion, string $sandboxRoot): UpdatePackage
    {
        if (! is_file($zipPath) || ! is_readable($zipPath)) {
            throw InvalidUpdatePackageException::because("Le fichier d'archive ZIP est introuvable ou illisible.");
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw InvalidUpdatePackageException::because("Impossible d'ouvrir l'archive ZIP spécifiée.");
        }

        $sandboxDir = null;

        try {
            $entries = $this->inspectEntries($zip);

            $manifestBytes = $this->readSmallEntry($zip, $entries, self::MANIFEST, "Manifeste [update.json] manquant à la racine de l'archive de mise à jour.");
            $signature = $this->readSmallEntry($zip, $entries, self::SIGNATURE, 'Signature [update.sig] manquante : seules les mises à jour signées par une clé de confiance sont acceptées.');

            $fingerprint = $this->verifySignature($manifestBytes, $signature);
            $manifest = $this->parseManifest($manifestBytes);
            $this->assertVersionIsAcceptable($manifest['version'], $manifest['min_core_version'], $currentVersion);
            $this->assertEntriesMatchManifest($entries, $manifest['files']);

            $sandboxDir = rtrim($sandboxRoot, '/\\').DIRECTORY_SEPARATOR.'update_'.bin2hex(random_bytes(8));
            $this->files->ensureDirectoryExists($sandboxDir, 0700);
            $this->extractVerified($zip, $entries, $manifest['files'], $sandboxDir);

            return new UpdatePackage(
                version: $manifest['version'],
                minCoreVersion: $manifest['min_core_version'],
                files: $manifest['files'],
                sandboxDir: $sandboxDir,
                signingKeyFingerprint: $fingerprint,
            );
        } catch (Throwable $e) {
            if ($sandboxDir !== null) {
                $this->files->deleteDirectory($sandboxDir);
            }

            throw $e instanceof InvalidUpdatePackageException
                ? $e
                : InvalidUpdatePackageException::because("Archive de mise à jour illisible : {$e->getMessage()}", $e);
        } finally {
            $zip->close();
        }
    }

    /**
     * Strict relative path check shared by the verifier and the signer.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_contains($path, ':')) {
            return false;
        }

        if (str_starts_with($path, '/') || str_starts_with($path, '~')) {
            return false;
        }

        foreach (explode('/', rtrim($path, '/')) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public static function isAllowedTarget(string $path): bool
    {
        if (in_array($path, self::ALLOWED_FILES, true)) {
            return true;
        }

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function fingerprint(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    /**
     * @return array<string, array{index: int, size: int, dir: bool}>
     */
    private function inspectEntries(ZipArchive $zip): array
    {
        $limits = $this->limits();

        if ($zip->numFiles === 0) {
            throw InvalidUpdatePackageException::because("L'archive de mise à jour est vide.");
        }

        if ($zip->numFiles > $limits['max_entries']) {
            throw InvalidUpdatePackageException::because("L'archive contient trop d'entrées ({$zip->numFiles} > {$limits['max_entries']}).");
        }

        $entries = [];
        $totalSize = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw InvalidUpdatePackageException::because("Entrée d'archive illisible (index {$i}).");
            }

            $name = (string) $stat['name'];

            if (! self::isSafeRelativePath($name)) {
                throw InvalidUpdatePackageException::because("Archive compromise : chemin dangereux ou traversée de répertoire détectée ({$name}).");
            }

            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                throw InvalidUpdatePackageException::because("Archive compromise : lien symbolique interdit ({$name}).");
            }

            $isDir = str_ends_with($name, '/');
            $key = rtrim($name, '/');

            if (isset($entries[$key])) {
                throw InvalidUpdatePackageException::because("Archive compromise : entrée en double ({$name}).");
            }

            $size = (int) $stat['size'];
            $compressed = (int) $stat['comp_size'];
            $totalSize += $size;

            if ($totalSize > $limits['max_uncompressed_bytes']) {
                throw InvalidUpdatePackageException::because('Archive refusée : taille décompressée supérieure à la limite autorisée (protection zip bomb).');
            }

            if ($size >= self::RATIO_CHECK_MIN_BYTES && ($compressed === 0 || intdiv($size, $compressed) > $limits['max_compression_ratio'])) {
                throw InvalidUpdatePackageException::because("Archive refusée : taux de compression anormal pour {$name} (protection zip bomb).");
            }

            $entries[$key] = ['index' => $i, 'size' => $size, 'dir' => $isDir];
        }

        return $entries;
    }

    /**
     * @param  array<string, array{index: int, size: int, dir: bool}>  $entries
     */
    private function readSmallEntry(ZipArchive $zip, array $entries, string $name, string $missingMessage): string
    {
        if (! isset($entries[$name]) || $entries[$name]['dir']) {
            throw InvalidUpdatePackageException::because($missingMessage);
        }

        if ($entries[$name]['size'] > self::MAX_MANIFEST_BYTES) {
            throw InvalidUpdatePackageException::because("Le fichier [{$name}] est trop volumineux.");
        }

        $content = $zip->getFromIndex($entries[$name]['index']);
        if ($content === false) {
            throw InvalidUpdatePackageException::because("Le fichier [{$name}] est illisible.");
        }

        return $content;
    }

    private function verifySignature(string $manifestBytes, string $signatureFile): string
    {
        $trustedKeys = $this->trustedKeys();
        if ($trustedKeys === []) {
            throw InvalidUpdatePackageException::because('Aucune clé publique de confiance n\'est configurée (CMS_UPDATE_PUBLIC_KEYS) : les mises à jour du Core sont désactivées.');
        }

        $signature = base64_decode(trim($signatureFile), true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw InvalidUpdatePackageException::because('Signature [update.sig] mal formée.');
        }

        foreach ($trustedKeys as $publicKey) {
            if (sodium_crypto_sign_verify_detached($signature, $manifestBytes, $publicKey)) {
                return self::fingerprint($publicKey);
            }
        }

        throw InvalidUpdatePackageException::because('Signature invalide : le paquet n\'a pas été signé par une clé de confiance ou a été modifié.');
    }

    /**
     * @return array{version: string, min_core_version: string, files: array<string, string>}
     */
    private function parseManifest(string $manifestBytes): array
    {
        $manifest = json_decode($manifestBytes, true);
        if (! is_array($manifest) || ($manifest['name'] ?? null) !== 'lcms-core') {
            throw InvalidUpdatePackageException::because('Le fichier [update.json] est invalide ou ne cible pas [lcms-core].');
        }

        $version = $manifest['version'] ?? null;
        $minCore = $manifest['min_core_version'] ?? '0.0.0';
        if (! is_string($version) || preg_match(self::SEMVER, $version) !== 1 || ! is_string($minCore) || preg_match(self::SEMVER, $minCore) !== 1) {
            throw InvalidUpdatePackageException::because('Versions [version]/[min_core_version] absentes ou non conformes SemVer dans [update.json].');
        }

        $files = $manifest['files'] ?? null;
        if (! is_array($files) || $files === []) {
            throw InvalidUpdatePackageException::because('La liste signée des fichiers [files] est absente ou vide dans [update.json].');
        }

        $checked = [];
        foreach ($files as $path => $hash) {
            $path = (string) $path;
            if (! self::isSafeRelativePath($path) || str_ends_with($path, '/') || in_array($path, [self::MANIFEST, self::SIGNATURE], true)) {
                throw InvalidUpdatePackageException::because("Chemin invalide dans [update.json] : {$path}.");
            }

            if (! self::isAllowedTarget($path)) {
                throw InvalidUpdatePackageException::because("Fichier non autorisé dans l'archive de mise à jour Core : {$path}. La mise à jour ne peut modifier que Core/, config/cms.php et database/migrations/.");
            }

            if (! is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                throw InvalidUpdatePackageException::because("Empreinte SHA-256 invalide pour {$path} dans [update.json].");
            }

            $checked[$path] = $hash;
        }

        return ['version' => $version, 'min_core_version' => $minCore, 'files' => $checked];
    }

    private function assertVersionIsAcceptable(string $target, string $minCore, string $current): void
    {
        if (version_compare($current, $minCore, '<')) {
            throw InvalidUpdatePackageException::because("Version actuelle ({$current}) incompatible. Cette mise à jour requiert au minimum la version {$minCore}.");
        }

        if (! version_compare($target, $current, '>')) {
            throw InvalidUpdatePackageException::because("Rétrogradation refusée : la version du paquet ({$target}) doit être strictement supérieure à la version installée ({$current}).");
        }
    }

    /**
     * @param  array<string, array{index: int, size: int, dir: bool}>  $entries
     * @param  array<string, string>  $files
     */
    private function assertEntriesMatchManifest(array $entries, array $files): void
    {
        foreach ($entries as $name => $entry) {
            if ($entry['dir'] || $name === self::MANIFEST || $name === self::SIGNATURE) {
                continue;
            }

            if (! isset($files[$name])) {
                throw InvalidUpdatePackageException::because("Fichier non signé présent dans l'archive : {$name}.");
            }
        }

        foreach (array_keys($files) as $path) {
            if (! isset($entries[$path]) || $entries[$path]['dir']) {
                throw InvalidUpdatePackageException::because("Fichier signé absent de l'archive : {$path}.");
            }
        }
    }

    /**
     * @param  array<string, array{index: int, size: int, dir: bool}>  $entries
     * @param  array<string, string>  $files
     */
    private function extractVerified(ZipArchive $zip, array $entries, array $files, string $sandboxDir): void
    {
        foreach ($files as $path => $expectedHash) {
            $entry = $entries[$path];
            $stream = $zip->getStreamIndex($entry['index']);
            if ($stream === false) {
                throw InvalidUpdatePackageException::because("Impossible de lire {$path} dans l'archive.");
            }

            $destination = $sandboxDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            $this->files->ensureDirectoryExists(dirname($destination), 0700);

            $out = fopen($destination, 'wb');
            if ($out === false) {
                fclose($stream);
                throw InvalidUpdatePackageException::because("Impossible d'écrire {$path} dans le bac à sable.");
            }

            $context = hash_init('sha256');
            $written = 0;

            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        throw InvalidUpdatePackageException::because("Lecture interrompue pour {$path}.");
                    }

                    $written += strlen($chunk);
                    if ($written > $entry['size']) {
                        throw InvalidUpdatePackageException::because("Archive compromise : {$path} dépasse la taille déclarée.");
                    }

                    hash_update($context, $chunk);
                    fwrite($out, $chunk);
                }
            } finally {
                fclose($stream);
                fclose($out);
            }

            if (! hash_equals($expectedHash, hash_final($context))) {
                throw InvalidUpdatePackageException::because("Intégrité compromise : l'empreinte SHA-256 de {$path} ne correspond pas au manifeste signé.");
            }
        }
    }

    /**
     * @return list<non-empty-string> raw 32-byte Ed25519 public keys
     */
    private function trustedKeys(): array
    {
        $configured = $this->config->get('cms.updates.public_keys', []);
        $keys = [];

        foreach (is_array($configured) ? $configured : [] as $encoded) {
            $raw = is_string($encoded) ? base64_decode(trim($encoded), true) : false;
            if ($raw !== false && $raw !== '' && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[] = $raw;
            }
        }

        return $keys;
    }

    /**
     * @return array{max_entries: int, max_uncompressed_bytes: int, max_compression_ratio: int}
     */
    private function limits(): array
    {
        return [
            'max_entries' => max(1, (int) $this->config->get('cms.updates.limits.max_entries', 10000)),
            'max_uncompressed_bytes' => max(1, (int) $this->config->get('cms.updates.limits.max_uncompressed_bytes', 268435456)),
            'max_compression_ratio' => max(1, (int) $this->config->get('cms.updates.limits.max_compression_ratio', 100)),
        ];
    }
}
