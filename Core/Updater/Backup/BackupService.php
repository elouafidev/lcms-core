<?php

declare(strict_types=1);

namespace Core\Updater\Backup;

use Core\Updater\Package\UpdatePackageVerifier;
use RuntimeException;
use ZipArchive;

/**
 * File-level backup of everything a Core update is about to touch (P9-T5, ADR-0009).
 *
 * The backup archive holds:
 *   backup.json   {version, existing: [...], created_files: [...], created_dirs: [...]}
 *   files/<path>  the pre-update content ("pre-image") of every existing file
 *
 * A rollback therefore restores modified files AND removes the files and
 * directories the update created, leaving the tree exactly as it was.
 */
class BackupService
{
    private const MANIFEST = 'backup.json';

    private const FILES_PREFIX = 'files/';

    private string $backupDir;

    private string $sourceBasePath;

    public function __construct(
        ?string $backupDir = null,
        ?string $sourceBasePath = null
    ) {
        $this->backupDir = $backupDir ?? storage_path('app/cms-backups');
        $this->sourceBasePath = $sourceBasePath ?? base_path();
    }

    public function setBackupDir(string $dir): self
    {
        $this->backupDir = $dir;

        return $this;
    }

    public function getBackupDir(): string
    {
        return $this->backupDir;
    }

    public function setSourceBasePath(string $path): self
    {
        $this->sourceBasePath = $path;

        return $this;
    }

    public function getSourceBasePath(): string
    {
        return $this->sourceBasePath;
    }

    /**
     * Snapshot the given relative paths before they are overwritten.
     *
     * @param  list<string>  $paths  relative file paths the update will write
     * @return string absolute path to the backup archive
     */
    public function createBackup(string $version, array $paths): string
    {
        if (! is_dir($this->backupDir) && ! mkdir($this->backupDir, 0700, true) && ! is_dir($this->backupDir)) {
            throw new RuntimeException("Impossible de créer le répertoire de sauvegarde : {$this->backupDir}");
        }

        $safeVersion = preg_replace('/[^0-9A-Za-z.+-]/', '_', $version) ?? 'unknown';
        $backupPath = $this->backupDir.DIRECTORY_SEPARATOR.'backup-core-'.$safeVersion.'-'.date('Ymd_His').'-'.bin2hex(random_bytes(3)).'.zip';

        $zip = new ZipArchive;
        if ($zip->open($backupPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Impossible d'initialiser l'archive de sauvegarde : {$backupPath}");
        }

        $existing = [];
        $createdFiles = [];
        $createdDirs = [];

        foreach ($paths as $path) {
            $this->assertSafe($path);
            $absolute = $this->absolute($path);

            if (is_file($absolute)) {
                if (! $zip->addFile($absolute, self::FILES_PREFIX.$path)) {
                    $zip->close();
                    throw new RuntimeException("Impossible de sauvegarder {$path}.");
                }
                $existing[] = $path;
            } elseif (file_exists($absolute)) {
                $zip->close();
                throw new RuntimeException("Conflit : {$path} existe mais n'est pas un fichier.");
            } else {
                $createdFiles[] = $path;
                foreach ($this->missingParentDirectories($path) as $dir) {
                    $createdDirs[$dir] = true;
                }
            }
        }

        $manifest = [
            'version' => $version,
            'created_at' => date(DATE_ATOM),
            'existing' => $existing,
            'created_files' => $createdFiles,
            'created_dirs' => array_keys($createdDirs),
        ];

        $zip->addFromString(self::MANIFEST, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        if (! $zip->close()) {
            throw new RuntimeException("Échec de l'écriture de la sauvegarde : {$backupPath}");
        }

        return $backupPath;
    }

    /**
     * Restore every pre-image and delete what the update created.
     *
     * @throws RuntimeException listing every path that could not be restored
     */
    public function rollback(string $backupPath): void
    {
        $zip = new ZipArchive;
        if (! is_file($backupPath) || $zip->open($backupPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Sauvegarde introuvable ou illisible : {$backupPath}");
        }

        $errors = [];

        try {
            $manifestJson = $zip->getFromName(self::MANIFEST);
            $manifest = $manifestJson === false ? null : json_decode($manifestJson, true);
            if (! is_array($manifest)) {
                throw new RuntimeException("Manifeste de sauvegarde absent ou invalide : {$backupPath}");
            }

            foreach ($this->stringList($manifest['existing'] ?? []) as $path) {
                $this->assertSafe($path);
                $content = $zip->getFromName(self::FILES_PREFIX.$path);
                $absolute = $this->absolute($path);
                $dir = dirname($absolute);

                if ($content === false
                    || (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir))
                    || file_put_contents($absolute, $content) === false) {
                    $errors[] = "restauration de {$path}";
                }
            }

            foreach ($this->stringList($manifest['created_files'] ?? []) as $path) {
                $this->assertSafe($path);
                $absolute = $this->absolute($path);
                if (is_file($absolute) && ! unlink($absolute)) {
                    $errors[] = "suppression de {$path}";
                }
            }

            $dirs = $this->stringList($manifest['created_dirs'] ?? []);
            usort($dirs, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
            foreach ($dirs as $dir) {
                $this->assertSafe($dir);
                $absolute = $this->absolute($dir);
                if (is_dir($absolute) && $this->isEmptyDirectory($absolute) && ! rmdir($absolute)) {
                    $errors[] = "suppression du dossier {$dir}";
                }
            }
        } finally {
            $zip->close();
        }

        if ($errors !== []) {
            throw new RuntimeException('Restauration des fichiers incomplète : '.implode(', ', $errors).'.');
        }
    }

    /**
     * @return list<string>
     */
    private function missingParentDirectories(string $path): array
    {
        $missing = [];
        $segments = explode('/', $path);
        array_pop($segments);
        $current = '';

        foreach ($segments as $segment) {
            $current = $current === '' ? $segment : $current.'/'.$segment;
            if (! is_dir($this->absolute($current))) {
                $missing[] = $current;
            }
        }

        return $missing;
    }

    private function absolute(string $relative): string
    {
        return rtrim($this->sourceBasePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function assertSafe(string $path): void
    {
        if (! UpdatePackageVerifier::isSafeRelativePath($path)) {
            throw new RuntimeException("Chemin de sauvegarde refusé : {$path}");
        }
    }

    private function isEmptyDirectory(string $dir): bool
    {
        $items = scandir($dir);

        return $items !== false && count($items) <= 2;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
