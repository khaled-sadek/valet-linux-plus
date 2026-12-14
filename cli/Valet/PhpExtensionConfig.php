<?php

namespace Valet;

use ConsoleComponents\Writer;
use InvalidArgumentException;

/**
 * Manage Valet drop-in INI overrides (99-valet-<ext>.ini) and inspect effective PHP extension settings.
 */
class PhpExtensionConfig
{
    public const MANAGED_HEADER = '; Managed by Valet Linux Plus — do not edit manually';
    public const FILE_PREFIX = '99-valet-';

    private Filesystem $files;
    private PhpFpm $phpFpm;
    private ExtensionInputValidator $validator;
    private IniOverrideParser $parser;
    private ExtensionPresetCatalog $catalog;
    private PhpIniInspector $inspector;

    /**
     * Create a new PhpExtensionConfig instance.
     */
    public function __construct(
        CommandLine $cli,
        Filesystem $files,
        PhpFpm $phpFpm,
        ?ExtensionInputValidator $validator = null,
        ?IniOverrideParser $parser = null,
        ?ExtensionPresetCatalog $catalog = null
    ) {
        $this->files = $files;
        $this->phpFpm = $phpFpm;
        $this->validator = $validator ?? new ExtensionInputValidator();
        $this->parser = $parser ?? new IniOverrideParser();
        $this->catalog = $catalog ?? new ExtensionPresetCatalog();
        $this->inspector = new PhpIniInspector($cli, $files, $phpFpm, $this->validator, $this->parser);
    }

    /**
     * Get curated presets for all extensions or a specific extension.
     *
     * @return array<string, array<string, mixed>>
     */
    public function presets(?string $extension = null): array
    {
        if ($extension === null) {
            return $this->catalog->all();
        }

        return $this->catalog->forExtension($this->validator->normalizeExtensionName($extension));
    }

    /**
     * Read Valet overrides and effective INI directives for a PHP extension.
     *
     * @return array{
     *     extension: string,
     *     php_version: string,
     *     override_files: array<int, string>,
     *     overrides: array<string, string>,
     *     effective: array<string, string>,
     *     directives: array<string, array{effective: ?string, override: ?string}>
     * }
     */
    public function getConfig(string $extension, ?string $version = null): array
    {
        $normalizedExt = $this->validator->normalizeExtensionName($extension);
        $targetVersion = $this->resolveVersion($version);

        return $this->inspector->inspect($normalizedExt, $targetVersion, self::FILE_PREFIX);
    }

    /**
     * Merge and persist INI directive overrides into 99-valet-<ext>.ini across active conf.d directories.
     *
     * @param array<string, string|int|float|bool> $settings
     */
    public function setConfig(string $extension, array $settings, ?string $version = null, bool $restartFpm = true): bool
    {
        $normalizedExt = $this->validator->normalizeExtensionName($extension);
        $normalizedSettings = $this->validator->normalizeSettings($normalizedExt, $settings);
        $targetVersion = $this->resolveVersion($version);

        return $this->writeConfig($normalizedExt, $normalizedSettings, $targetVersion, $restartFpm);
    }

    /**
     * Apply a curated preset (with optional explicit overrides merged on top) for an extension.
     *
     * @param array<string, string|int|float|bool> $extraSettings
     */
    public function applyPreset(
        string $extension,
        string $preset,
        ?string $version = null,
        bool $restartFpm = true,
        array $extraSettings = []
    ): bool {
        $normalizedExt = $this->validator->normalizeExtensionName($extension);
        $normalizedPreset = strtolower(trim($preset));
        $presets = $this->catalog->forExtension($normalizedExt);

        if ($presets === []) {
            throw new InvalidArgumentException(sprintf('No presets are defined for extension [%s].', $normalizedExt));
        }

        if (!array_key_exists($normalizedPreset, $presets)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown preset [%s] for [%s]. Available presets: %s.',
                $preset,
                $normalizedExt,
                implode(', ', array_keys($presets))
            ));
        }

        $merged = $presets[$normalizedPreset];
        if ($extraSettings !== []) {
            $merged = array_merge($merged, $this->validator->normalizeSettings($normalizedExt, $extraSettings));
        }

        $targetVersion = $this->resolveVersion($version);

        return $this->writeConfig($normalizedExt, $merged, $targetVersion, $restartFpm);
    }

    /**
     * Remove Valet override files (99-valet-<ext>.ini) and restart PHP-FPM only if at least one file was deleted.
     */
    public function resetConfig(string $extension, ?string $version = null, bool $restartFpm = true): bool
    {
        $normalizedExt = $this->validator->normalizeExtensionName($extension);
        $targetVersion = $this->resolveVersion($version);
        $removed = false;

        foreach ($this->phpFpm->confDirsForVersion($targetVersion) as $dir) {
            $filePath = $this->overrideFilePath($dir, $normalizedExt);
            if ($this->files->exists($filePath)) {
                $this->files->unlink($filePath);
                $removed = true;
            }
        }

        if (!$removed) {
            Writer::info(sprintf('No Valet configuration overrides found for [%s] on PHP [%s].', $normalizedExt, $targetVersion));

            return false;
        }

        if ($restartFpm) {
            $this->phpFpm->restart($targetVersion);
        }

        Writer::info(sprintf('Reset configuration overrides for [%s] on PHP [%s].', $normalizedExt, $targetVersion));

        return true;
    }

    /**
     * Set Xdebug 3 mode(s) strictly while preserving other overrides in 99-valet-xdebug.ini.
     */
    public function setXdebugMode(string $modes, ?string $version = null, bool $restartFpm = true): bool
    {
        $normalizedModes = $this->validator->normalizeXdebugModes($modes);
        $targetVersion = $this->resolveVersion($version);

        $status = $this->phpFpm->extensionStatus('xdebug', $targetVersion);
        if (!$status['enabled']) {
            Writer::warn(sprintf(
                'Extension [xdebug] is not currently enabled for PHP [%s]. Enable it with `valet ext:enable xdebug --phpVersion=%s`.',
                $targetVersion,
                $targetVersion
            ));
        }

        return $this->writeConfig('xdebug', ['xdebug.mode' => $normalizedModes], $targetVersion, $restartFpm);
    }

    /**
     * Inspect effective and override Xdebug status for the target PHP version.
     *
     * @return array{
     *     php_version: string,
     *     enabled: bool,
     *     mode: ?string,
     *     client_host: ?string,
     *     client_port: ?string,
     *     start_with_request: ?string,
     *     override_files: array<int, string>
     * }
     */
    public function xdebugStatus(?string $version = null): array
    {
        $targetVersion = $this->resolveVersion($version);
        $status = $this->phpFpm->extensionStatus('xdebug', $targetVersion);
        $config = $this->inspector->inspect('xdebug', $targetVersion, self::FILE_PREFIX);

        $pick = static fn (string $key): ?string => $config['effective'][$key] ?? $config['overrides'][$key] ?? null;

        return [
            'php_version'        => $targetVersion,
            'enabled'            => $status['enabled'],
            'mode'               => $pick('xdebug.mode'),
            'client_host'        => $pick('xdebug.client_host'),
            'client_port'        => $pick('xdebug.client_port'),
            'start_with_request' => $pick('xdebug.start_with_request'),
            'override_files'     => $config['override_files'],
        ];
    }

    /**
     * @param array<string, string> $normalizedSettings
     */
    private function writeConfig(string $normalizedExt, array $normalizedSettings, string $targetVersion, bool $restartFpm): bool
    {
        $confDirs = $this->phpFpm->confDirsForVersion($targetVersion);
        if ($confDirs === []) {
            Writer::warn(sprintf('No PHP conf.d directories found for PHP [%s].', $targetVersion));

            return false;
        }

        foreach ($confDirs as $dir) {
            $filePath = $this->overrideFilePath($dir, $normalizedExt);
            $existing = $this->files->exists($filePath)
                ? $this->parser->parse($this->files->get($filePath))
                : [];

            $merged = array_merge($existing, $normalizedSettings);
            $this->files->put($filePath, $this->parser->render($merged, self::MANAGED_HEADER));
        }

        if ($restartFpm) {
            $this->phpFpm->restart($targetVersion);
        }

        Writer::info(sprintf('Updated configuration for [%s] on PHP [%s].', $normalizedExt, $targetVersion));

        return true;
    }

    private function resolveVersion(?string $version): string
    {
        $raw = ($version !== null && $version !== '') ? $version : $this->phpFpm->getCurrentVersion();
        $normalized = $this->phpFpm->normalizePhpVersion($raw);
        if ($normalized === '') {
            throw new InvalidArgumentException(sprintf('Invalid PHP version [%s] specified.', $raw));
        }

        return $normalized;
    }

    private function overrideFilePath(string $confDir, string $normalizedExt): string
    {
        return $confDir . '/' . self::FILE_PREFIX . $normalizedExt . '.ini';
    }
}
