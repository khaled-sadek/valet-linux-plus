<?php

namespace Valet;

use Illuminate\Support\Collection;
use Valet\Facades\PhpFpm as PhpFpmFacade;
use Valet\Traits\Paths;

class Site
{
    use Paths;

    public Configuration $config;
    public CommandLine $cli;
    public Filesystem $files;

    /**
     * Create a new Site instance.
     */
    public function __construct(Configuration $config, CommandLine $cli, Filesystem $files)
    {
        $this->config = $config;
        $this->cli = $cli;
        $this->files = $files;
    }

    /**
     * Remove all broken symbolic links.
     */
    public function pruneLinks(): void
    {
        $this->files->ensureDirExists($this->sitesPath(), user());

        $this->files->removeBrokenLinksAt($this->sitesPath());
    }

    /**
     * Get the site URL from a directory if it's a valid Valet site.
     * @throws \DomainException
     */
    public function getSiteUrl(string $directory): string
    {
        $tld = $this->config->get('domain');

        $servedSites = $this->servedSites();

        if ($directory == '.' || $directory == './') { // Allow user to use dot as current directory site `--site=.`
            $directory = $this->siteNameForCurrentDirectory($servedSites) ?? basename((string) getcwd());
        } elseif (str_ends_with($directory, '.' . $tld)) {
            $directory = substr($directory, 0, -strlen('.' . $tld)); // Remove .tld from site name if it was provided
        }

        $resolvedDirectory = $this->resolveSiteKey($servedSites, $directory);
        if ($resolvedDirectory === null) {
            throw new \DomainException("The [{$directory}] site could not be found in Valet's site list.");
        }

        return $resolvedDirectory . '.' . $tld;
    }

    /**
     * Get PHP version from .valetphprc for a site.
     */
    public function phpRcVersion(string $site): ?string
    {
        $servedSites = $this->servedSites();
        $resolvedSite = $this->resolveSiteKey($servedSites, $site);
        if ($resolvedSite !== null) {
            $sitePath = $servedSites->get($resolvedSite);
            $path = $sitePath . '/.valetphprc';

            if ($this->files->exists($path)) {
                return PhpFpmFacade::normalizePhpVersion(trim($this->files->get($path)));
            }
        }
        return null;
    }

    /**
     * Resolve a site key from served sites, falling back to matching the current working directory
     * when the requested site matches the directory basename.
     *
     * @param Collection<int|string, string> $servedSites
     */
    private function resolveSiteKey(Collection $servedSites, string $site): ?string
    {
        if ($servedSites->has($site)) {
            return $site;
        }

        if ($site === '.' || $site === './') {
            return $this->siteNameForCurrentDirectory($servedSites);
        }

        $cwd = (string) getcwd();
        if ($cwd !== '' && $site === basename($cwd)) {
            return $this->siteNameForCurrentDirectory($servedSites);
        }

        return null;
    }

    /**
     * Find the served site that contains the current working directory.
     *
     * @param Collection<int|string, string> $servedSites
     */
    private function siteNameForCurrentDirectory(Collection $servedSites): ?string
    {
        $cwd = (string) getcwd();
        $realCwd = realpath($cwd);
        $candidates = array_values(array_unique(array_filter([
            $realCwd !== false ? $realCwd : null,
            $cwd,
        ])));

        $match = null;
        $matchLength = -1;

        foreach ($candidates as $path) {
            $path = rtrim($path, '/');

            foreach ($servedSites as $name => $sitePath) {
                $sitePath = rtrim((string) $sitePath, '/');

                if ($sitePath === '' || ($path !== $sitePath && !str_starts_with($path, $sitePath . '/'))) {
                    continue;
                }

                if (strlen($sitePath) > $matchLength) {
                    $match = (string) $name;
                    $matchLength = strlen($sitePath);
                }
            }
        }

        return $match;
    }

    /**
     * List of all sites served by valet
     * @return Collection<int|string, string>
     */
    private function servedSites(): Collection
    {
        $parkedSites = [];

        /** @var array<int, string> $parkedPaths */
        $parkedPaths = $this->config->get('paths', []);
        foreach ($parkedPaths as $path) {
            if ($path === $this->sitesPath()) {
                continue;
            }

            $sites = $this->files->scandir($path);
            foreach ($sites as $site) {
                if ($this->files->isDir($path . '/' . $site)) {
                    $parkedSites[$site] = $path . '/' . $site;
                }
            }
        }

        // Get sites from links
        $linkedSites = $this->files->scandir($this->sitesPath());
        foreach ($linkedSites as $linkedSite) {
            $parkedSites[$linkedSite] = $this->files->realpath($this->sitesPath($linkedSite));
        }

        return collect($parkedSites);
    }
}
