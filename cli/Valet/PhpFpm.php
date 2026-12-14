<?php

namespace Valet;

use ConsoleComponents\Writer;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;
use Valet\Facades\DevTools as DevToolsFacade;
use Valet\PackageManagers\Apt;
use Valet\PackageManagers\Dnf;
use Valet\PackageManagers\Eopkg;
use Valet\PackageManagers\PackageKit;
use Valet\PackageManagers\Pacman;
use Valet\PackageManagers\Yum;

class PhpFpm
{
    protected Configuration $config;
    protected PackageManager $pm;
    protected ServiceManager $sm;
    protected CommandLine $cli;
    protected Filesystem $files;
    protected Site $site;
    protected Nginx $nginx;

    public const SUPPORTED_PHP_VERSIONS = [
        '8.2',
        '8.3',
        '8.4',
        '8.5',
        '8.6',
    ];

    public const ISOLATION_SUPPORTED_PHP_VERSIONS = [
        '7.0',
        '7.1',
        '7.2',
        '7.3',
        '7.4',
        '8.0',
        '8.1',
        ...self::SUPPORTED_PHP_VERSIONS
    ];

    public const COMMON_EXTENSIONS = [
        'cli',
        'mysql',
        'gd',
        'zip',
        'xml',
        'curl',
        'mbstring',
        'pgsql',
        'intl',
        'posix',
        'bcmath',
        'ctype',
        'dom',
        'fileinfo',
        'iconv',
        'opcache',
        'openssl',
        'pcntl',
        'pdo',
        'phar',
        'simplexml',
        'sockets',
        'sqlite',
        'tokenizer',
        'xmlreader',
        'xmlwriter',
    ];

    public const BUILTIN_MODULES = [
        'core',
        'date',
        'filter',
        'hash',
        'json',
        'lexbor',
        'libxml',
        'pcre',
        'random',
        'readline',
        'reflection',
        'session',
        'spl',
        'standard',
        'uri',
        'zlib',
    ];

    public const EXTENSION_ALIASES = [
        'zend opcache' => 'opcache',
        'pdo_mysql'    => 'mysql',
        'mysqli'       => 'mysql',
        'mysqlnd'      => 'mysql',
        'pdo_pgsql'    => 'pgsql',
        'pdo_sqlite'   => 'sqlite',
        'sqlite3'      => 'sqlite',
        'pdo_odbc'     => 'odbc',
        'pdo_dblib'    => 'dblib',
        'pdo_firebird' => 'firebird',
    ];

    public const FPM_CONFIG_FILE_NAME = 'valet.conf';

    /**
     * Create a new PHP FPM class instance.
     */
    public function __construct(
        Configuration $config,
        PackageManager $pm,
        ServiceManager $sm,
        CommandLine $cli,
        Filesystem $files,
        Site $site,
        Nginx $nginx
    ) {
        $this->config = $config;
        $this->pm = $pm;
        $this->sm = $sm;
        $this->cli = $cli;
        $this->files = $files;
        $this->site = $site;
        $this->nginx = $nginx;
    }

    /**
     * Install and configure PHP FPM.
     */
    public function install(?string $version = null, bool $installExt = true): void
    {
        $version = $version ?: $this->getCurrentVersion();
        $version = $this->normalizePhpVersion($version);
        if ($version === '') {
            return;
        }

        $packageName = $this->pm->getPhpFpmName($version);
        if (!$this->pm->installed($packageName)) {
            $this->pm->ensureInstalled($packageName);
            $this->sm->enable($this->serviceName($version));
        }

        if ($installExt) {
            $this->installExtensions($version);
        }

        $this->files->ensureDirExists('/var/log', user());

        $this->installConfiguration($version);

        $this->restart($version);
    }

    /**
     * Uninstall PHP FPM valet config.
     */
    public function uninstall(?string $version = null): void
    {
        $version = $version ?: $this->getCurrentVersion();
        $version = $this->normalizePhpVersion($version);
        if ($version === '') {
            return;
        }

        $fpmConfPath = $this->fpmConfigPath($version) . '/' . self::FPM_CONFIG_FILE_NAME;
        if ($this->files->exists($fpmConfPath)) {
            $this->files->unlink($fpmConfPath);
            $this->stop($version);
        }
    }

    /**
     * Change the php-fpm version.
     */
    public function switchVersion(
        string $version,
        bool $updateCli = false,
        bool $ignoreExt = false
    ): void {
        $currentVersion = $this->getCurrentVersion();
        // Validate if in use
        $version = $this->normalizePhpVersion($version);

        Writer::info('Changing php version...');

        $this->install($version, !$ignoreExt);

        if ($this->sm->disabled($this->serviceName($version))) {
            $this->sm->enable($this->serviceName($version));
        }

        $this->config->set('php_version', $version);

        $this->stopIfUnused($currentVersion);

        $this->updateNginxConfigFiles($version);
        $this->nginx->restart();
        $this->status($version);
        if ($updateCli) {
            $cliPath = $this->pm->getPhpCliPath($version);
            $this->config->set('fallback_binary', $cliPath);

            if ($this->pm instanceof Pacman) {
                $this->cli->run('ln -snf ' . realpath(VALET_ROOT_PATH . '/php') . ' /usr/local/bin/php');
            } else {
                $this->cli->run('update-alternatives --set php ' . $cliPath);
            }
        }
    }

    /**
     * Restart the PHP FPM process.
     * @param null|mixed $version
     */
    public function restart($version = null): void
    {
        $this->sm->restart($this->serviceName($version));
    }

    /**
     * Stop the PHP FPM process.
     * @param null|mixed $version
     */
    public function stop($version = null): void
    {
        $this->sm->stop($this->serviceName($version));
    }

    /**
     * PHP-FPM service status.
     * @param null|mixed $version
     */
    public function status($version = null): void
    {
        $this->sm->printStatus($this->serviceName($version));
    }

    /**
     * Get FPM socket file name for a given PHP version.
     */
    public function socketFileName(string $version = null): string
    {
        if (!$version) {
            $version = $this->getCurrentVersion();
        }
        $version = preg_replace('~[^\d]~', '', $version);

        return "valet{$version}.sock";
    }

    /**
     * Normalize inputs (php-x.x, php@x.x, phpx.x, phpxx) to version (x.x).
     */
    public function normalizePhpVersion(string $version): string
    {
        preg_match(
            '/^(?:php[@-]?)?(?<MAJOR_VERSION>[\d]{1}).?(?<MINOR_VERSION>[\d]{1})$/i',
            $version,
            $matches
        );

        if (!isset($matches['MAJOR_VERSION'], $matches['MINOR_VERSION'])) {
            return '';
        }

        return \sprintf('%s.%s', $matches['MAJOR_VERSION'], $matches['MINOR_VERSION']);
    }

    /**
     * Get installed PHP version.
     */
    public function getCurrentVersion(): string
    {
        return $this->config->get('php_version', $this->getDefaultVersion());
    }

    /**
     * Get executable php path.
     * @return false|string
     */
    public function getPhpExecutablePath(string $version = null)
    {
        if (!$version) {
            $configuredVersion = $this->config->get('php_version');
            $version = is_string($configuredVersion) ? $configuredVersion : null;
        }

        if (!$version) {
            $fallbackBinary = $this->config->get('fallback_binary');

            return is_string($fallbackBinary) && $fallbackBinary !== ''
                ? $fallbackBinary
                : DevToolsFacade::getBin('php', ['/usr/local/bin/php']);
        }

        $version = $this->normalizePhpVersion($version);
        $cliPath = $this->pm->getPhpCliPath($version);

        return DevToolsFacade::getBin(basename($cliPath), ['/usr/local/bin/php']);
    }

    public function fpmSocketFile(string $version): string
    {
        return VALET_HOME_PATH . '/' . $this->socketFileName($version);
    }

    public function updateHomePath(string $oldHomePath, string $newHomePath): void
    {
        foreach (self::ISOLATION_SUPPORTED_PHP_VERSIONS as $version) {
            try {
                $confPath = $this->fpmConfigPath($version) . '/' . self::FPM_CONFIG_FILE_NAME;
                if ($this->files->exists($confPath)) {
                    $valetConf = $this->files->get($confPath);
                    $valetConf = str_replace($oldHomePath, $newHomePath, $valetConf);
                    $this->files->put($confPath, $valetConf);
                }
            } catch (\DomainException $domainException) {
            }
        }
    }

    /**
     * Validate PHP version.
     */
    public function validateVersion(string $version): bool
    {
        if (!in_array($version, self::SUPPORTED_PHP_VERSIONS)) {
            return false;
        }

        return true;
    }

    /**
     * Stop a given PHP version, if that specific version isn't being used globally or by any sites.
     */
    public function stopIfUnused(string $version): void
    {
        $version = $this->normalizePhpVersion($version);

        if (!in_array($version, $this->utilizedPhpVersions())) {
            $this->stop($version);
        }
    }

    /**
     * Get loaded PHP extensions for a given PHP version.
     *
     * @return array<int, string>
     */
    public function loadedExtensions(?string $version = null): array
    {
        $version = $this->normalizePhpVersion($version ?: $this->getCurrentVersion());
        if ($version === '') {
            return [];
        }

        $targetCli = $this->pm->getPhpCliPath($version);
        if ($targetCli === '' || !$this->files->exists($targetCli)) {
            return [];
        }

        $modules = $this->rawModulesFromOutput($this->cli->run($targetCli . ' -m'));
        natcasesort($modules);

        return array_values($modules);
    }

    /**
     * Get the installation and activation status of a PHP extension.
     *
     * @return array{extension: string, php_version: string, status: string, installed: bool, enabled: bool, package: string}
     */
    public function extensionStatus(string $extension, ?string $version = null): array
    {
        $version = $this->normalizePhpVersion($version ?: $this->getCurrentVersion());
        $extension = $this->normalizeExtensionName($extension);
        $isCore = $this->isBuiltinExtension($extension, $version);

        $targetCli = $version !== '' ? $this->pm->getPhpCliPath($version) : '';
        $modules = $this->expandExtensionModules($extension);
        $enabled = $version !== '' && $extension !== '' && $this->areModulesLoaded($modules, $targetCli);

        $resolvedPackage = (!$isCore && $version !== '' && $extension !== '')
            ? $this->resolveExtensionPackage($extension, $this->pm->getPhpExtensionPrefix($version), $version)
            : null;

        $hasConfDIni = (!$enabled && !$isCore && $version !== '' && $extension !== '')
            && $this->hasExtensionConfDIni($version, $modules);

        $installed = $enabled
            || $isCore
            || $hasConfDIni
            || ($resolvedPackage !== null && $this->pm->installed($resolvedPackage));

        return [
            'extension'   => $extension,
            'php_version' => $version,
            'status'      => $this->resolveExtensionStatusLabel($enabled, $isCore, $installed),
            'installed'   => $installed,
            'enabled'     => $enabled,
            'package'     => $resolvedPackage ?? 'Built-in',
        ];
    }

    /**
     * Enable (and install if missing) a PHP extension for the given PHP version.
     */
    public function enableExtension(string $extension, ?string $version = null, bool $restartFpm = true): bool
    {
        $version = $this->normalizePhpVersion($version ?: $this->getCurrentVersion());
        $extension = $this->normalizeExtensionName($extension);
        if ($version === '' || $extension === '') {
            return false;
        }

        $this->deduplicateConfDAndPhpIniExtensions($version);

        $targetCli = $this->pm->getPhpCliPath($version);
        $modules = $this->expandExtensionModules($extension);

        if ($this->areModulesLoaded($modules, $targetCli)) {
            Writer::info("Extension [{$extension}] is already enabled for PHP [{$version}].");

            return true;
        }

        $this->enableMissingExtensions($version, [$extension], $targetCli);

        if ($this->areModulesLoaded($modules, $targetCli)) {
            $this->deduplicateConfDAndPhpIniExtensions($version);
            if ($restartFpm) {
                $this->restart($version);
            }
            Writer::info("Extension [{$extension}] has been enabled for PHP [{$version}].");

            return true;
        }

        $package = $this->resolveExtensionPackage($extension, $this->pm->getPhpExtensionPrefix($version), $version);
        if ($package !== null) {
            $this->pm->ensureInstalled($package);
        }

        $this->enableMissingExtensions($version, [$extension], $targetCli);
        $this->deduplicateConfDAndPhpIniExtensions($version);

        if ($restartFpm) {
            $this->restart($version);
        }

        Writer::info("Extension [{$extension}] has been enabled for PHP [{$version}].");

        return true;
    }

    /**
     * Disable a PHP extension for the given PHP version.
     */
    public function disableExtension(string $extension, ?string $version = null, bool $restartFpm = true): bool
    {
        $version = $this->normalizePhpVersion($version ?: $this->getCurrentVersion());
        $extension = $this->normalizeExtensionName($extension);
        if ($version === '' || $extension === '') {
            return false;
        }

        if ($this->isBuiltinExtension($extension, $version)) {
            Writer::warn("Extension [{$extension}] is compiled into PHP [{$version}] core and cannot be disabled.");

            return false;
        }

        $modules = $this->expandExtensionModules($extension);
        $versionWithoutDot = (string) preg_replace('~[^\d]~', '', $version);

        foreach ($this->extensionConfDirs($version, $versionWithoutDot) as $dir) {
            foreach ($this->files->scandir($dir) as $file) {
                if (!str_ends_with(strtolower($file), '.ini')) {
                    continue;
                }

                $this->commentDuplicateExtensionsInIni($dir . '/' . $file, $modules);
            }
        }

        foreach ($this->extensionPhpIniFiles($version, $versionWithoutDot) as $iniFile) {
            $this->commentDuplicateExtensionsInIni($iniFile, $modules);
        }

        if ($restartFpm) {
            $this->restart($version);
        }

        Writer::info("Extension [{$extension}] has been disabled for PHP [{$version}].");

        return true;
    }

    /**
     * Get active extension conf.d directories for the given PHP version.
     *
     * @return array<int, string>
     */
    public function confDirsForVersion(?string $version = null): array
    {
        $version = $this->normalizePhpVersion($version ?: $this->getCurrentVersion());
        if ($version === '') {
            return [];
        }

        $versionWithoutDot = (string) preg_replace('~[^\d]~', '', $version);

        return $this->extensionConfDirs($version, $versionWithoutDot);
    }

    /**
     * Determine php service name.
     */
    private function serviceName(string $version = null): string
    {
        if (!$version) {
            $version = $this->getCurrentVersion();
        }

        return $this->pm->getPhpFpmName($version);
    }

    private function updateNginxConfigFiles(string $version): void
    {
        //Action 1: Update all separate secured versions
        $this->nginx->configuredSites()->map(function ($file) use ($version) {
            $content = $this->files->get(VALET_HOME_PATH . '/Nginx/' . $file);
            if (!$content) {
                return;
            }
            if (strpos($content, '# ' . ISOLATED_PHP_VERSION) !== false) {
                return;
            }
            preg_match_all('/unix:(.*?.sock)/m', $content, $matchCount);
            if (!count($matchCount)) {
                return;
            }
            $content = preg_replace(
                '/unix:(.*?.sock)/m',
                'unix:' . VALET_HOME_PATH . '/' . $this->socketFileName($version),
                $content
            );
            $this->files->put(VALET_HOME_PATH . '/Nginx/' . $file, $content);
        });

        //Action 2: Update NGINX valet.conf for php socket version.
        $this->nginx->installServer($version);
    }

    private function installExtensions(string $version): void
    {
        $extensionPrefix = $this->pm->getPhpExtensionPrefix($version);
        $targetCli = $this->pm->getPhpCliPath($version);
        $requiredExtensions = array_values(array_filter(
            self::COMMON_EXTENSIONS,
            static fn (string $ext): bool => !($ext === 'opcache' && version_compare($version, '8.5', '>='))
        ));

        $this->deduplicateConfDAndPhpIniExtensions($version);

        if ($targetCli !== '' && $this->files->exists($targetCli)) {
            $loadedCanonical = $this->canonicalModulesFromOutput($this->cli->run($targetCli . ' -m'));
            $missingExtensions = array_values(array_diff($requiredExtensions, array_merge(['cli'], $loadedCanonical)));
            if ($missingExtensions === []) {
                return;
            }

            $missingPackages = $this->resolveExtensionPackages($missingExtensions, $extensionPrefix, $version);
            if ($missingPackages !== []) {
                $this->pm->ensureInstalled(implode(' ', $missingPackages));
            }

            $this->enableMissingExtensions($version, $requiredExtensions, $targetCli);
            $this->deduplicateConfDAndPhpIniExtensions($version);

            return;
        }

        $baselinePackages = $this->resolveExtensionPackages($requiredExtensions, $extensionPrefix, $version);
        if ($baselinePackages !== []) {
            $this->pm->ensureInstalled(implode(' ', $baselinePackages));
        }

        $this->enableMissingExtensions($version, $requiredExtensions, $targetCli);
        $this->deduplicateConfDAndPhpIniExtensions($version);
    }

    /**
     * @param array<int, string> $extensions
     * @return array<int, string>
     */
    private function resolveExtensionPackages(array $extensions, string $extensionPrefix, string $version = ''): array
    {
        $packages = [];

        foreach ($extensions as $extension) {
            $package = $this->resolveExtensionPackage($extension, $extensionPrefix, $version);
            if ($package !== null) {
                $packages[] = $package;
            }
        }

        return array_values(array_unique($packages));
    }

    private function resolveExtensionPackage(string $extension, string $extensionPrefix, string $version = ''): ?string
    {
        if ($extension === 'opcache' && $version !== '' && version_compare($version, '8.5', '>=')) {
            return null;
        }

        if ($this->pm instanceof Apt || $this->pm instanceof PackageKit || $this->pm instanceof Eopkg) {
            $debianMap = [
                'openssl'   => null,
                'pcntl'     => null,
                'sodium'    => null,
                'ctype'     => 'common',
                'calendar'  => 'common',
                'exif'      => 'common',
                'ffi'       => 'common',
                'fileinfo'  => 'common',
                'ftp'       => 'common',
                'gettext'   => 'common',
                'iconv'     => 'common',
                'pdo'       => 'common',
                'phar'      => 'common',
                'posix'     => 'common',
                'shmop'     => 'common',
                'sockets'   => 'common',
                'sysvmsg'   => 'common',
                'sysvsem'   => 'common',
                'sysvshm'   => 'common',
                'tokenizer' => 'common',
                'dom'       => 'xml',
                'simplexml' => 'xml',
                'xml'       => 'xml',
                'xmlreader' => 'xml',
                'xmlwriter' => 'xml',
                'sqlite'    => 'sqlite3',
                'dblib'     => 'sybase',
                'firebird'  => 'interbase',
            ];

            if (array_key_exists($extension, $debianMap)) {
                return $debianMap[$extension] === null ? null : $extensionPrefix . $debianMap[$extension];
            }

            return $extensionPrefix . $extension;
        }

        if ($this->pm instanceof Dnf || $this->pm instanceof Yum) {
            $redhatMap = [
                'ctype'     => 'common',
                'calendar'  => 'common',
                'exif'      => 'common',
                'fileinfo'  => 'common',
                'ftp'       => 'common',
                'gettext'   => 'common',
                'iconv'     => 'common',
                'openssl'   => 'common',
                'pcntl'     => 'common',
                'phar'      => 'common',
                'sockets'   => 'common',
                'tokenizer' => 'common',
                'bz2'       => 'common',
                'dom'       => 'xml',
                'simplexml' => 'xml',
                'xml'       => 'xml',
                'xmlreader' => 'xml',
                'xmlwriter' => 'xml',
                'xsl'       => 'xml',
                'pdo'       => 'pdo',
                'sqlite'    => 'pdo',
                'posix'     => 'process',
                'shmop'     => 'process',
                'sysvmsg'   => 'process',
                'sysvsem'   => 'process',
                'sysvshm'   => 'process',
                'mysql'     => 'mysqlnd',
            ];

            $suffix = $redhatMap[$extension] ?? $extension;

            return $extensionPrefix . $suffix;
        }

        return $extensionPrefix . $extension;
    }

    /**
     * @param array<int, string> $desiredExtensions
     */
    private function enableMissingExtensions(string $version, array $desiredExtensions, string $targetCli): void
    {
        if ($targetCli === '' || !$this->files->exists($targetCli)) {
            return;
        }

        $rawLoadedModules = $this->rawModulesFromOutput($this->cli->run($targetCli . ' -m'));
        $versionWithoutDot = (string) preg_replace('~[^\d]~', '', $version);
        $confDirs = $this->extensionConfDirs($version, $versionWithoutDot);
        $iniFiles = $this->extensionPhpIniFiles($version, $versionWithoutDot);

        $dirEntries = [];
        foreach ($confDirs as $dir) {
            $dirEntries[$dir] = $this->files->scandir($dir);
        }

        foreach ($desiredExtensions as $extension) {
            if ($extension === 'cli') {
                continue;
            }

            foreach ($this->expandExtensionModules($extension) as $module) {
                if ($this->isModuleLoaded($module, $rawLoadedModules)) {
                    continue;
                }

                $enabled = $this->enableModuleInConfDirs($module, $dirEntries);
                if (!$enabled) {
                    $this->enableModuleInIniFiles($module, $iniFiles, $dirEntries, $confDirs);
                }
            }
        }
    }

    private function deduplicateConfDAndPhpIniExtensions(string $version): void
    {
        $versionWithoutDot = (string) preg_replace('~[^\d]~', '', $version);
        $confDirs = $this->extensionConfDirs($version, $versionWithoutDot);
        if ($confDirs === []) {
            return;
        }

        $iniFiles = $this->extensionPhpIniFiles($version, $versionWithoutDot);
        if ($iniFiles === []) {
            return;
        }

        $activeConfDModules = [];
        foreach ($confDirs as $dir) {
            foreach ($this->files->scandir($dir) as $file) {
                if (!str_ends_with(strtolower($file), '.ini')) {
                    continue;
                }

                $contents = $this->files->get($dir . '/' . $file);
                foreach ($this->extractEnabledModulesFromIni($contents) as $module) {
                    $activeConfDModules[] = $module;
                }
            }
        }

        $activeConfDModules = array_values(array_unique($activeConfDModules));
        if ($activeConfDModules === []) {
            return;
        }

        foreach ($iniFiles as $iniFile) {
            $this->commentDuplicateExtensionsInIni($iniFile, $activeConfDModules);
        }
    }

    /**
     * @return array<int, string>
     */
    private function rawModulesFromOutput(string $output): array
    {
        $modules = [];

        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $trimmed = strtolower(trim($line));
            if ($trimmed === '' || str_starts_with($trimmed, '[')) {
                continue;
            }

            if (!preg_match('/^[a-z0-9_]+(?: [a-z0-9_]+)*$/', $trimmed)) {
                continue;
            }

            $modules[] = $trimmed;
        }

        return array_values(array_unique($modules));
    }

    /**
     * @return array<int, string>
     */
    private function canonicalModulesFromOutput(string $output): array
    {
        $canonical = [];

        foreach ($this->rawModulesFromOutput($output) as $module) {
            $mapped = self::EXTENSION_ALIASES[$module] ?? $module;
            if (in_array($mapped, self::BUILTIN_MODULES, true)) {
                continue;
            }

            $canonical[] = $mapped;
        }

        return array_values(array_unique($canonical));
    }

    /**
     * @return array<int, string>
     */
    private function expandExtensionModules(string $extension): array
    {
        return match ($extension) {
            'mysql'  => ['mysqlnd', 'mysqli', 'pdo_mysql'],
            'pgsql'  => ['pgsql', 'pdo_pgsql'],
            'sqlite' => ['sqlite3', 'pdo_sqlite'],
            default  => [$extension],
        };
    }

    /**
     * @param array<int, string> $rawLoadedModules
     */
    private function isModuleLoaded(string $module, array $rawLoadedModules): bool
    {
        if (in_array($module, $rawLoadedModules, true)) {
            return true;
        }

        return $module === 'opcache' && in_array('zend opcache', $rawLoadedModules, true);
    }

    private function normalizeExtensionName(string $extension): string
    {
        $normalized = strtolower(trim($extension));
        $normalized = (string) preg_replace('/^php(?:\d{2,3}|\d\.\d)?-/', '', $normalized);

        return trim($normalized);
    }

    /**
     * @param array<int, string> $modules
     */
    private function areModulesLoaded(array $modules, string $targetCli): bool
    {
        if ($targetCli === '' || !$this->files->exists($targetCli)) {
            return false;
        }

        $rawLoadedModules = $this->rawModulesFromOutput($this->cli->run($targetCli . ' -m'));
        foreach ($modules as $module) {
            if (!$this->isModuleLoaded($module, $rawLoadedModules)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function extensionConfDirs(string $version, string $versionWithoutDot): array
    {
        $versionedDirs = array_values(array_filter([
            '/etc/php' . $versionWithoutDot . '/conf.d',
            '/etc/php' . $version . '/conf.d',
            '/etc/php/' . $version . '/fpm/conf.d',
            '/etc/php/' . $version . '/cli/conf.d',
        ], function (string $dir): bool {
            return $this->files->isDir($dir);
        }));

        if ($versionedDirs !== []) {
            return $versionedDirs;
        }

        return $this->files->isDir('/etc/php/conf.d') ? ['/etc/php/conf.d'] : [];
    }

    /**
     * @return array<int, string>
     */
    private function extensionPhpIniFiles(string $version, string $versionWithoutDot): array
    {
        return array_values(array_filter([
            '/etc/php' . $versionWithoutDot . '/php.ini',
            '/etc/php' . $version . '/php.ini',
            '/etc/php/' . $version . '/fpm/php.ini',
            '/etc/php/' . $version . '/cli/php.ini',
        ], function (string $file): bool {
            return $this->files->exists($file);
        }));
    }

    /**
     * @param array<string, array<int, string>> $dirEntries
     */
    private function enableModuleInConfDirs(string $module, array $dirEntries): bool
    {
        $enabled = false;

        foreach ($dirEntries as $dir => $files) {
            foreach ($files as $file) {
                if (!preg_match('/^(?:\d+[-_]|php-)?' . preg_quote($module, '/') . '\.ini$/i', $file)) {
                    continue;
                }

                if ($this->uncommentExtensionInIni($dir . '/' . $file, $module)) {
                    $enabled = true;
                }
            }
        }

        return $enabled;
    }

    /**
     * @param array<int, string>                $iniFiles
     * @param array<string, array<int, string>> $dirEntries
     * @param array<int, string>                $confDirs
     */
    private function enableModuleInIniFiles(string $module, array $iniFiles, array $dirEntries, array $confDirs): void
    {
        $hasConfDIni = $this->hasConfDIniFileForModule($module, $dirEntries);
        $requirePriorPdo = !$hasConfDIni && str_starts_with(strtolower($module), 'pdo_') && $confDirs !== [];

        foreach ($iniFiles as $iniFile) {
            if ($hasConfDIni) {
                $this->commentDuplicateExtensionsInIni($iniFile, [$module]);
                continue;
            }

            $this->uncommentExtensionInIni($iniFile, $module, $requirePriorPdo);
        }
    }

    /**
     * @param array<string, array<int, string>> $dirEntries
     */
    private function hasConfDIniFileForModule(string $module, array $dirEntries): bool
    {
        foreach ($dirEntries as $files) {
            foreach ($files as $file) {
                if (preg_match('/^(?:\d+[-_]|php-)?' . preg_quote($module, '/') . '\.ini$/i', $file) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isBuiltinExtension(string $extension, string $version): bool
    {
        return in_array($extension, self::BUILTIN_MODULES, true)
            || ($extension === 'opcache' && $version !== '' && version_compare($version, '8.5', '>='));
    }

    /**
     * @param array<int, string> $modules
     */
    private function hasExtensionConfDIni(string $version, array $modules): bool
    {
        $versionWithoutDot = (string) preg_replace('~[^\d]~', '', $version);
        $dirEntries = [];

        foreach ($this->extensionConfDirs($version, $versionWithoutDot) as $dir) {
            $dirEntries[$dir] = $this->files->scandir($dir);
        }

        foreach ($modules as $module) {
            if ($this->hasConfDIniFileForModule($module, $dirEntries)) {
                return true;
            }
        }

        return false;
    }

    private function resolveExtensionStatusLabel(bool $enabled, bool $isCore, bool $installed): string
    {
        if ($enabled && $isCore) {
            return 'Enabled (Core)';
        }

        if ($enabled) {
            return 'Enabled';
        }

        return $installed ? 'Disabled' : 'Not Installed';
    }

    /**
     * @return array<int, string>
     */
    private function extractEnabledModulesFromIni(string $contents): array
    {
        $modules = [];

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $module = $this->extractEnabledModuleFromLine($line);
            if ($module !== null) {
                $modules[] = $module;
            }
        }

        return array_values(array_unique($modules));
    }

    private function extractEnabledModuleFromLine(string $line): ?string
    {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '#')) {
            return null;
        }

        $pattern = '/^(?:zend_)?extension\s*=\s*(?:"([^"\r\n]+)"|\'([^\'\r\n]+)\'|([^\s;#]+))(?:\s*(?:[;#].*)?)?$/i';
        if (preg_match($pattern, $trimmed, $matches) !== 1) {
            return null;
        }

        $value = $matches[1] !== '' ? $matches[1] : ($matches[2] !== '' ? $matches[2] : $matches[3]);
        $raw = basename(str_replace('\\', '/', $value));
        $normalized = strtolower((string) preg_replace('/\.so$/i', '', $raw));

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @param array<int, string> $modules
     */
    private function commentDuplicateExtensionsInIni(string $path, array $modules): bool
    {
        if ($modules === []) {
            return false;
        }

        $contents = $this->files->get($path);
        $lookup = array_fill_keys(array_map('strtolower', $modules), true);
        $changed = false;

        $lines = preg_split('/(\r\n|\n|\r)/', $contents, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $result = '';

        foreach ($lines as $index => $segment) {
            if ($index % 2 === 1) {
                $result .= $segment;
                continue;
            }

            $module = $this->extractEnabledModuleFromLine($segment);
            if ($module !== null && isset($lookup[$module])) {
                $result .= ';' . ltrim($segment);
                $changed = true;
                continue;
            }

            $result .= $segment;
        }

        if ($changed && $result !== $contents) {
            $this->files->put($path, $result);

            return true;
        }

        return false;
    }

    private function uncommentExtensionInIni(string $path, string $module, bool $requirePriorPdo = false): bool
    {
        $contents = $this->files->get($path);
        $pattern = '/^;\s*((?:zend_)?extension\s*=\s*(?:"|\')?(?:[^\r\n"\']*\/)?'
            . preg_quote($module, '/')
            . '(?:\.so)?(?:"|\')?(?:\s*(?:;.*)?))$/mi';

        if (!$requirePriorPdo) {
            $updated = preg_replace($pattern, '$1', $contents, -1, $count);

            if ($count > 0 && $updated !== null && $updated !== $contents) {
                $this->files->put($path, $updated);

                return true;
            }

            return false;
        }

        $pdoActive = false;
        $changed = false;
        $lines = preg_split('/(\r\n|\n|\r)/', $contents, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $result = '';

        foreach ($lines as $index => $segment) {
            if ($index % 2 === 1) {
                $result .= $segment;
                continue;
            }

            if ($this->extractEnabledModuleFromLine($segment) === 'pdo') {
                $pdoActive = true;
            }

            if ($pdoActive && preg_match($pattern, $segment, $matches) === 1) {
                $result .= $matches[1];
                $changed = true;
                continue;
            }

            $result .= $segment;
        }

        if ($changed && $result !== $contents) {
            $this->files->put($path, $result);

            return true;
        }

        return false;
    }

    /**
     * Update the PHP FPM configuration to use the current user.
     */
    private function installConfiguration(string $version): void
    {
        $contents = $this->files->get(VALET_ROOT_PATH . '/cli/stubs/fpm.conf');
        $contents = strArrayReplace([
            'VALET_USER'            => user(),
            'VALET_GROUP'           => group(),
            'VALET_FPM_SOCKET_FILE' => $this->fpmSocketFile($version),
        ], $contents);

        $this->files->putAsUser($this->fpmConfigPath($version) . '/' . self::FPM_CONFIG_FILE_NAME, $contents);
    }

    /**
     * Get a list including the global PHP version and all PHP versions currently serving "isolated sites" (sites with
     * custom Nginx configs pointing them to a specific PHP version).
     * @return array<int, string>
     */
    private function utilizedPhpVersions(): array
    {
        /** @var array<int, string> $fpmSockFiles */
        $fpmSockFiles = collect(self::ISOLATION_SUPPORTED_PHP_VERSIONS)->map(function ($version) {
            return $this->socketFileName($this->normalizePhpVersion($version));
        })->unique();

        $versions = $this->nginx->configuredSites()->map(function ($file) use ($fpmSockFiles) {
            $content = $this->files->get(VALET_HOME_PATH . '/Nginx/' . $file);

            // Get the normalized PHP version for this config file, if it's defined
            foreach ($fpmSockFiles as $sock) {
                if (strpos($content, $sock) !== false) {
                    // Extract the PHP version number from a custom .sock path and normalize it, e.g. "7.4"
                    return $this->normalizePhpVersion(str_replace(['valet', '.sock'], '', $sock));
                }
            }
        })->filter()->unique()->values()->toArray();

        // Adding Default version in utilized versions list.
        if (!in_array($currentVersion = $this->getCurrentVersion(), $versions)) {
            $versions[] = $currentVersion;
        }

        /** @var array<int, string> $versions */
        return $versions;
    }

    /**
     * Get the path to the FPM configuration file for the current PHP version.
     * @throws \DomainException
     */
    private function fpmConfigPath(string $version = null): string
    {
        $version = $version ?: $this->getCurrentVersion();
        $versionWithoutDot = preg_replace('~[^\d]~', '', $version);

        /** @var string $confDir */
        return collect([
            '/etc/php/' . $version . '/fpm/pool.d', // Ubuntu
            '/etc/php' . $version . '/fpm/pool.d', // Ubuntu
            '/etc/php' . $version . '/php-fpm.d', // Manjaro
            '/etc/php' . $versionWithoutDot . '/php-fpm.d', // ArchLinux
            '/etc/php7/fpm/php-fpm.d', // openSUSE PHP7
            '/etc/php8/fpm/php-fpm.d', // openSUSE PHP8
            '/etc/php8/fpm/php-fpm.d', // openSUSE PHP8
            '/etc/php8/fpm/php-fpm.d', // openSUSE PHP8
            '/etc/php-fpm.d', // Fedora
            '/etc/php/php-fpm.d', // Arch
        ])->first(function ($path) {
            return $this->files->isDir($path);
        }, function () {
            throw new \DomainException('Unable to determine PHP-FPM configuration folder.');
        });
    }

    /**
     * Validate PHP version for isolation process.
     */
    private function validateIsolationVersion(string $version): void
    {
        if (!in_array($version, self::ISOLATION_SUPPORTED_PHP_VERSIONS)) {
            throw new \DomainException(
                \sprintf(
                    "Invalid version [%s] used. Supported versions are: %s",
                    $version,
                    implode(', ', self::ISOLATION_SUPPORTED_PHP_VERSIONS)
                )
            );
        }
    }

    /**
     * Get installed PHP version.
     */
    private function getDefaultVersion(): string
    {
        return $this->normalizePhpVersion(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
    }
}
