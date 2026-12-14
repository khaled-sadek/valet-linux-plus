<?php

namespace Valet\PackageManagers;

use ConsoleComponents\Writer;
use DomainException;
use Valet\CommandLine;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;

class Pacman implements PackageManager
{
    /**
     * @var CommandLine
     */
    public $cli;
    /**
     * @var ServiceManager
     */
    public $serviceManager;
    private ?string $aurCacheRoot;
    private const PACKAGES = [
        'redis' => 'redis',
        'mysql' => 'mysql',
        'mariadb' => 'mariadb',
    ];

    /**
     * Create a new Apt instance.
     */
    public function __construct(CommandLine $cli, ServiceManager $serviceManager, ?string $aurCacheRoot = null)
    {
        $this->cli = $cli;
        $this->serviceManager = $serviceManager;
        $this->aurCacheRoot = $aurCacheRoot;
    }

    /**
     * Get array of installed packages.
     */
    public function packages(string $package): array
    {
        $query = "pacman -Qqs {$package}";

        return explode(PHP_EOL, $this->cli->run($query));
    }

    /**
     * Determine if the given package is installed.
     */
    public function installed(string $package): bool
    {
        return in_array($package, $this->packages($package));
    }

    /**
     * Ensure that the given package is installed.
     */
    public function ensureInstalled(string $package): void
    {
        $targets = preg_split('/\s+/', trim($package), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($targets) <= 1) {
            if (!$this->installed($package)) {
                $this->installOrFail($package);
            }

            return;
        }

        $missing = array_values(array_filter($targets, function (string $target): bool {
            return !$this->installed($target);
        }));

        if ($missing !== []) {
            $this->installOrFail(implode(' ', $missing));
        }
    }

    /**
     * Install the given package and throw an exception on failure.
     */
    public function installOrFail(string $package): void
    {
        Writer::twoColumnDetail($package, 'Installing');

        $targets = preg_split('/\s+/', trim($package), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $packageArguments = implode(' ', array_map('escapeshellarg', $targets));

        if ($this->isVersionedPhpPackage($package)) {
            $cachedPackages = ($this->aurCacheRoot !== null || !\Valet\testing())
                ? $this->cachedPackageFiles($targets)
                : null;

            if ($cachedPackages !== null) {
                $this->installCachedPackages($package, $cachedPackages);

                return;
            }

            $helper = $this->findAurHelper($package);

            if ($this->aurCacheRoot !== null || !\Valet\testing()) {
                $builtPackages = $this->buildVersionedPhpPackages($helper, $targets, $package);
                if ($builtPackages !== null) {
                    $this->installCachedPackages($package, $builtPackages);

                    return;
                }
            }

            $this->cli->runAsUser(
                escapeshellarg($helper).' -S --noconfirm --needed --norebuild --mflags "--nocheck -C" '.$packageArguments,
                $this->aurErrorHandler($package),
                false
            );

            return;
        }

        $this->cli->run(
            'pacman --noconfirm --needed -S '.$packageArguments,
            function ($exitCode, $errorOutput) use ($package) {
                Writer::error(\sprintf('%s: %s', $exitCode, $errorOutput));

                throw new DomainException('Pacman was unable to install ['.$package.'].');
            }
        );
    }

    /**
     * Configure package manager on valet install.
     */
    public function setup(): void
    {
        // Nothing to do
    }

    /**
     * Determine if package manager is available on the system.
     */
    public function isAvailable(): bool
    {
        try {
            $output = $this->cli->run('which pacman', function () {
                throw new DomainException('Pacman not available');
            });

            return $output != '';
        } catch (DomainException $e) {
            return false;
        }
    }

    /**
     * Determine php fpm package name.
     */
    public function getPhpFpmName(string $version): string
    {
        $version = preg_replace('~[^\d]~', '', $version);

        return 'php'.$version.'-fpm';
    }

    /**
     * Determine php cli executable path.
     */
    public function getPhpCliPath(string $version): string
    {
        $version = preg_replace('~[^\d]~', '', $version);

        return '/usr/bin/php'.$version;
    }

    /**
     * Get the `ca-certificates` directory
     */
    public function getCaCertificatesPath(): string
    {
        return '/usr/share/ca-certificates';
    }

    /**
     * Determine php extension pattern.
     */
    public function getPhpExtensionPrefix(string $version): string
    {
        $version = preg_replace('~[^\d]~', '', $version);
        $pattern = 'php{VERSION_WITHOUT_DOT}-';
        return str_replace('{VERSION_WITHOUT_DOT}', $version, $pattern);
    }

    /**
     * Restart dnsmasq in Ubuntu.
     */
    public function restartNetworkManager(): void
    {
        $this->serviceManager->restart('NetworkManager');
    }

    /**
     * Get package name by service.
     */
    public function packageName(string $name): string
    {
        if (isset(self::PACKAGES[$name])) {
            return self::PACKAGES[$name];
        }
        throw new \InvalidArgumentException(\sprintf('Package not found by %s', $name));
    }

    /**
     * Resolve pre-built package files from the AUR helper cache.
     *
     * @param array<int, string> $targets
     * @return array<int, string>|null
     */
    private function cachedPackageFiles(array $targets): ?array
    {
        if ($targets === []) {
            return null;
        }

        $cacheRoots = $this->yayCacheRoots();
        $files = [];
        $basePackagesChecked = [];

        foreach ($targets as $target) {
            if (!preg_match('/^php(\d{2,3})-/', $target, $matches)) {
                return null;
            }

            // Standalone AUR extension packages (e.g. php85-imagick) cache in their own directory
            // and do not belong to the php85 split-package cache directory.
            $standaloneArchive = $this->findStandaloneCachedArchive($cacheRoots, $target);
            if ($standaloneArchive !== null) {
                $files[] = $standaloneArchive;

                continue;
            }

            $baseName = 'php'.$matches[1];
            $cacheDir = $this->findVersionedPhpCacheDir($cacheRoots, $baseName);
            if ($cacheDir === null) {
                return null;
            }

            if (!isset($basePackagesChecked[$baseName])) {
                $basePackagesChecked[$baseName] = true;
                $baseArchive = $this->findNewestCachedArchive($cacheDir, $baseName);
                if ($baseArchive !== null) {
                    $files[] = $baseArchive;
                }
            }

            $targetArchive = $this->findNewestCachedArchive($cacheDir, $target);
            if ($targetArchive === null) {
                return null;
            }

            $files[] = $targetArchive;
        }

        return array_values(array_unique($files));
    }

    /**
     * @return array<int, string>
     */
    private function yayCacheRoots(): array
    {
        if ($this->aurCacheRoot !== null) {
            return [$this->aurCacheRoot];
        }

        $roots = [];
        $user = \Valet\user();
        if (function_exists('posix_getpwnam')) {
            $userInfo = posix_getpwnam($user);
            if (is_array($userInfo) && isset($userInfo['dir']) && is_string($userInfo['dir']) && $userInfo['dir'] !== '') {
                $roots[] = rtrim($userInfo['dir'], '/').'/.cache/yay';
            }
        }

        // Ignore root's HOME when running under sudo without HOME preservation so rootless builds never target /root.
        $home = getenv('HOME');
        if (is_string($home) && $home !== '' && ($user === 'root' || rtrim($home, '/') !== '/root')) {
            $roots[] = rtrim($home, '/').'/.cache/yay';
        }

        $roots[] = '/home/'.$user.'/.cache/yay';

        return array_values(array_unique($roots));
    }

    /**
     * Install local pre-built package archives as root via pacman -U.
     *
     * @param array<int, string> $files
     */
    private function installCachedPackages(string $package, array $files): void
    {
        $this->cli->run(
            'pacman --noconfirm --needed -U '.implode(' ', array_map('escapeshellarg', $files)),
            function ($exitCode, $errorOutput) use ($package) {
                Writer::error(\sprintf('%s: %s', $exitCode, $errorOutput));

                throw new DomainException('Pacman was unable to install ['.$package.'].');
            }
        );
    }

    /**
     * Locate an installed AUR helper binary path.
     */
    private function findAurHelper(string $package): string
    {
        $helper = trim($this->cli->runAsUser("sh -c 'command -v yay || command -v paru'"));

        if ($helper === '' || strpos($helper, '/') !== 0) {
            throw new DomainException(
                'An AUR helper (yay or paru) is required to install ['.$package.'].'
            );
        }

        return $helper;
    }

    /**
     * Fetch PKGBUILDs, install repo build dependencies as root, and build archives rootlessly.
     *
     * @param array<int, string> $targets
     * @return array<int, string>|null
     */
    private function buildVersionedPhpPackages(string $helper, array $targets, string $package): ?array
    {
        if ($targets === []) {
            return null;
        }

        $cacheRoots = $this->yayCacheRoots();
        $cacheRoot = $cacheRoots[0];
        $builtPkgDirs = [];

        foreach ($targets as $target) {
            if ($this->findTargetCachedArchive($cacheRoots, $target) !== null) {
                continue;
            }

            if ($this->isSplitPkgDirBuilt($cacheRoot, $target, $builtPkgDirs)) {
                continue;
            }

            $this->fetchAurPkgbuild($helper, $cacheRoot, $target, $package);

            $pkgDir = $this->resolvePkgBuildDir($cacheRoot, $target);
            if (isset($builtPkgDirs[$pkgDir])) {
                continue;
            }

            $builtPkgDirs[$pkgDir] = true;
            $this->installMissingBuildDependencies($pkgDir, $package);
            $this->buildPkgDirWithMakepkg($pkgDir, $package);
        }

        return $this->cachedPackageFiles($targets);
    }

    /**
     * Download or refresh an AUR PKGBUILD directory as the non-root user.
     */
    private function fetchAurPkgbuild(string $helper, string $cacheRoot, string $target, string $package): void
    {
        $this->runAurGetPkgbuild($helper, $cacheRoot, $target, $package);

        $cacheRoot = rtrim($cacheRoot, '/');
        if (is_file($cacheRoot.'/'.$target.'/PKGBUILD')) {
            return;
        }

        if (!preg_match('/^php(\d{2,3})-/', $target, $matches)) {
            return;
        }

        // Split AUR subpackages (e.g. php86-fpm) can leave a .git-only dir without a PKGBUILD;
        // fetch the split base package phpXX so makepkg runs in the real PKGBUILD directory.
        $baseName = 'php'.$matches[1];
        if (!is_file($cacheRoot.'/'.$baseName.'/PKGBUILD')) {
            $this->runAurGetPkgbuild($helper, $cacheRoot, $baseName, $package);
        }
    }

    /**
     * Run the AUR helper -G --force command for a single AUR package name.
     */
    private function runAurGetPkgbuild(string $helper, string $cacheRoot, string $aurTarget, string $package): void
    {
        // Wrap compound commands in sh -c so sudo -u wraps cd and the AUR helper, not only mkdir.
        $shellCommand = 'mkdir -p '.escapeshellarg($cacheRoot)
            .' && cd '.escapeshellarg($cacheRoot)
            .' && '.escapeshellarg($helper).' -G --force '.escapeshellarg($aurTarget);

        $this->cli->runAsUser(
            'sh -c '.escapeshellarg($shellCommand),
            $this->aurErrorHandler($package),
            false
        );
    }

    /**
     * Build the shared error handler for AUR helper and makepkg commands.
     */
    private function aurErrorHandler(string $package): callable
    {
        return function ($exitCode, $errorOutput) use ($package): void {
            Writer::error(\sprintf('%s: %s', $exitCode, $errorOutput));

            throw new DomainException('AUR helper was unable to install ['.$package.'].');
        };
    }

    /**
     * Resolve whether a target already has a pre-built archive in standalone or split cache.
     *
     * @param array<int, string> $cacheRoots
     */
    private function findTargetCachedArchive(array $cacheRoots, string $target): ?string
    {
        $standalone = $this->findStandaloneCachedArchive($cacheRoots, $target);
        if ($standalone !== null) {
            return $standalone;
        }

        if (!preg_match('/^php(\d{2,3})-/', $target, $matches)) {
            return null;
        }

        $baseDir = $this->findVersionedPhpCacheDir($cacheRoots, 'php'.$matches[1]);
        if ($baseDir === null) {
            return null;
        }

        return $this->findNewestCachedArchive($baseDir, $target);
    }

    /**
     * Determine whether a split PHP PKGBUILD directory was already built for this target.
     *
     * @param array<string, bool> $builtPkgDirs
     */
    private function isSplitPkgDirBuilt(string $cacheRoot, string $target, array $builtPkgDirs): bool
    {
        $cacheRoot = rtrim($cacheRoot, '/');
        if (is_file($cacheRoot.'/'.$target.'/PKGBUILD')) {
            return false;
        }

        if (!preg_match('/^php(\d{2,3})-/', $target, $matches)) {
            return false;
        }

        $baseDir = $cacheRoot.'/php'.$matches[1];

        return isset($builtPkgDirs[$baseDir]) && $this->splitDirOwnsTarget($baseDir, $target);
    }

    /**
     * Resolve the PKGBUILD directory created by fetching the target package.
     */
    private function resolvePkgBuildDir(string $cacheRoot, string $target): string
    {
        $cacheRoot = rtrim($cacheRoot, '/');
        $standaloneDir = $cacheRoot.'/'.$target;
        if (is_file($standaloneDir.'/PKGBUILD')) {
            return $standaloneDir;
        }

        if (preg_match('/^php(\d{2,3})-/', $target, $matches)) {
            $baseDir = $cacheRoot.'/php'.$matches[1];
            if (is_file($baseDir.'/PKGBUILD') && $this->splitDirOwnsTarget($baseDir, $target)) {
                return $baseDir;
            }
        }

        return $standaloneDir;
    }

    /**
     * Verify whether a split phpXX directory corresponds to the requested target package.
     */
    private function splitDirOwnsTarget(string $baseDir, string $target): bool
    {
        if (!is_file($baseDir.'/PKGBUILD')) {
            return false;
        }

        $srcinfo = $this->readSrcinfo($baseDir);
        if ($srcinfo === null) {
            return true;
        }

        return in_array($target, $this->parseSrcinfoPkgnames($srcinfo), true);
    }

    /**
     * Read non-empty .SRCINFO contents from a PKGBUILD directory when available.
     */
    private function readSrcinfo(string $pkgDir): ?string
    {
        $srcinfoPath = $pkgDir.'/.SRCINFO';
        if (!is_file($srcinfoPath)) {
            return null;
        }

        $srcinfo = file_get_contents($srcinfoPath);

        return (is_string($srcinfo) && $srcinfo !== '') ? $srcinfo : null;
    }

    /**
     * Install missing repo build/runtime dependencies from .SRCINFO as root before makepkg.
     */
    private function installMissingBuildDependencies(string $pkgDir, string $package): void
    {
        $srcinfo = $this->readSrcinfo($pkgDir);
        if ($srcinfo === null) {
            return;
        }

        $dependencies = $this->parseSrcinfoDependencies($srcinfo);
        if ($dependencies === []) {
            return;
        }

        // pacman -T exits non-zero when dependencies are missing while printing them to stdout.
        $missingOutput = $this->cli->run(
            'pacman -T '.implode(' ', array_map('escapeshellarg', $dependencies)),
            static function (): void {
            }
        );

        $missingPackages = $this->normalizeMissingDependencies($missingOutput);
        if ($missingPackages === []) {
            return;
        }

        $this->cli->run(
            'pacman --noconfirm --needed --asdeps -S '.implode(' ', array_map('escapeshellarg', $missingPackages)),
            function ($exitCode, $errorOutput) use ($package) {
                Writer::error(\sprintf('%s: %s', $exitCode, $errorOutput));

                throw new DomainException('Pacman was unable to install build dependencies for ['.$package.'].');
            }
        );
    }

    /**
     * Extract pkgname entries declared in a .SRCINFO file.
     *
     * @return array<int, string>
     */
    private function parseSrcinfoPkgnames(string $srcinfo): array
    {
        $pkgnames = [];
        foreach (preg_split('/\R/', $srcinfo) ?: [] as $line) {
            if (preg_match('/^\s*pkgname\s*=\s*(.+)$/', $line, $matches)) {
                $pkgnames[] = trim($matches[1]);
            }
        }

        return array_values(array_unique($pkgnames));
    }

    /**
     * Extract depends and makedepends from .SRCINFO while skipping sibling subpackages.
     *
     * @return array<int, string>
     */
    private function parseSrcinfoDependencies(string $srcinfo): array
    {
        $pkgnames = $this->parseSrcinfoPkgnames($srcinfo);
        $arch = preg_quote(php_uname('m'), '/');
        $pattern = '/^\s*(?:depends|makedepends)(?:_'.$arch.')?\s*=\s*(.+)$/';
        $dependencies = [];

        foreach (preg_split('/\R/', $srcinfo) ?: [] as $line) {
            if (!preg_match($pattern, $line, $matches)) {
                continue;
            }

            $dependency = trim($matches[1]);
            if ($dependency !== '' && !in_array($this->stripVersionConstraint($dependency), $pkgnames, true)) {
                $dependencies[] = $dependency;
            }
        }

        return array_values(array_unique($dependencies));
    }

    /**
     * Strip version constraints from pacman -T missing dependency output lines.
     *
     * @return array<int, string>
     */
    private function normalizeMissingDependencies(string $missingOutput): array
    {
        $packages = [];
        foreach (preg_split('/\R/', $missingOutput) ?: [] as $line) {
            $stripped = $this->stripVersionConstraint($line);
            if ($stripped !== '') {
                $packages[] = $stripped;
            }
        }

        return array_values(array_unique($packages));
    }

    /**
     * Remove pacman version constraint operators from a dependency specification.
     */
    private function stripVersionConstraint(string $dependency): string
    {
        return preg_replace('/[<>=].*$/', '', trim($dependency)) ?? trim($dependency);
    }

    /**
     * Build a package archive as the non-root user without triggering sudo inside makepkg.
     */
    private function buildPkgDirWithMakepkg(string $pkgDir, string $package): void
    {
        $shellCommand = 'chmod -R u+rwX '
            .escapeshellarg($pkgDir.'/pkg').' '
            .escapeshellarg($pkgDir.'/src')
            .' 2>/dev/null || true; cd '
            .escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f';

        $this->cli->runAsUser(
            'sh -c '.escapeshellarg($shellCommand),
            $this->aurErrorHandler($package),
            false
        );
    }

    /**
     * Resolve a cached archive from a standalone AUR package directory.
     *
     * @param array<int, string> $cacheRoots
     */
    private function findStandaloneCachedArchive(array $cacheRoots, string $target): ?string
    {
        $standaloneCacheDir = $this->findVersionedPhpCacheDir($cacheRoots, $target);
        if ($standaloneCacheDir === null) {
            return null;
        }

        return $this->findNewestCachedArchive($standaloneCacheDir, $target);
    }

    /**
     * @param array<int, string> $cacheRoots
     */
    private function findVersionedPhpCacheDir(array $cacheRoots, string $baseName): ?string
    {
        foreach ($cacheRoots as $root) {
            $candidate = rtrim($root, '/').'/'.$baseName;
            if (is_dir($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function findNewestCachedArchive(string $directory, string $packageName): ?string
    {
        $candidates = glob($directory.'/'.$packageName.'-[0-9]*.pkg.tar.zst') ?: [];
        $pattern = '/^'.preg_quote($packageName, '/').'-(\d[^\/]*)-[^-]+\.pkg\.tar\.zst$/';

        $matched = [];
        foreach ($candidates as $file) {
            $filename = basename($file);
            if (str_contains($filename, '-debug-') || !is_file($file)) {
                continue;
            }

            if (preg_match($pattern, $filename, $versionMatches) === 1) {
                $matched[] = [
                    'path'    => $file,
                    'version' => $versionMatches[1],
                ];
            }
        }

        if ($matched === []) {
            return null;
        }

        usort(
            $matched,
            static fn (array $a, array $b): int => version_compare($b['version'], $a['version'])
        );

        return $matched[0]['path'];
    }

    private function isVersionedPhpPackage(string $package): bool
    {
        $targets = preg_split('/\s+/', trim($package), -1, PREG_SPLIT_NO_EMPTY);

        if (!$targets) {
            return false;
        }

        foreach ($targets as $target) {
            if (!preg_match('/^php\d{2,3}-/', $target)) {
                return false;
            }
        }

        return true;
    }
}
