<?php

namespace Valet\Tests\Unit;

use ConsoleComponents\Writer;
use Mockery;
use PHPUnit\Framework\MockObject\MockObject;
use Valet\CommandLine;
use Valet\Configuration;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;
use Valet\DevTools;
use Valet\Filesystem;
use Valet\Nginx;
use Valet\PackageManagers\Apt;
use Valet\PackageManagers\Dnf;
use Valet\PackageManagers\Pacman;
use Valet\PhpFpm;
use Valet\Site;
use Valet\Tests\TestCase;

use function Valet\group;
use function Valet\swap;
use function Valet\user;

class PhpFpmTest extends TestCase
{
    private PackageManager|MockObject $packageManager;
    private ServiceManager|MockObject $serviceManager;
    private CommandLine|MockObject $commandLine;
    private Filesystem|MockObject $filesystem;
    private Configuration|MockObject $config;
    private Site|MockObject $site;
    private Nginx|MockObject $nginx;
    private PhpFpm $phpFpm;

    public function setUp(): void
    {
        parent::setUp();

        $this->config = Mockery::mock(Configuration::class);
        $this->commandLine = Mockery::mock(CommandLine::class);
        $this->packageManager = Mockery::mock(PackageManager::class);
        $this->serviceManager = Mockery::mock(ServiceManager::class);
        $this->filesystem = Mockery::mock(Filesystem::class);
        $this->site = Mockery::mock(Site::class);
        $this->nginx = Mockery::mock(Nginx::class);

        $this->phpFpm = new PhpFpm(
            $this->config,
            $this->packageManager,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );
    }

    public function versionProvider(): array
    {
        return [
            [
                '8.2',
                '8.2',
                'valet82.sock',
                '8.0',
            ],
            [
                '82',
                '8.2',
                'valet82.sock',
                '8.0',
            ],
            [
                'php-8.2',
                '8.2',
                'valet82.sock',
                '8.0',
            ],
            [
                'php8.2',
                '8.2',
                'valet82.sock',
                '8.0',
            ],
            [
                'php@8.2',
                '8.2',
                'valet82.sock',
                '8.0',
            ],
            [
                '8.3',
                '8.3',
                'valet83.sock',
                '8.0',
            ],
            [
                '83',
                '8.3',
                'valet83.sock',
                '8.0',
            ],
            [
                'php-8.3',
                '8.3',
                'valet83.sock',
                '8.0',
            ],
            [
                'php8.3',
                '8.3',
                'valet83.sock',
                '8.0',
            ],
            [
                'php@8.3',
                '8.3',
                'valet83.sock',
                '8.0',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillInstallSuccessfully(
        string $version,
        string $expectedVersion,
        string $expectedSocketFileName
    ): void {
        $fpmName = \sprintf('php%s-fpm', $expectedVersion);
        $prefix = \sprintf('php%s-', $expectedVersion);
        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->times(3)
            ->with($expectedVersion)
            ->andReturn($fpmName);

        $this->packageManager
            ->shouldReceive('installed')
            ->once()
            ->with($fpmName)
            ->andReturnFalse();

        $this->packageManager
            ->shouldReceive('ensureInstalled')
            ->once()
            ->with($fpmName)
            ->andReturnFalse();

        $this->packageManager
            ->shouldReceive('getPhpExtensionPrefix')
            ->once()
            ->with($expectedVersion)
            ->andReturn($prefix);

        $this->packageManager
            ->shouldReceive('ensureInstalled')
            ->once()
            ->with($this->expectedBaselineExtensions($prefix));

        $this->packageManager
            ->shouldReceive('getPhpCliPath')
            ->once()
            ->with($expectedVersion)
            ->andReturn('/usr/bin/php' . $expectedVersion);

        $this->filesystem
            ->shouldReceive('exists')
            ->twice()
            ->with('/usr/bin/php' . $expectedVersion)
            ->andReturnFalse();

        $this->expectNoConfDirs($expectedVersion, 2);

        $this->serviceManager
            ->shouldReceive('enable')
            ->once()
            ->with($fpmName);

        $this->filesystem
            ->shouldReceive('ensureDirExists')
            ->once()
            ->with('/var/log', user());

        $this->filesystem
            ->shouldReceive('get')
            ->once()
            ->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')
            ->andReturn('fpm.conf content VALET_USER VALET_GROUP VALET_FPM_SOCKET_FILE');

        $this->filesystem
            ->shouldReceive('isDir')
            ->once()
            ->with('/etc/php/' . $expectedVersion . '/fpm/pool.d')
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('putAsUser')
            ->once()
            ->with(
                '/etc/php/' . $expectedVersion . '/fpm/pool.d/valet.conf',
                \sprintf('fpm.conf content %s %s %s', user(), group(), VALET_HOME_PATH . '/' . $expectedSocketFileName),
            )
            ->andReturn('fpm.conf content VALET_USER VALET_GROUP VALET_FPM_SOCKET_FILE');

        $this->serviceManager
            ->shouldReceive('restart')
            ->once()
            ->with($fpmName);

        $this->phpFpm->install($version);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillUninstallSuccessfully(string $version, string $expectedVersion): void
    {
        $this->filesystem
            ->shouldReceive('isDir')
            ->with('/etc/php/' . $expectedVersion . '/fpm/pool.d')
            ->once()
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('exists')
            ->with('/etc/php/' . $expectedVersion . '/fpm/pool.d/valet.conf')
            ->once()
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('unlink')
            ->with('/etc/php/' . $expectedVersion . '/fpm/pool.d/valet.conf')
            ->once();

        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->with($expectedVersion)
            ->once()
            ->andReturn('php' . $expectedVersion . '-fpm');

        $this->serviceManager
            ->shouldReceive('stop')
            ->with('php' . $expectedVersion . '-fpm')
            ->once();

        $this->phpFpm->uninstall($version);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillSwitchVersionSuccessfully(
        string $version,
        string $expectedVersion,
        string $expectedSocketFileName,
        string $currentVersion
    ): void {
        Writer::fake();
        $this->config
            ->shouldReceive('get')
            ->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->once()
            ->andReturn($currentVersion);

        $fpmName = \sprintf('php%s-fpm', $expectedVersion);
        $prefix = \sprintf('php%s-', $expectedVersion);
        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->times(6)
            ->with($expectedVersion)
            ->andReturn($fpmName);

        $this->packageManager
            ->shouldReceive('installed')
            ->once()
            ->with($fpmName)
            ->andReturnFalse();

        $this->packageManager
            ->shouldReceive('ensureInstalled')
            ->once()
            ->with($fpmName)
            ->andReturnFalse();

        $this->packageManager
            ->shouldReceive('getPhpExtensionPrefix')
            ->once()
            ->with($expectedVersion)
            ->andReturn($prefix);

        $this->packageManager
            ->shouldReceive('ensureInstalled')
            ->once()
            ->with($this->expectedBaselineExtensions($prefix));

        $this->filesystem
            ->shouldReceive('exists')
            ->twice()
            ->with('/usr/bin/php' . $expectedVersion)
            ->andReturnFalse();

        $this->expectNoConfDirs($expectedVersion, 2);

        $this->serviceManager
            ->shouldReceive('enable')
            ->once()
            ->with($fpmName);

        $this->filesystem
            ->shouldReceive('ensureDirExists')
            ->once()
            ->with('/var/log', user());

        $this->filesystem
            ->shouldReceive('get')
            ->once()
            ->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')
            ->andReturn('fpm.conf content VALET_USER VALET_GROUP VALET_FPM_SOCKET_FILE');

        $this->filesystem
            ->shouldReceive('isDir')
            ->once()
            ->with(
                '/etc/php/' . $expectedVersion . '/fpm/pool.d',
            )
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('putAsUser')
            ->once()
            ->with(
                '/etc/php/' . $expectedVersion . '/fpm/pool.d/valet.conf',
                \sprintf('fpm.conf content %s %s %s', user(), group(), VALET_HOME_PATH . '/' . $expectedSocketFileName),
            )
            ->andReturn('fpm.conf content VALET_USER VALET_GROUP VALET_FPM_SOCKET_FILE');

        $this->serviceManager
            ->shouldReceive('restart')
            ->once()
            ->with($fpmName);

        $this->serviceManager
            ->expects('disabled')
            ->once()
            ->with($fpmName)
            ->andReturnTrue();

        $this->serviceManager
            ->expects('enable')
            ->once()
            ->with($fpmName);

        $this->config
            ->shouldReceive('set')
            ->once()
            ->with('php_version', $expectedVersion);

        $configuredSites = [
            'mails.test' => [
                'socket_file' => 'valet74.sock',
            ],
            'site1.test' => [
                'socket_file' => 'valet73.sock',
            ],
            'valetsite.test' => [
                'socket_file' => 'valet70.sock',
            ],
        ];
        $this->nginx
            ->shouldReceive('configuredSites')
            ->twice()
            ->andReturn(collect(array_keys($configuredSites)));

        foreach ($configuredSites as $configuredSite => $siteData) {
            $this->filesystem
                ->shouldReceive('get')
                ->twice()
                ->with(VALET_HOME_PATH . '/Nginx/' . $configuredSite)
                ->andReturn('content unix:' . $siteData['socket_file']);

            $this->filesystem
                ->shouldReceive('put')
                ->once()
                ->with(
                    VALET_HOME_PATH . '/Nginx/' . $configuredSite,
                    'content unix:' . VALET_HOME_PATH . '/' . $expectedSocketFileName
                );
        }

        $this->config
            ->shouldReceive('get')
            ->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->once()
            ->andReturn($expectedVersion);

        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->with($currentVersion)
            ->once()
            ->andReturn('php' . $currentVersion . '-fpm');

        $this->serviceManager
            ->shouldReceive('stop')
            ->with('php' . $currentVersion . '-fpm')
            ->once();

        $this->nginx
            ->shouldReceive('installServer')
            ->once()
            ->andReturn($expectedVersion);

        $this->nginx
            ->shouldReceive('restart')
            ->once();

        $this->serviceManager
            ->shouldReceive('printStatus')
            ->with($fpmName)
            ->once();

        $this->packageManager
            ->shouldReceive('getPhpCliPath')
            ->with($expectedVersion)
            ->twice()
            ->andReturn('/usr/bin/php' . $expectedVersion);

        $this->config
            ->shouldReceive('set')
            ->once()
            ->with('fallback_binary', '/usr/bin/php' . $expectedVersion);

        $this->commandLine
            ->shouldReceive('run')
            ->with('update-alternatives --set php /usr/bin/php' . $expectedVersion)
            ->once();

        $this->phpFpm->switchVersion($version, true);
    }

    /**
     * @test
     */
    public function itWillSwitchCliUsingValetShimOnPacman(): void
    {
        Writer::fake();

        $pacman = new Pacman($this->commandLine, $this->serviceManager);
        $phpFpm = new PhpFpm(
            $this->config,
            $pacman,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );

        $this->config
            ->shouldReceive('get')
            ->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->once()
            ->andReturn('8.3');

        $this->commandLine
            ->shouldReceive('run')
            ->with('pacman -Qqs php84-fpm')
            ->once()
            ->andReturn('php84-fpm');

        $this->filesystem
            ->shouldReceive('ensureDirExists')
            ->once()
            ->with('/var/log', user());

        $this->filesystem
            ->shouldReceive('get')
            ->once()
            ->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')
            ->andReturn('fpm.conf content VALET_USER VALET_GROUP VALET_FPM_SOCKET_FILE');

        $this->filesystem
            ->shouldReceive('isDir')
            ->with('/etc/php/8.4/fpm/pool.d')
            ->once()
            ->andReturnFalse();

        $this->filesystem
            ->shouldReceive('isDir')
            ->with('/etc/php8.4/fpm/pool.d')
            ->once()
            ->andReturnFalse();

        $this->filesystem
            ->shouldReceive('isDir')
            ->with('/etc/php8.4/php-fpm.d')
            ->once()
            ->andReturnFalse();

        $this->filesystem
            ->shouldReceive('isDir')
            ->with('/etc/php84/php-fpm.d')
            ->once()
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('putAsUser')
            ->once()
            ->with(
                '/etc/php84/php-fpm.d/valet.conf',
                \sprintf('fpm.conf content %s %s %s', user(), group(), VALET_HOME_PATH . '/valet84.sock')
            );

        $this->serviceManager
            ->shouldReceive('restart')
            ->once()
            ->with('php84-fpm');

        $this->serviceManager
            ->expects('disabled')
            ->once()
            ->with('php84-fpm')
            ->andReturnFalse();

        $this->config
            ->shouldReceive('set')
            ->once()
            ->with('php_version', '8.4');

        $this->nginx
            ->shouldReceive('configuredSites')
            ->twice()
            ->andReturn(collect([]));

        $this->config
            ->shouldReceive('get')
            ->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ->once()
            ->andReturn('8.4');

        $this->serviceManager
            ->shouldReceive('stop')
            ->with('php83-fpm')
            ->once();

        $this->nginx
            ->shouldReceive('installServer')
            ->with('8.4')
            ->once();

        $this->nginx
            ->shouldReceive('restart')
            ->once();

        $this->serviceManager
            ->shouldReceive('printStatus')
            ->with('php84-fpm')
            ->once();

        $this->config
            ->shouldReceive('set')
            ->once()
            ->with('fallback_binary', '/usr/bin/php84');

        $this->commandLine
            ->shouldReceive('run')
            ->with('ln -snf ' . realpath(VALET_ROOT_PATH . '/php') . ' /usr/local/bin/php')
            ->once();

        $this->commandLine
            ->shouldNotReceive('run')
            ->with(Mockery::pattern('/update-alternatives/'));

        $phpFpm->switchVersion('8.4', true, true);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillRestartSuccessfully(string $version, string $expectedVersion): void
    {
        $fpmName = 'php' . $expectedVersion . '-fpm';

        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->with($expectedVersion)
            ->andReturn($fpmName);

        $this->serviceManager
            ->shouldReceive('restart')
            ->with($fpmName)
            ->once();

        $this->phpFpm->restart($expectedVersion);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillStopSuccessfully(string $version, string $expectedVersion): void
    {
        $fpmName = 'php' . $expectedVersion . '-fpm';

        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->with($expectedVersion)
            ->andReturn($fpmName);

        $this->serviceManager
            ->shouldReceive('stop')
            ->with($fpmName)
            ->once();

        $this->phpFpm->stop($expectedVersion);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillGetStatusSuccessfully(string $version, string $expectedVersion): void
    {
        $fpmName = 'php' . $expectedVersion . '-fpm';

        $this->packageManager
            ->shouldReceive('getPhpFpmName')
            ->with($expectedVersion)
            ->andReturn($fpmName);

        $this->serviceManager
            ->shouldReceive('printStatus')
            ->with($fpmName)
            ->once();

        $this->phpFpm->status($expectedVersion);
    }

    public function socketFileVersionProvider(): array
    {
        return [
            [
                '8.2',
                'valet82.sock',
            ],
            [
                '8.1',
                'valet81.sock',
            ],
            [
                '8.3',
                'valet83.sock',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider socketFileVersionProvider
     */
    public function itWillGetSocketFileName(string $version, string $expectedSocket): void
    {
        $socketFile = $this->phpFpm->socketFileName($version);

        $this->assertSame($expectedSocket, $socketFile);
    }

    /**
     * @test
     * @dataProvider versionProvider
     */
    public function itWillNormalizePhpVersion(string $phpVersion, string $expectedVersion): void
    {
        $normalizedVersion = $this->phpFpm->normalizePhpVersion($phpVersion);

        $this->assertSame($expectedVersion, $normalizedVersion);
    }

    public function invalidVersionProvider(): array
    {
        return [
            [
                'invalid',
            ],
            [
                '8',
            ],
            [
                'invalid-8.0',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider invalidVersionProvider
     */
    public function itWillReturnBlankStringWhenInvalidStringGiven(string $version): void
    {
        $normalizedVersion = $this->phpFpm->normalizePhpVersion($version);

        $this->assertSame('', $normalizedVersion);
    }

    public function executableVersionProvider(): array
    {
        return [
            [
                '8.1',
                'valet81.sock',
            ],
            [
                '8.2',
                'valet82.sock',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider executableVersionProvider
     */
    public function itWillGetExecutablePath(string $version): void
    {
        $devTools = Mockery::mock(DevTools::class);
        swap(DevTools::class, $devTools);

        $this->packageManager
            ->shouldReceive('getPhpCliPath')
            ->with($version)
            ->once()
            ->andReturn('/usr/bin/php' . $version);

        $devTools->shouldReceive('getBin')
            ->with('php' . $version, ['/usr/local/bin/php'])
            ->once()
            ->andReturn('/usr/bin/php' . $version);

        $binFile = $this->phpFpm->getPhpExecutablePath($version);

        $this->assertSame('/usr/bin/php' . $version, $binFile);
    }

    /**
     * @test
     */
    public function itWillGetVersionedExecutablePathForPacman(): void
    {
        $devTools = Mockery::mock(DevTools::class);
        swap(DevTools::class, $devTools);

        $pacman = new Pacman($this->commandLine, $this->serviceManager);
        $phpFpm = new PhpFpm(
            $this->config,
            $pacman,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );

        $devTools->shouldReceive('getBin')
            ->with('php84', ['/usr/local/bin/php'])
            ->once()
            ->andReturn('/usr/bin/php84');

        $binFile = $phpFpm->getPhpExecutablePath('8.4');

        $this->assertSame('/usr/bin/php84', $binFile);
    }

    /**
     * @test
     */
    public function itWillGetConfiguredExecutablePathWhenVersionIsNull(): void
    {
        $devTools = Mockery::mock(DevTools::class);
        swap(DevTools::class, $devTools);

        $this->config
            ->shouldReceive('get')
            ->with('php_version')
            ->once()
            ->andReturn('8.4');

        $this->packageManager
            ->shouldReceive('getPhpCliPath')
            ->with('8.4')
            ->once()
            ->andReturn('/usr/bin/php84');

        $devTools->shouldReceive('getBin')
            ->with('php84', ['/usr/local/bin/php'])
            ->once()
            ->andReturn('/usr/bin/php84');

        $binFile = $this->phpFpm->getPhpExecutablePath();

        $this->assertSame('/usr/bin/php84', $binFile);
    }

    /**
     * @test
     */
    public function itWillFallbackToConfiguredBinaryWhenNoVersionIsSet(): void
    {
        $this->config
            ->shouldReceive('get')
            ->with('php_version')
            ->once()
            ->andReturnNull();

        $this->config
            ->shouldReceive('get')
            ->with('fallback_binary')
            ->once()
            ->andReturn('/usr/bin/php84');

        $binFile = $this->phpFpm->getPhpExecutablePath();

        $this->assertSame('/usr/bin/php84', $binFile);
    }

    /**
     * @test
     * @dataProvider executableVersionProvider
     */
    public function itWillGetFpmSocketFile(string $version, string $expectedSocketFile): void
    {
        $socketFile = $this->phpFpm->fpmSocketFile($version);

        $this->assertSame(VALET_HOME_PATH . '/' . $expectedSocketFile, $socketFile);
    }

    public function versionDataProvider(): array
    {
        return [
            [
                '8.2',
            ],
            [
                '8.3',
            ]
        ];
    }

    /**
     * @test
     * @dataProvider versionDataProvider
     */
    public function itWillValidateVersion(string $version): void
    {
        $isValid = $this->phpFpm->validateVersion($version);

        $this->assertTrue($isValid);
    }

    public function deprecatedVersionDataProvider(): array
    {
        return [
            [
                '7.0',
            ],
            [
                '7.1',
            ],
            [
                '7.2',
            ],
            [
                '7.3',
            ],
            [
                '7.4',
            ],
            [
                '8.0',
            ],
            [
                '8.1',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider deprecatedVersionDataProvider
     */
    public function itWillValidateDeprecatedVersion(string $version): void
    {
        $isValid = $this->phpFpm->validateVersion($version);

        $this->assertFalse($isValid);
    }

    /**
     * @test
     */
    public function itResolvesDistroSpecificExtensionPackagesForAptAndDnf(): void
    {
        Writer::fake();

        $apt = Mockery::mock(Apt::class, [$this->commandLine, $this->serviceManager])->makePartial();
        $apt->shouldReceive('installed')->with('php8.4-fpm')->once()->andReturnTrue();
        $apt->shouldReceive('ensureInstalled')
            ->once()
            ->with(
                'php8.4-cli php8.4-mysql php8.4-gd php8.4-zip php8.4-xml php8.4-curl php8.4-mbstring '
                . 'php8.4-pgsql php8.4-intl php8.4-common php8.4-bcmath php8.4-opcache php8.4-sqlite3'
            );

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php8.4')->twice()->andReturnFalse();
        $this->expectNoConfDirs('8.4', 2);
        $this->filesystem->shouldReceive('ensureDirExists')->once()->with('/var/log', user());
        $this->filesystem->shouldReceive('get')->once()->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')->andReturn('fpm.conf');
        $this->filesystem->shouldReceive('isDir')->once()->with('/etc/php/8.4/fpm/pool.d')->andReturnTrue();
        $this->filesystem->shouldReceive('putAsUser')->once()->with('/etc/php/8.4/fpm/pool.d/valet.conf', 'fpm.conf');
        $this->serviceManager->shouldReceive('restart')->once()->with('php8.4-fpm');

        $aptPhpFpm = new PhpFpm(
            $this->config,
            $apt,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );
        $aptPhpFpm->install('8.4');

        $dnf = Mockery::mock(Dnf::class, [$this->commandLine, $this->serviceManager])->makePartial();
        $dnf->shouldReceive('installed')->with('php8.4-fpm')->once()->andReturnTrue();
        $dnf->shouldReceive('ensureInstalled')
            ->once()
            ->with(
                'php8.4-cli php8.4-mysqlnd php8.4-gd php8.4-zip php8.4-xml php8.4-curl php8.4-mbstring '
                . 'php8.4-pgsql php8.4-intl php8.4-process php8.4-bcmath php8.4-common '
                . 'php8.4-opcache php8.4-pdo'
            );

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php8.4')->twice()->andReturnFalse();
        $this->expectNoConfDirs('8.4', 2);
        $this->filesystem->shouldReceive('ensureDirExists')->once()->with('/var/log', user());
        $this->filesystem->shouldReceive('get')->once()->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')->andReturn('fpm.conf');
        $this->filesystem->shouldReceive('isDir')->once()->with('/etc/php/8.4/fpm/pool.d')->andReturnTrue();
        $this->filesystem->shouldReceive('putAsUser')->once()->with('/etc/php/8.4/fpm/pool.d/valet.conf', 'fpm.conf');
        $this->serviceManager->shouldReceive('restart')->once()->with('php8.4-fpm');

        $dnfPhpFpm = new PhpFpm(
            $this->config,
            $dnf,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );
        $dnfPhpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itSkipsPackageInstallationWhenTargetCliAlreadyHasAllCommonExtensionsLoaded(): void
    {
        Writer::fake();

        $pacman = Mockery::mock(Pacman::class, [$this->commandLine, $this->serviceManager])->makePartial();
        $pacman->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $pacman->shouldNotReceive('ensureInstalled');

        $this->config->shouldReceive('get')->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)->twice()->andReturn('8.5', '8.4');
        $this->config->shouldReceive('set')->with('php_version', '8.4')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();
        $this->filesystem->shouldNotReceive('exists')->with('/usr/bin/php');
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->once()->andReturn($this->allCommonModulesOutput());
        $this->commandLine->shouldNotReceive('run')->with('/usr/bin/php -m');

        $this->expectNoConfDirs('8.4', 1);

        $this->expectFpmConfiguration('8.4');

        $this->serviceManager->shouldReceive('disabled')->once()->with('php84-fpm')->andReturnFalse();
        $this->serviceManager->shouldReceive('stop')->once()->with('php85-fpm');
        $this->serviceManager->shouldReceive('printStatus')->once()->with('php84-fpm');

        $this->nginx->shouldReceive('configuredSites')->twice()->andReturn(collect([]));
        $this->nginx->shouldReceive('installServer')->once()->with('8.4');
        $this->nginx->shouldReceive('restart')->once();

        $phpFpm = new PhpFpm(
            $this->config,
            $pacman,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );

        $phpFpm->switchVersion('8.4');
    }

    /**
     * @test
     */
    public function itOmitsOpcachePackageOnPhp85AndNewer(): void
    {
        Writer::fake();

        $expectedPhp85Packages = implode(' ', array_map(
            static fn (string $extension): string => 'php85-' . $extension,
            array_values(array_diff(PhpFpm::COMMON_EXTENSIONS, ['opcache']))
        ));

        $pacman = Mockery::mock(Pacman::class, [$this->commandLine, $this->serviceManager])->makePartial();
        $pacman->shouldReceive('installed')->with('php85-fpm')->once()->andReturnTrue();
        $pacman->shouldReceive('ensureInstalled')
            ->once()
            ->withArgs(function (string $packages) use ($expectedPhp85Packages): bool {
                $this->assertStringNotContainsString('php85-opcache', $packages);
                $this->assertSame($expectedPhp85Packages, $packages);

                return true;
            });

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php85')->twice()->andReturnFalse();
        $this->expectNoConfDirs('8.5', 2);

        $this->expectFpmConfiguration('8.5');

        $phpFpm = new PhpFpm(
            $this->config,
            $pacman,
            $this->serviceManager,
            $this->commandLine,
            $this->filesystem,
            $this->site,
            $this->nginx
        );

        $phpFpm->install('8.5');
    }

    /**
     * @test
     */
    public function itInstallsOnlyMissingCommonExtensionsWhenTargetCliAlreadyExists(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.5')->twice()->andReturn('php85-fpm');
        $this->packageManager->shouldReceive('installed')->with('php85-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.5')->once()->andReturn('php85-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.5')->once()->andReturn('/usr/bin/php85');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php85-zip php85-bcmath')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php85')->twice()->andReturnTrue();
        $withoutZipAndBcmath = str_replace(["zip\n", "bcmath\n"], '', $this->allCommonModulesOutput());
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php85 -m')->twice()
            ->andReturn($withoutZipAndBcmath, $this->allCommonModulesOutput());

        $this->expectNoConfDirs('8.5', 3);
        $this->expectNoPhpIniFiles('8.5', 1);

        $this->expectFpmConfiguration('8.5');

        $this->phpFpm->install('8.5');
    }

    /**
     * @test
     */
    public function itEnablesDisabledExtensionsInConfDAndPhpIniWhenNotLoaded(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->twice()->andReturn('php84-fpm');
        $this->packageManager->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php84-bcmath php84-opcache php84-sqlite')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->twice()->andReturnTrue();
        $loadedMissing = str_replace(
            ["bcmath\n", "pdo_sqlite\n", "sqlite3\n", "Zend OPcache\n"],
            '',
            $this->allCommonModulesOutput()
        );
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->twice()
            ->andReturn($loadedMissing, $loadedMissing);

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->times(3)->andReturn([
            '10-opcache.ini',
            '20-sqlite3.ini',
        ]);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->times(3)->andReturnFalse();

        // First deduplicateConfDAndPhpIniExtensions + enableMissingExtensions + second deduplicateConfDAndPhpIniExtensions
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/10-opcache.ini')->times(3)->andReturn(
            ";zend_extension=opcache.so\n",
            ";zend_extension=opcache.so\n",
            "zend_extension=opcache.so\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php84/conf.d/10-opcache.ini', "zend_extension=opcache.so\n")->once();
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-sqlite3.ini')->times(3)->andReturn(
            ";extension=sqlite3\n",
            ";extension=sqlite3\n",
            "extension=sqlite3\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php84/conf.d/20-sqlite3.ini', "extension=sqlite3\n")->once();

        // php.ini: bcmath uncommented, already-loaded gd stays commented, pdo_sqlite stays commented because conf.d exists without active pdo
        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->times(3)->andReturn(
            ";extension=bcmath\n;extension=gd\n;extension=pdo_sqlite\n",
            "extension=bcmath\n;extension=gd\n;extension=pdo_sqlite\n",
            "extension=bcmath\n;extension=gd\n;extension=pdo_sqlite\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php84/php.ini', "extension=bcmath\n;extension=gd\n;extension=pdo_sqlite\n")->once();

        $this->expectFpmConfiguration('8.4');

        $this->phpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itDeduplicatesActiveConfDExtensionsInPhpIni(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->twice()->andReturn('php84-fpm');
        $this->packageManager->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldNotReceive('ensureInstalled');

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->once()->andReturnFalse();

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->once()->andReturnFalse();

        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->once()->andReturn([
            '10-opcache.ini',
            '10-pdo.ini',
            '20-fileinfo.ini',
            '20-pdo_sqlite.ini',
            '20-sockets.ini',
            '20-sqlite3.ini',
        ]);

        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/10-opcache.ini')->once()->andReturn("zend_extension=opcache.so\n");
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/10-pdo.ini')->once()->andReturn("extension=pdo.so\n");
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-fileinfo.ini')->once()->andReturn("extension=fileinfo.so\n");
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-pdo_sqlite.ini')->once()->andReturn("extension=pdo_sqlite.so\n");
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-sockets.ini')->once()->andReturn("extension=sockets.so\n");
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-sqlite3.ini')->once()->andReturn("extension=sqlite3.so\n");

        $pollutedIni = implode("\n", [
            'extension=fileinfo',
            'extension=pdo_sqlite',
            'extension=sockets',
            'extension=sqlite3',
            'zend_extension=opcache',
            'extension=custom_only_in_ini',
            '',
        ]);
        $cleanedIni = implode("\n", [
            ';extension=fileinfo',
            ';extension=pdo_sqlite',
            ';extension=sockets',
            ';extension=sqlite3',
            ';zend_extension=opcache',
            'extension=custom_only_in_ini',
            '',
        ]);

        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->once()->andReturn($pollutedIni);
        $this->filesystem->shouldReceive('put')->with('/etc/php84/php.ini', $cleanedIni)->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->once()->andReturn($this->allCommonModulesOutput());

        $this->expectFpmConfiguration('8.4');

        $this->phpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itCommentsDuplicatePhpIniLineInsteadOfUncommentingWhenConfDIniExists(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->twice()->andReturn('php84-fpm');
        $this->packageManager->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php84-sqlite')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->twice()->andReturnTrue();
        $missingSqlite = str_replace(["pdo_sqlite\n", "sqlite3\n"], '', $this->allCommonModulesOutput());
        $missingPdoSqlite = str_replace("pdo_sqlite\n", '', $this->allCommonModulesOutput());
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->twice()->andReturn($missingSqlite, $missingPdoSqlite);

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->times(3)->andReturn(['20-pdo_sqlite.ini']);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->times(3)->andReturnFalse();

        // Suppose 20-pdo_sqlite.ini exists in conf.d so enableModuleInIniFiles is reached:
        // it must comment duplicate active pdo_sqlite in php.ini instead of uncommenting it.
        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-pdo_sqlite.ini')->times(3)->andReturn(
            ";not active yet\n",
            ";not active yet\n",
            ";not active yet\n"
        );
        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->once()->andReturn(
            "extension=pdo_sqlite\n;extension=sqlite3\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php84/php.ini', ";extension=pdo_sqlite\n;extension=sqlite3\n")->once();

        $this->expectFpmConfiguration('8.4');

        $this->phpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itUncommentsPdoSubExtensionInPhpIniWhenPdoIsActiveBeforeIt(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->twice()->andReturn('php84-fpm');
        $this->packageManager->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php84-sqlite')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->twice()->andReturnTrue();
        $missingSqlite = str_replace(["pdo_sqlite\n", "sqlite3\n"], '', $this->allCommonModulesOutput());
        $missingPdoSqlite = str_replace("pdo_sqlite\n", '', $this->allCommonModulesOutput());
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->twice()->andReturn($missingSqlite, $missingPdoSqlite);

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->times(3)->andReturn([]);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->times(3)->andReturnFalse();

        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->once()->andReturn(
            "extension=pdo\n;extension=pdo_sqlite\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php84/php.ini', "extension=pdo\nextension=pdo_sqlite\n")->once();

        $this->expectFpmConfiguration('8.4');

        $this->phpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itDoesNotUncommentPdoSubExtensionInPhpIniWhenPdoAppearsOnlyAfterIt(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->twice()->andReturn('php84-fpm');
        $this->packageManager->shouldReceive('installed')->with('php84-fpm')->once()->andReturnTrue();
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php84-sqlite')->once();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->twice()->andReturnTrue();
        $missingSqlite = str_replace(["pdo_sqlite\n", "sqlite3\n"], '', $this->allCommonModulesOutput());
        $missingPdoSqlite = str_replace("pdo_sqlite\n", '', $this->allCommonModulesOutput());
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->twice()->andReturn($missingSqlite, $missingPdoSqlite);

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->times(3)->andReturn([]);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->times(3)->andReturnFalse();

        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->once()->andReturn(
            ";extension=pdo_sqlite\nextension=pdo\n"
        );
        $this->filesystem->shouldNotReceive('put')->with('/etc/php84/php.ini', Mockery::any());

        $this->expectFpmConfiguration('8.4');

        $this->phpFpm->install('8.4');
    }

    /**
     * @test
     */
    public function itListsSortedLoadedExtensionsForGivenVersion(): void
    {
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->twice()->andReturn('/usr/bin/php84');
        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->twice()->andReturn(true, false);

        $this->commandLine->shouldReceive('run')
            ->with('/usr/bin/php84 -m')
            ->once()
            ->andReturn("[PHP Modules]\nzip\nCore\nbcmath\nZend OPcache\n\n[Zend Modules]\nZend OPcache\n");

        $this->assertSame(['bcmath', 'core', 'zend opcache', 'zip'], $this->phpFpm->loadedExtensions('8.4'));
        $this->assertSame([], $this->phpFpm->loadedExtensions('8.4'));
    }

    /**
     * @test
     */
    public function itReturnsTrueEarlyWhenEnablingAlreadyLoadedExtension(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldNotReceive('ensureInstalled');
        $this->serviceManager->shouldNotReceive('restart');

        $this->expectNoConfDirs('8.4', 1);
        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->once()->andReturn("Core\ncurl\n");

        $this->assertTrue($this->phpFpm->enableExtension('php84-curl', '8.4'));
        $this->assertStringContainsString('Extension [curl] is already enabled for PHP [8.4].', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itEnablesDisabledExtensionInConfDWithoutInstallingPackage(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->once()->andReturn('php84-fpm');
        $this->packageManager->shouldNotReceive('ensureInstalled');

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->times(3)->andReturnTrue();
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->times(3)->andReturn(
            "Core\nmbstring\n",
            "Core\nmbstring\n",
            "Core\nexif\nmbstring\n"
        );

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->times(3)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->once()->andReturn(['20-exif.ini']);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->times(3)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->times(3)->andReturnFalse();

        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-exif.ini')->once()->andReturn(";extension=exif.so\n");
        $this->filesystem->shouldReceive('put')->with('/etc/php84/conf.d/20-exif.ini', "extension=exif.so\n")->once();
        $this->serviceManager->shouldReceive('restart')->with('php84-fpm')->once();

        $this->assertTrue($this->phpFpm->enableExtension('exif', '8.4'));
        $this->assertStringContainsString('Extension [exif] has been enabled for PHP [8.4].', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itInstallsAndEnablesMissingExtensionPackage(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.5')->once()->andReturn('/usr/bin/php85');
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.5')->once()->andReturn('php85-');
        $this->packageManager->shouldReceive('ensureInstalled')->with('php85-redis')->once();
        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.5')->once()->andReturn('php85-fpm');

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php85')->times(4)->andReturnTrue();
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php85 -m')->times(4)->andReturn(
            "Core\n",
            "Core\n",
            "Core\n",
            "Core\n"
        );

        $this->filesystem->shouldReceive('isDir')->with('/etc/php85/conf.d')->times(4)->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.5/conf.d')->times(4)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.5/fpm/conf.d')->times(4)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.5/cli/conf.d')->times(4)->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php85/conf.d')->times(4)->andReturn(
            [],
            [],
            ['20-redis.ini'],
            ['20-redis.ini']
        );

        $this->filesystem->shouldReceive('exists')->with('/etc/php85/php.ini')->times(4)->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.5/php.ini')->times(4)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.5/fpm/php.ini')->times(4)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.5/cli/php.ini')->times(4)->andReturnFalse();

        // First enableMissingExtensions checks php.ini (no change), post-install enableMissingExtensions enables conf.d/20-redis.ini,
        // and final deduplicateConfDAndPhpIniExtensions comments any duplicate in php.ini.
        $this->filesystem->shouldReceive('get')->with('/etc/php85/conf.d/20-redis.ini')->twice()->andReturn(
            ";extension=redis.so\n",
            "extension=redis.so\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php85/conf.d/20-redis.ini', "extension=redis.so\n")->once();
        $this->filesystem->shouldReceive('get')->with('/etc/php85/php.ini')->twice()->andReturn(
            "extension=redis\n",
            "extension=redis\n"
        );
        $this->filesystem->shouldReceive('put')->with('/etc/php85/php.ini', ";extension=redis\n")->once();

        $this->serviceManager->shouldReceive('restart')->with('php85-fpm')->once();

        $this->assertTrue($this->phpFpm->enableExtension('redis', '8.5'));
        $this->assertStringContainsString('Extension [redis] has been enabled for PHP [8.5].', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itDisablesActiveExtensionInConfDAndPhpIniAndRestartsFpm(): void
    {
        Writer::fake();

        $this->packageManager->shouldReceive('getPhpFpmName')->with('8.4')->once()->andReturn('php84-fpm');

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php84/conf.d')->once()->andReturn(['20-xdebug.ini', 'README.txt']);

        $this->filesystem->shouldReceive('exists')->with('/etc/php84/php.ini')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/etc/php8.4/php.ini')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/fpm/php.ini')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/8.4/cli/php.ini')->once()->andReturnFalse();

        $this->filesystem->shouldReceive('get')->with('/etc/php84/conf.d/20-xdebug.ini')->once()->andReturn("zend_extension=xdebug.so\n");
        $this->filesystem->shouldReceive('put')->with('/etc/php84/conf.d/20-xdebug.ini', ";zend_extension=xdebug.so\n")->once();
        $this->filesystem->shouldReceive('get')->with('/etc/php84/php.ini')->once()->andReturn("zend_extension=xdebug\n");
        $this->filesystem->shouldReceive('put')->with('/etc/php84/php.ini', ";zend_extension=xdebug\n")->once();

        $this->serviceManager->shouldReceive('restart')->with('php84-fpm')->once();

        $this->assertTrue($this->phpFpm->disableExtension('php84-xdebug', '8.4'));
        $this->assertStringContainsString('Extension [xdebug] has been disabled for PHP [8.4].', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itRefusesToDisableBuiltinCoreModulesAndPhp85Opcache(): void
    {
        Writer::fake();

        $this->filesystem->shouldNotReceive('put');
        $this->serviceManager->shouldNotReceive('restart');

        $this->assertFalse($this->phpFpm->disableExtension('json', '8.4'));
        $this->assertFalse($this->phpFpm->disableExtension('opcache', '8.5'));

        $output = Writer::output()->fetch();
        $this->assertStringContainsString('Extension [json] is compiled into PHP [8.4] core and cannot be disabled.', $output);
        $this->assertStringContainsString('Extension [opcache] is compiled into PHP [8.5] core and cannot be disabled.', $output);
    }

    /**
     * @test
     */
    public function itReportsEnabledAndCoreExtensionStatuses(): void
    {
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.5')->twice()->andReturn('/usr/bin/php85');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.5')->once()->andReturn('php85-');
        $this->packageManager->shouldNotReceive('installed');

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php85')->twice()->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();

        $this->commandLine->shouldReceive('run')
            ->with('/usr/bin/php85 -m')
            ->twice()
            ->andReturn("Core\nimagick\nZend OPcache\n");
        $this->commandLine->shouldReceive('run')
            ->with('/usr/bin/php84 -m')
            ->once()
            ->andReturn("Core\njson\n");

        $this->assertSame([
            'extension'   => 'imagick',
            'php_version' => '8.5',
            'status'      => 'Enabled',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'php85-imagick',
        ], $this->phpFpm->extensionStatus('php85-imagick', '8.5'));

        $this->assertSame([
            'extension'   => 'opcache',
            'php_version' => '8.5',
            'status'      => 'Enabled (Core)',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'Built-in',
        ], $this->phpFpm->extensionStatus('opcache', '8.5'));

        $this->assertSame([
            'extension'   => 'json',
            'php_version' => '8.4',
            'status'      => 'Enabled (Core)',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'Built-in',
        ], $this->phpFpm->extensionStatus('json', '8.4'));
    }

    /**
     * @test
     */
    public function itReportsDisabledExtensionStatusWhenIniOrPackageExists(): void
    {
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.5')->once()->andReturn('/usr/bin/php85');
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.5')->once()->andReturn('php85-');
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('installed')->with('php84-redis')->once()->andReturnTrue();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php85')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();

        $this->commandLine->shouldReceive('run')->with('/usr/bin/php85 -m')->once()->andReturn("Core\n");
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->once()->andReturn("Core\n");

        $this->filesystem->shouldReceive('isDir')->with('/etc/php85/conf.d')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.5/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.5/fpm/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.5/cli/conf.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('scandir')->with('/etc/php85/conf.d')->once()->andReturn(['20-xdebug.ini']);

        $this->expectNoConfDirs('8.4', 1);

        $this->assertSame([
            'extension'   => 'xdebug',
            'php_version' => '8.5',
            'status'      => 'Disabled',
            'installed'   => true,
            'enabled'     => false,
            'package'     => 'php85-xdebug',
        ], $this->phpFpm->extensionStatus('xdebug', '8.5'));

        $this->assertSame([
            'extension'   => 'redis',
            'php_version' => '8.4',
            'status'      => 'Disabled',
            'installed'   => true,
            'enabled'     => false,
            'package'     => 'php84-redis',
        ], $this->phpFpm->extensionStatus('redis', '8.4'));
    }

    /**
     * @test
     */
    public function itReportsNotInstalledExtensionStatus(): void
    {
        $this->packageManager->shouldReceive('getPhpCliPath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $this->packageManager->shouldReceive('getPhpExtensionPrefix')->with('8.4')->once()->andReturn('php84-');
        $this->packageManager->shouldReceive('installed')->with('php84-imagick')->once()->andReturnFalse();

        $this->filesystem->shouldReceive('exists')->with('/usr/bin/php84')->once()->andReturnTrue();
        $this->commandLine->shouldReceive('run')->with('/usr/bin/php84 -m')->once()->andReturn("Core\n");
        $this->expectNoConfDirs('8.4', 1);

        $this->assertSame([
            'extension'   => 'imagick',
            'php_version' => '8.4',
            'status'      => 'Not Installed',
            'installed'   => false,
            'enabled'     => false,
            'package'     => 'php84-imagick',
        ], $this->phpFpm->extensionStatus('imagick', '8.4'));
    }

    /**
     * @test
     */
    public function itReturnsActiveConfDirsForVersion(): void
    {
        $this->config->shouldReceive('get')->with('php_version', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)->once()->andReturn('8.4');

        $this->filesystem->shouldReceive('isDir')->with('/etc/php84/conf.d')->twice()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php8.4/conf.d')->twice()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/fpm/conf.d')->twice()->andReturnTrue();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/8.4/cli/conf.d')->twice()->andReturnTrue();

        $expected = [
            '/etc/php/8.4/fpm/conf.d',
            '/etc/php/8.4/cli/conf.d',
        ];

        $this->assertSame($expected, $this->phpFpm->confDirsForVersion('php8.4'));
        $this->assertSame($expected, $this->phpFpm->confDirsForVersion());
        $this->assertSame([], $this->phpFpm->confDirsForVersion('invalid'));
    }

    private function expectNoConfDirs(string $version, int $times): void
    {
        $short = str_replace('.', '', $version);

        $this->filesystem->shouldReceive('isDir')->with('/etc/php' . $short . '/conf.d')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php' . $version . '/conf.d')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/' . $version . '/fpm/conf.d')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/' . $version . '/cli/conf.d')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/conf.d')->times($times)->andReturnFalse();
    }

    private function expectNoPhpIniFiles(string $version, int $times): void
    {
        $short = str_replace('.', '', $version);

        $this->filesystem->shouldReceive('exists')->with('/etc/php' . $short . '/php.ini')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php' . $version . '/php.ini')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/' . $version . '/fpm/php.ini')->times($times)->andReturnFalse();
        $this->filesystem->shouldReceive('exists')->with('/etc/php/' . $version . '/cli/php.ini')->times($times)->andReturnFalse();
    }

    private function expectFpmConfiguration(string $version): void
    {
        $short = str_replace('.', '', $version);

        $this->filesystem->shouldReceive('ensureDirExists')->once()->with('/var/log', user());
        $this->filesystem->shouldReceive('get')->once()->with(VALET_ROOT_PATH . '/cli/stubs/fpm.conf')->andReturn('fpm.conf');
        $this->filesystem->shouldReceive('isDir')->with('/etc/php/' . $version . '/fpm/pool.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php' . $version . '/fpm/pool.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php' . $version . '/php-fpm.d')->once()->andReturnFalse();
        $this->filesystem->shouldReceive('isDir')->with('/etc/php' . $short . '/php-fpm.d')->once()->andReturnTrue();
        $this->filesystem->shouldReceive('putAsUser')->once()->with('/etc/php' . $short . '/php-fpm.d/valet.conf', 'fpm.conf');
        $this->serviceManager->shouldReceive('restart')->once()->with('php' . $short . '-fpm');
    }

    private function allCommonModulesOutput(): string
    {
        return implode("\n", [
            '[PHP Modules]', 'bcmath', 'Core', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'iconv', 'intl',
            'mbstring', 'mysqli', 'mysqlnd', 'openssl', 'pcntl', 'PDO', 'pdo_mysql', 'pdo_pgsql',
            'pdo_sqlite', 'pgsql', 'Phar', 'posix', 'SimpleXML', 'sockets', 'sqlite3', 'tokenizer',
            'xml', 'xmlreader', 'xmlwriter', 'Zend OPcache', 'zip', '',
        ]);
    }

    private function expectedBaselineExtensions(string $prefix): string
    {
        return implode(' ', array_map(
            static fn (string $extension): string => $prefix . $extension,
            PhpFpm::COMMON_EXTENSIONS
        ));
    }
}
