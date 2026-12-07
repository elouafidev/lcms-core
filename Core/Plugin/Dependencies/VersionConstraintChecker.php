<?php

declare(strict_types=1);

namespace Core\Plugin\Dependencies;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

/**
 * Composer-compatible version constraint evaluation (P9-T6, ADR-0010).
 *
 * Supports every Composer constraint form: ^1.2, ~1.2, >=1.0 <2.0,
 * 1.0 - 2.0, 1.*, ^1.0 || ^2.0, etc.
 */
class VersionConstraintChecker
{
    private readonly VersionParser $parser;

    public function __construct(?VersionParser $parser = null)
    {
        $this->parser = $parser ?? new VersionParser;
    }

    public function isValidConstraint(string $constraint): bool
    {
        if (trim($constraint) === '') {
            return false;
        }

        try {
            $this->parser->parseConstraints($constraint);

            return true;
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    public function isValidVersion(string $version): bool
    {
        if (trim($version) === '') {
            return false;
        }

        try {
            $this->parser->normalize($version);

            return true;
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /**
     * Whether $version satisfies $constraint. An invalid version or constraint never satisfies.
     */
    public function satisfies(string $version, string $constraint): bool
    {
        if (! $this->isValidVersion($version) || ! $this->isValidConstraint($constraint)) {
            return false;
        }

        return Semver::satisfies($version, $constraint);
    }

    public function parser(): VersionParser
    {
        return $this->parser;
    }
}
