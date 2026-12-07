<?php

declare(strict_types=1);

namespace Core\Console\Commands;

use Core\Updater\Package\UpdatePackageSigner;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Builds a signed LCMS Core update package from a source directory (ADR-0009).
 */
class UpdatePackageCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cms:update:package
        {source : Directory laid out like the application root (Core/, config/cms.php, database/migrations/)}
        {--release= : Version of the package (SemVer, e.g. 2.1.0)}
        {--min-core= : Minimum installed Core version required (default 0.0.0)}
        {--key= : Path of the PRIVATE key file created by cms:update:keygen}
        {--output= : Path of the ZIP package to create}';

    /**
     * @var string
     */
    protected $description = 'Build a signed LCMS Core update package (update.json + update.sig + files)';

    public function handle(UpdatePackageSigner $signer): int
    {
        $source = $this->argument('source');
        $release = $this->option('release');
        $keyFile = $this->option('key');
        $output = $this->option('output');
        $minCore = $this->option('min-core');

        if (! is_string($source) || ! is_string($release) || ! is_string($keyFile) || ! is_string($output)) {
            $this->error('The source argument and the --release, --key and --output options are required.');

            return self::FAILURE;
        }

        $secretKey = is_file($keyFile) ? file_get_contents($keyFile) : false;
        if ($secretKey === false) {
            $this->error("Unable to read the private key file {$keyFile}.");

            return self::FAILURE;
        }

        try {
            $signer->buildFromDirectory($source, [
                'version' => $release,
                'min_core_version' => is_string($minCore) && $minCore !== '' ? $minCore : '0.0.0',
            ], $secretKey, $output);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Signed Core update package {$release} written to {$output}.");

        return self::SUCCESS;
    }
}
