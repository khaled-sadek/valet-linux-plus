<?php

namespace Valet;

/**
 * Inspect Valet INI override files and query effective directives from target PHP executables.
 */
class PhpIniInspector
{
    private CommandLine $cli;
    private Filesystem $files;
    private PhpFpm $phpFpm;
    private ExtensionInputValidator $validator;
    private IniOverrideParser $parser;

    /**
     * Create a new PhpIniInspector instance.
     */
    public function __construct(
        CommandLine $cli,
        Filesystem $files,
        PhpFpm $phpFpm,
        ExtensionInputValidator $validator,
        IniOverrideParser $parser
    ) {
        $this->cli = $cli;
        $this->files = $files;
        $this->phpFpm = $phpFpm;
        $this->validator = $validator;
        $this->parser = $parser;
    }

    /**
     * Inspect both Valet override files and effective INI directives for an extension.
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
    public function inspect(string $normalizedExt, string $targetVersion, string $filePrefix): array
    {
        $overrideFiles = [];
        $overrides = [];

        foreach ($this->phpFpm->confDirsForVersion($targetVersion) as $dir) {
            $filePath = $dir . '/' . $filePrefix . $normalizedExt . '.ini';
            if (!$this->files->exists($filePath)) {
                continue;
            }

            $overrideFiles[] = $filePath;
            $overrides = array_merge($overrides, $this->parser->parse($this->files->get($filePath)));
        }

        ksort($overrides, SORT_STRING);
        $effective = $this->readEffectiveIni($normalizedExt, $targetVersion);

        $allKeys = array_unique(array_merge(array_keys($effective), array_keys($overrides)));
        sort($allKeys, SORT_STRING);

        $directives = [];
        foreach ($allKeys as $key) {
            $directives[$key] = [
                'effective' => $effective[$key] ?? null,
                'override'  => $overrides[$key] ?? null,
            ];
        }

        return [
            'extension'      => $normalizedExt,
            'php_version'    => $targetVersion,
            'override_files' => $overrideFiles,
            'overrides'      => $overrides,
            'effective'      => $effective,
            'directives'     => $directives,
        ];
    }

    /**
     * Query effective INI directives from the target PHP binary using ini_get_all(null, false).
     *
     * @return array<string, string>
     */
    private function readEffectiveIni(string $normalizedExt, string $targetVersion): array
    {
        $phpBin = $this->phpFpm->getPhpExecutablePath($targetVersion);
        if (!is_string($phpBin) || $phpBin === '' || !$this->files->exists($phpBin)) {
            return [];
        }

        $prefix = $this->validator->iniPrefixForExtension($normalizedExt) . '.';
        // Use strpos() in the target snippet so isolated legacy PHP binaries (7.x) remain compatible.
        $code = 'echo json_encode(array_filter(ini_get_all(null, false) ?: [], static function ($k) { return strpos($k, '
            . var_export($prefix, true)
            . ') === 0; }, ARRAY_FILTER_USE_KEY));';

        $decoded = json_decode(trim($this->cli->run(escapeshellarg($phpBin) . ' -r ' . escapeshellarg($code))), true);
        if (!is_array($decoded)) {
            return [];
        }

        return $this->normalizeDecodedIni($decoded);
    }

    /**
     * @param array<mixed> $decoded
     * @return array<string, string>
     */
    private function normalizeDecodedIni(array $decoded): array
    {
        $effective = [];

        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                continue;
            }

            if (is_array($value)) {
                $resolved = $value['local_value'] ?? $value['global_value'] ?? '';
                $effective[$key] = is_scalar($resolved) ? (string) $resolved : '';
                continue;
            }

            $effective[$key] = is_scalar($value) ? (string) $value : '';
        }

        ksort($effective, SORT_STRING);

        return $effective;
    }
}
