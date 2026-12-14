<?php

namespace Valet;

use InvalidArgumentException;

/**
 * Pure validation, normalization, and smart prefix resolution for PHP extension INI inputs.
 */
class ExtensionInputValidator
{
    public const ALLOWED_XDEBUG_MODES = [
        'off',
        'develop',
        'coverage',
        'debug',
        'gcstats',
        'profile',
        'trace',
    ];

    /**
     * Normalize and strictly validate a PHP extension name.
     */
    public function normalizeExtensionName(string $extension): string
    {
        $normalized = strtolower(trim($extension));
        $normalized = (string) preg_replace('/^php(?:\d{2,3}|\d\.\d)?-/', '', $normalized);
        $normalized = trim($normalized);

        if ($normalized === '' || preg_match('/^[a-z0-9_-]+$/', $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid PHP extension name [%s].', $extension));
        }

        return $normalized;
    }

    /**
     * Resolve the INI directive prefix for a normalized extension name.
     */
    public function iniPrefixForExtension(string $normalizedExtension): string
    {
        return $normalizedExtension === 'apcu' ? 'apc' : $normalizedExtension;
    }

    /**
     * Validate and smart-prefix an INI directive key.
     */
    public function normalizeIniKey(string $normalizedExtension, string $key): string
    {
        $trimmed = trim($key);
        if (
            $trimmed === ''
            || preg_match('/^[a-zA-Z0-9_.-]+$/', $trimmed) !== 1
            || str_starts_with($trimmed, '.')
            || str_ends_with($trimmed, '.')
            || str_contains($trimmed, '..')
        ) {
            throw new InvalidArgumentException(sprintf('Invalid INI directive key [%s].', $key));
        }

        if (str_contains($trimmed, '.')) {
            return $trimmed;
        }

        return $this->iniPrefixForExtension($normalizedExtension) . '.' . $trimmed;
    }

    /**
     * Validate an INI directive value and convert scalar values safely.
     */
    public function validateIniValue(string|int|float|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $stringValue = (string) $value;
        if (preg_match('/[\r\n\0]/', $stringValue) === 1) {
            throw new InvalidArgumentException('INI directive value contains invalid control characters.');
        }

        return $stringValue;
    }

    /**
     * Validate, trim, and deduplicate Xdebug 3 mode strings while preserving order.
     */
    public function normalizeXdebugModes(string $modes): string
    {
        $normalized = [];

        foreach (explode(',', $modes) as $part) {
            $mode = strtolower(trim($part));
            if ($mode === '' || !in_array($mode, self::ALLOWED_XDEBUG_MODES, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid Xdebug mode [%s]. Allowed modes: %s.',
                    trim($part),
                    implode(', ', self::ALLOWED_XDEBUG_MODES)
                ));
            }

            if (!in_array($mode, $normalized, true)) {
                $normalized[] = $mode;
            }
        }

        if (in_array('off', $normalized, true) && count($normalized) > 1) {
            throw new InvalidArgumentException('Xdebug mode "off" cannot be combined with other modes.');
        }

        return implode(',', $normalized);
    }

    /**
     * Validate and normalize a map of INI directive settings for an extension.
     *
     * @param array<mixed> $settings
     * @return array<string, string>
     */
    public function normalizeSettings(string $normalizedExtension, array $settings): array
    {
        if ($settings === []) {
            throw new InvalidArgumentException('At least one INI directive must be provided.');
        }

        $normalized = [];
        foreach ($settings as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('INI directive keys must be strings.');
            }
            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                throw new InvalidArgumentException(sprintf('INI directive [%s] must have a scalar value.', $key));
            }

            $normalizedKey = $this->normalizeIniKey($normalizedExtension, $key);
            $validatedValue = $this->validateIniValue($value);
            if ($normalizedKey === 'xdebug.mode') {
                $validatedValue = $this->normalizeXdebugModes($validatedValue);
            }

            $normalized[$normalizedKey] = $validatedValue;
        }

        return $normalized;
    }
}
