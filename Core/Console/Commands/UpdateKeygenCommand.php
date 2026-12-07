<?php

declare(strict_types=1);

namespace Core\Console\Commands;

use Core\Updater\Package\UpdatePackageSigner;
use Core\Updater\Package\UpdatePackageVerifier;
use Illuminate\Console\Command;

/**
 * Generates the Ed25519 key pair used to sign Core update packages (ADR-0009).
 */
class UpdateKeygenCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cms:update:keygen
        {--output= : Path of the PRIVATE key file to create (keep it off the web server)}
        {--force : Overwrite an existing private key file}';

    /**
     * @var string
     */
    protected $description = 'Generate an Ed25519 key pair for signing LCMS Core update packages';

    public function handle(UpdatePackageSigner $signer): int
    {
        $output = $this->option('output');
        if (! is_string($output) || trim($output) === '') {
            $this->error('The --output option (private key file path) is required.');

            return self::FAILURE;
        }

        if (file_exists($output) && ! $this->option('force')) {
            $this->error("Refusing to overwrite the existing key file {$output} (use --force).");

            return self::FAILURE;
        }

        $directory = dirname($output);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->error("Unable to create directory {$directory}.");

            return self::FAILURE;
        }

        $keys = $signer->generateKeyPair();

        if (file_put_contents($output, $keys['secret_key'].PHP_EOL, LOCK_EX) === false) {
            $this->error("Unable to write the private key to {$output}.");

            return self::FAILURE;
        }
        if (! chmod($output, 0600)) {
            $this->warn("Unable to restrict permissions of {$output}: protect this file manually.");
        }

        $realOutput = realpath($output);
        $realBase = realpath(base_path());
        if ($realOutput !== false && $realBase !== false && str_starts_with($realOutput, $realBase.DIRECTORY_SEPARATOR)) {
            $this->warn('The private key was written INSIDE the application directory. Move it to the release machine and never commit or deploy it.');
        }

        $publicRaw = base64_decode($keys['public_key'], true);
        $fingerprint = $publicRaw === false ? '?' : UpdatePackageVerifier::fingerprint($publicRaw);

        $this->info("Private key written to {$output} (keep it secret, offline).");
        $this->line("Public key fingerprint: {$fingerprint}");
        $this->line('Add the PUBLIC key to the .env of every site that must accept your packages:');
        $this->line("CMS_UPDATE_PUBLIC_KEYS={$keys['public_key']}");

        return self::SUCCESS;
    }
}
