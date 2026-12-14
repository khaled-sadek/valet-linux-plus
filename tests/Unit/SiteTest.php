<?php

namespace Valet\Tests\Unit;

use DomainException;
use Mockery;
use PHPUnit\Framework\MockObject\MockObject;
use Valet\CommandLine;
use Valet\Configuration;
use Valet\Filesystem;
use Valet\PhpFpm;
use Valet\Site;
use Valet\Tests\TestCase;

use function Valet\swap;
use function Valet\user;

class SiteTest extends TestCase
{
    private Configuration|MockObject $config;
    private CommandLine|MockObject $commandLine;
    private Filesystem|MockObject $filesystem;
    private Site $site;

    public function setUp(): void
    {
        parent::setUp();

        $this->config = Mockery::mock(Configuration::class);
        $this->commandLine = Mockery::mock(CommandLine::class);
        $this->filesystem = Mockery::mock(Filesystem::class);

        $this->site = new Site(
            $this->config,
            $this->commandLine,
            $this->filesystem
        );
    }

    /**
     * @test
     */
    public function itWillPruneLinks(): void
    {
        $this->filesystem
            ->shouldReceive('ensureDirExists')
            ->with(VALET_HOME_PATH . '/Sites', user())
            ->once();

        $this->filesystem
            ->shouldReceive('removeBrokenLinksAt')
            ->with(VALET_HOME_PATH . '/Sites')
            ->once();

        $this->site->pruneLinks();

        $this->assertTrue(true);
    }

    /**
     * @test
     */
    public function itWillGetSiteUrl(): void
    {
        $this->config
            ->shouldReceive('get')
            ->once()
            ->with('domain')
            ->andReturn('test');

        // servedSites
        $this->config
            ->shouldReceive('get')
            ->once()
            ->with('paths', [])
            ->andReturn(['path1']);

        $dummySites = ['test', 'site2'];
        $this->filesystem
            ->shouldReceive('scandir')
            ->once()
            ->with('path1')
            ->andReturn($dummySites);

        foreach ($dummySites as $dummySite) {
            $this->filesystem
            ->shouldReceive('isDir')
            ->once()
            ->with('path1/' . $dummySite)
            ->andReturnTrue();
        }

        $nginxSites = ['proxy1', 'proxy2'];
        $this->filesystem
            ->shouldReceive('scandir')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites')
            ->andReturn($nginxSites);

        foreach ($nginxSites as $nginxSite) {
            $this->filesystem
                ->shouldReceive('realpath')
                ->once()
                ->with(VALET_HOME_PATH . '/Sites/' . $nginxSite)
                ->andReturn('/real/path/' . $nginxSite);
        }

        $output = $this->site->getSiteUrl('test');
        $this->assertSame('test.test', $output);
    }

    /**
     * @test
     */
    public function itResolvesDotToTheServedSiteContainingTheCurrentDirectory(): void
    {
        $this->config->shouldReceive('get')->with('domain')->andReturn('test');
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['shop']);
        $this->filesystem->shouldReceive('realpath')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites/shop')
            ->andReturn((string) getcwd());

        $this->assertSame('shop.test', $this->site->getSiteUrl('.'));
    }

    /**
     * @test
     */
    public function itStripsOnlyTheTrailingTldFromSiteNames(): void
    {
        $this->config->shouldReceive('get')->with('domain')->andReturn('test');
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['my.test.app']);
        $this->filesystem->shouldReceive('realpath')->once()->andReturn('/real/my.test.app');

        $this->assertSame('my.test.app.test', $this->site->getSiteUrl('my.test.app.test'));
    }

    /**
     * @test
     */
    public function itResolvesLinkedSiteUrlWhenBasenameDiffersFromLinkName(): void
    {
        $cwd = (string) getcwd();
        $this->config->shouldReceive('get')->with('domain')->andReturn('test');
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['acceptix']);
        $this->filesystem->shouldReceive('realpath')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites/acceptix')
            ->andReturn($cwd);

        $this->assertSame('acceptix.test', $this->site->getSiteUrl(basename($cwd)));
    }

    /**
     * @test
     */
    public function itThrowsWhenExplicitUnknownSiteDoesNotMatchCurrentDirectoryBasename(): void
    {
        $cwd = (string) getcwd();
        $this->config->shouldReceive('get')->with('domain')->andReturn('test');
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['acceptix']);
        $this->filesystem->shouldReceive('realpath')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites/acceptix')
            ->andReturn($cwd);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The [nonexistent-site] site could not be found in Valet\'s site list.');

        $this->site->getSiteUrl('nonexistent-site');
    }

    /**
     * @test
     */
    public function itResolvesLinkedSitePhpRcVersionWhenBasenameDiffersFromLinkName(): void
    {
        $cwd = (string) getcwd();
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['acceptix']);
        $this->filesystem->shouldReceive('realpath')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites/acceptix')
            ->andReturn($cwd);

        $this->filesystem->shouldReceive('exists')
            ->once()
            ->with($cwd . '/.valetphprc')
            ->andReturnTrue();

        $this->filesystem->shouldReceive('get')
            ->once()
            ->with($cwd . '/.valetphprc')
            ->andReturn("8.4\n");

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')
            ->once()
            ->with('8.4')
            ->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $this->assertSame('8.4', $this->site->phpRcVersion(basename($cwd)));
    }

    /**
     * @test
     */
    public function itResolvesPhpRcVersionForDotInsideServedSite(): void
    {
        $cwd = (string) getcwd();
        $this->config->shouldReceive('get')->once()->with('paths', [])->andReturn([]);

        $this->filesystem->shouldReceive('scandir')->once()->with(VALET_HOME_PATH . '/Sites')->andReturn(['acceptix']);
        $this->filesystem->shouldReceive('realpath')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites/acceptix')
            ->andReturn($cwd);

        $this->filesystem->shouldReceive('exists')
            ->once()
            ->with($cwd . '/.valetphprc')
            ->andReturnTrue();

        $this->filesystem->shouldReceive('get')
            ->once()
            ->with($cwd . '/.valetphprc')
            ->andReturn("8.3\n");

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')
            ->once()
            ->with('8.3')
            ->andReturn('8.3');
        swap(PhpFpm::class, $phpFpm);

        $this->assertSame('8.3', $this->site->phpRcVersion('.'));
    }

    /**
     * @test
     */
    public function itWillGetPhpRcVersion(): void
    {
        // servedSites
        $this->config
            ->shouldReceive('get')
            ->once()
            ->with('paths', [])
            ->andReturn(['path1']);

        $dummySites = ['test', 'site2'];
        $this->filesystem
            ->shouldReceive('scandir')
            ->once()
            ->with('path1')
            ->andReturn($dummySites);

        foreach ($dummySites as $dummySite) {
            $this->filesystem
                ->shouldReceive('isDir')
                ->once()
                ->with('path1/' . $dummySite)
                ->andReturnTrue();
        }

        $nginxSites = ['proxy1', 'proxy2'];
        $this->filesystem
            ->shouldReceive('scandir')
            ->once()
            ->with(VALET_HOME_PATH . '/Sites')
            ->andReturn($nginxSites);

        foreach ($nginxSites as $nginxSite) {
            $this->filesystem
                ->shouldReceive('realpath')
                ->once()
                ->with(VALET_HOME_PATH . '/Sites/' . $nginxSite)
                ->andReturn('/real/path/' . $nginxSite);
        }

        $this->filesystem
            ->shouldReceive('exists')
            ->once()
            ->with('path1/test/.valetphprc')
            ->andReturnTrue();

        $this->filesystem
            ->shouldReceive('get')
            ->once()
            ->with('path1/test/.valetphprc')
            ->andReturn(' 8.2 ');

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')
            ->once()
            ->with('8.2')
            ->andReturn('8.2');
        swap(PhpFpm::class, $phpFpm);

        $version = $this->site->phpRcVersion('test');
        $this->assertSame('8.2', $version);
    }
}
