<?php

namespace Valet\Tests\Unit;

use Closure;
use ConsoleComponents\Writer;
use DomainException;
use Mockery;
use Valet\CommandLine;
use Valet\Contracts\ServiceManager;
use Valet\PackageManagers\Pacman;
use Valet\Tests\TestCase;

class PacmanTest extends TestCase
{
    /**
     * @test
     */
    public function itUsesVersionedAURPackageNamesForPhp(): void
    {
        $pacman = new Pacman(
            Mockery::mock(CommandLine::class),
            Mockery::mock(ServiceManager::class)
        );

        $this->assertSame('php84-fpm', $pacman->getPhpFpmName('8.4'));
        $this->assertSame('php85-fpm', $pacman->getPhpFpmName('8.5'));
        $this->assertSame('/usr/bin/php84', $pacman->getPhpCliPath('8.4'));
        $this->assertSame('/usr/bin/php85', $pacman->getPhpCliPath('8.5'));
        $this->assertSame('php84-', $pacman->getPhpExtensionPrefix('8.4'));
    }

    /**
     * @test
     */
    public function itInstallsVersionedPhpPackagesWithAnAurHelperAsTheUser(): void
    {
        Writer::fake();

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class));

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with(
                "'/usr/bin/yay' -S --noconfirm --needed --norebuild --mflags \"--nocheck -C\" 'php84-fpm' 'php84-cli'",
                Mockery::type(Closure::class),
                false
            )
            ->andReturn('');
        $cli->shouldNotReceive('run');

        $pacman->installOrFail('php84-fpm php84-cli');
    }

    /**
     * @test
     */
    public function itReportsWhenNoAurHelperIsAvailableForVersionedPhpPackages(): void
    {
        Writer::fake();

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class));

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('');
        $cli->shouldNotReceive('run');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An AUR helper (yay or paru) is required');

        $pacman->installOrFail('php84-fpm');
    }

    /**
     * @test
     */
    public function itReportsWhenAurHelperLookupReturnsNonPathOutput(): void
    {
        Writer::fake();

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class));

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('sudo: command: command not found');
        $cli->shouldNotReceive('run');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An AUR helper (yay or paru) is required');

        $pacman->installOrFail('php84-fpm');
    }

    /**
     * @test
     */
    public function itInstallsCachedPrebuiltPackagesWithPacmanUWithoutAnAurHelper(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        @mkdir($root.'/php85', 0777, true);
        touch($root.'/php85/php85-8.5.12-1-x86_64.pkg.tar.zst');
        touch($root.'/php85/php85-debug-8.5.12-1-x86_64.pkg.tar.zst');
        touch($root.'/php85/php85-xmlreader-8.5.12-1-x86_64.pkg.tar.zst');
        foreach (['php85-fpm', 'php85-cli', 'php85-xml'] as $name) {
            touch($root.'/php85/'.$name.'-8.5.2-1-x86_64.pkg.tar.zst');
            touch($root.'/php85/'.$name.'-8.5.12-1-x86_64.pkg.tar.zst');
            touch($root.'/php85/'.$name.'-debug-8.5.99-1-x86_64.pkg.tar.zst');
        }

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '"
                .$root."/php85/php85-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-fpm-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-cli-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-xml-8.5.12-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');
        $cli->shouldNotReceive('runAsUser');

        try {
            $pacman->installOrFail('php85-fpm php85-cli php85-xml');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itBuildsMissingSplitPackagesRootlesslyAndInstallsWithPacmanU(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        mkdir($root.'/php85', 0777, true);
        touch($root.'/php85/PKGBUILD');
        touch($root.'/php85/php85-fpm-8.5.2-1-x86_64.pkg.tar.zst');
        touch($root.'/php85/php85-cli-debug-8.5.2-1-x86_64.pkg.tar.zst');

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php85-cli'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($root.'/php85/pkg').' '.escapeshellarg($root.'/php85/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($root.'/php85')
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturn('');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($root): string {
                touch($root.'/php85/php85-8.5.12-1-x86_64.pkg.tar.zst');
                touch($root.'/php85/php85-fpm-8.5.12-1-x86_64.pkg.tar.zst');
                touch($root.'/php85/php85-cli-8.5.12-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '"
                .$root."/php85/php85-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-fpm-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-cli-8.5.12-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php85-fpm php85-cli');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itThrowsWhenInstallingCachedPrebuiltPackagesWithPacmanUFails(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        mkdir($root.'/php85', 0777, true);
        touch($root.'/php85/php85-8.5.12-1-x86_64.pkg.tar.zst');
        touch($root.'/php85/php85-cli-8.5.12-1-x86_64.pkg.tar.zst');

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '"
                .$root."/php85/php85-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$root."/php85/php85-cli-8.5.12-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturnUsing(function (string $command, callable $onError): string {
                $onError(1, 'missing dependency');

                return '';
            });
        $cli->shouldNotReceive('runAsUser');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Pacman was unable to install [php85-cli].');

        try {
            $pacman->installOrFail('php85-cli');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itInstallsStandaloneCachedExtensionPackagesWithPacmanU(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        mkdir($root.'/php85-imagick', 0777, true);
        touch($root.'/php85-imagick/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst');
        touch($root.'/php85-imagick/php85-imagick-debug-3.8.1-1-x86_64.pkg.tar.zst');

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '".$root."/php85-imagick/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');
        $cli->shouldNotReceive('runAsUser');

        try {
            $pacman->installOrFail('php85-imagick');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itBuildsStandaloneExtensionRootlesslyWhenCacheDirHasNoArchive(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        mkdir($root.'/php85-imagick/src', 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $pkgDir = $root.'/php85-imagick';
        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php85-imagick'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/PKGBUILD');

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '".$pkgDir."/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php85-imagick');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itInstallsMissingSrcinfoBuildDependenciesAsRootBeforeMakepkg(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $pkgDir = $root.'/php85-imagick';
        mkdir($root, 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php85-imagick'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                mkdir($pkgDir, 0777, true);
                touch($pkgDir.'/PKGBUILD');
                file_put_contents($pkgDir.'/.SRCINFO', implode(PHP_EOL, [
                    'pkgbase = php85-imagick',
                    "\tcheckdepends = ttf-dejavu",
                    "\tmakedepends = php85",
                    "\tmakedepends = librsvg",
                    "\tdepends = imagemagick",
                    "\tdepends = ttf-font>=2.0",
                    'pkgname = php85-imagick',
                ]));

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with("pacman -T 'php85' 'librsvg' 'imagemagick' 'ttf-font>=2.0'", Mockery::type(Closure::class))
            ->andReturn("librsvg>=2.50\nimagemagick\n");
        $cli->shouldReceive('run')
            ->once()
            ->with("pacman --noconfirm --needed --asdeps -S 'librsvg' 'imagemagick'", Mockery::type(Closure::class))
            ->andReturn('');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '".$pkgDir."/php85-imagick-3.8.1-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php85-imagick');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itDeduplicatesSplitPackageBuildsAndSkipsSiblingSubpackagesInSrcinfo(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $pkgDir = $root.'/php85';
        mkdir($root, 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php85-fpm'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                mkdir($pkgDir, 0777, true);
                touch($pkgDir.'/PKGBUILD');
                file_put_contents($pkgDir.'/.SRCINFO', implode(PHP_EOL, [
                    'pkgbase = php85',
                    "\tmakedepends = libxml2",
                    'pkgname = php85',
                    'pkgname = php85-fpm',
                    "\tdepends = php85=8.5.12",
                    'pkgname = php85-cli',
                    "\tdepends = php85=8.5.12",
                ]));

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with("pacman -T 'libxml2'", Mockery::type(Closure::class))
            ->andReturn('');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php85-8.5.12-1-x86_64.pkg.tar.zst');
                touch($pkgDir.'/php85-fpm-8.5.12-1-x86_64.pkg.tar.zst');
                touch($pkgDir.'/php85-cli-8.5.12-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '"
                .$pkgDir."/php85-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$pkgDir."/php85-fpm-8.5.12-1-x86_64.pkg.tar.zst' '"
                .$pkgDir."/php85-cli-8.5.12-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php85-fpm php85-cli');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itFallsBackToQuietAurHelperWhenRootlessBuildProducesNoArchive(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $pkgDir = $root.'/php85-imagick';
        mkdir($pkgDir, 0777, true);
        touch($pkgDir.'/PKGBUILD');

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php85-imagick'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/PKGBUILD');

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturn('');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with(
                "'/usr/bin/yay' -S --noconfirm --needed --norebuild --mflags \"--nocheck -C\" 'php85-imagick'",
                Mockery::type(Closure::class),
                false
            )
            ->andReturn('');
        $cli->shouldNotReceive('run');

        try {
            $pacman->installOrFail('php85-imagick');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itFallsBackToFetchingSplitBasePackageWhenSubpackageFetchLeavesGitOnlyDirectory(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $subpkgDir = $root.'/php86-fpm';
        $pkgDir = $root.'/php86';
        mkdir($root, 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchSubpkgCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86-fpm'"
        );
        $fetchBaseCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchSubpkgCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($subpkgDir): string {
                mkdir($subpkgDir.'/.git', 0777, true);

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchBaseCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                mkdir($pkgDir, 0777, true);
                touch($pkgDir.'/PKGBUILD');
                file_put_contents($pkgDir.'/.SRCINFO', implode(PHP_EOL, [
                    'pkgbase = php86',
                    'pkgname = php86',
                    'pkgname = php86-fpm',
                    'pkgname = php86-cli',
                ]));

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php86-8.6.0-1-x86_64.pkg.tar.zst');
                touch($pkgDir.'/php86-fpm-8.6.0-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '"
                .$pkgDir."/php86-8.6.0-1-x86_64.pkg.tar.zst' '"
                .$pkgDir."/php86-fpm-8.6.0-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php86-fpm');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itUsesStandalonePkgbuildWithoutFetchingBasePackageForStandaloneExtensions(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $pkgDir = $root.'/php86-xdebug';
        mkdir($root, 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86-xdebug'"
        );
        $fetchBaseCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                mkdir($pkgDir, 0777, true);
                touch($pkgDir.'/PKGBUILD');

                return '';
            });
        $cli->shouldNotReceive('runAsUser')
            ->with($fetchBaseCmd, Mockery::type(Closure::class), false);
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php86-xdebug-3.5.0-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('run')
            ->once()
            ->with(
                "pacman --noconfirm --needed -U '".$pkgDir."/php86-xdebug-3.5.0-1-x86_64.pkg.tar.zst'",
                Mockery::type(Closure::class)
            )
            ->andReturn('');

        try {
            $pacman->installOrFail('php86-xdebug');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /**
     * @test
     */
    public function itSkipsRebuildingSplitBasePackageWhenSiblingSubpackageHasGitOnlyDirectory(): void
    {
        Writer::fake();

        $root = sys_get_temp_dir().'/valet-aur-cache-'.uniqid();
        $pkgDir = $root.'/php86';
        mkdir($root.'/php86-cli/.git', 0777, true);

        $cli = Mockery::mock(CommandLine::class);
        $pacman = new Pacman($cli, Mockery::mock(ServiceManager::class), $root);

        $fetchFpmCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86-fpm'"
        );
        $fetchBaseCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86'"
        );
        $fetchCliCmd = 'sh -c '.escapeshellarg(
            'mkdir -p '.escapeshellarg($root)
            .' && cd '.escapeshellarg($root)
            ." && '/usr/bin/yay' -G --force 'php86-cli'"
        );
        $buildCmd = 'sh -c '.escapeshellarg(
            'chmod -R u+rwX '.escapeshellarg($pkgDir.'/pkg').' '.escapeshellarg($pkgDir.'/src').' 2>/dev/null || true'
            .'; cd '.escapeshellarg($pkgDir)
            .' && makepkg --noconfirm --nocheck -C -f'
        );

        $cli->shouldReceive('runAsUser')
            ->once()
            ->with("sh -c 'command -v yay || command -v paru'")
            ->andReturn('/usr/bin/yay');
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchFpmCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($root): string {
                mkdir($root.'/php86-fpm/.git', 0777, true);

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($fetchBaseCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                mkdir($pkgDir, 0777, true);
                touch($pkgDir.'/PKGBUILD');
                file_put_contents($pkgDir.'/.SRCINFO', implode(PHP_EOL, [
                    'pkgbase = php86',
                    'pkgname = php86',
                    'pkgname = php86-fpm',
                    'pkgname = php86-cli',
                ]));

                return '';
            });
        $cli->shouldNotReceive('runAsUser')
            ->with($fetchCliCmd, Mockery::type(Closure::class), false);
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with($buildCmd, Mockery::type(Closure::class), false)
            ->andReturnUsing(function () use ($pkgDir): string {
                touch($pkgDir.'/php86-8.6.0-1-x86_64.pkg.tar.zst');
                touch($pkgDir.'/php86-fpm-8.6.0-1-x86_64.pkg.tar.zst');

                return '';
            });
        $cli->shouldReceive('runAsUser')
            ->once()
            ->with(
                "'/usr/bin/yay' -S --noconfirm --needed --norebuild --mflags \"--nocheck -C\" 'php86-fpm' 'php86-cli'",
                Mockery::type(Closure::class),
                false
            )
            ->andReturn('');
        $cli->shouldNotReceive('run');

        try {
            $pacman->installOrFail('php86-fpm php86-cli');
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }
}
