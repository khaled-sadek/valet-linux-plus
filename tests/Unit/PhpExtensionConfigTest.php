<?php

namespace Valet\Tests\Unit;

use ConsoleComponents\Writer;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use Valet\CommandLine;
use Valet\Filesystem;
use Valet\PhpExtensionConfig;
use Valet\PhpFpm;

class PhpExtensionConfigTest extends PhpUnitTestCase
{
    private CommandLine|MockInterface $cli;
    private Filesystem|MockInterface $files;
    private PhpFpm|MockInterface $phpFpm;
    private PhpExtensionConfig $extensionConfig;

    public function setUp(): void
    {
        parent::setUp();

        $this->cli = Mockery::mock(CommandLine::class);
        $this->files = Mockery::mock(Filesystem::class);
        $this->phpFpm = Mockery::mock(PhpFpm::class);

        $this->extensionConfig = new PhpExtensionConfig(
            $this->cli,
            $this->files,
            $this->phpFpm
        );
    }

    public function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @test
     */
    public function itResolvesSmartPrefixesAndNormalizesExtensionNames(): void
    {
        Writer::fake();

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->twice()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->twice()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
        ]);

        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnFalse();
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_host=127.0.0.1\n"
            . "xdebug.client_port=9003\n"
        )->once()->andReturn('1');

        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-apcu.ini')->once()->andReturnFalse();
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/fpm/conf.d/99-valet-apcu.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "apc.enable_cli=1\n"
            . "apc.enabled=1\n"
        )->once()->andReturn('1');

        $this->phpFpm->shouldReceive('restart')->with('8.4')->twice();

        $this->assertTrue($this->extensionConfig->setConfig('php84-Xdebug', [
            'client_port'        => '9003',
            'xdebug.client_host' => '127.0.0.1',
        ], '8.4'));

        $this->assertTrue($this->extensionConfig->setConfig('apcu', [
            'enabled'        => '1',
            'apc.enable_cli' => '1',
        ], '8.4'));
    }

    public function invalidExtensionNameProvider(): array
    {
        return [
            [''],
            ['   '],
            ['../etc/passwd'],
            ['xdebug/evil'],
            ['xdebug\\evil'],
            ['xdebug space'],
            ['xdebug.ini'],
            ['php84-'],
            ['..'],
        ];
    }

    /**
     * @test
     * @dataProvider invalidExtensionNameProvider
     */
    public function itRejectsInvalidExtensionNames(string $extension): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->extensionConfig->setConfig($extension, ['enabled' => '1'], '8.4');
    }

    public function invalidIniKeyProvider(): array
    {
        return [
            [''],
            ['   '],
            ['bad key'],
            ['key"quote'],
            ["key'quote"],
            ['key;comment'],
            ['key=val'],
            ['.leadingdot'],
            ['trailingdot.'],
            ['double..dot'],
        ];
    }

    /**
     * @test
     * @dataProvider invalidIniKeyProvider
     */
    public function itRejectsInvalidIniKeys(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->extensionConfig->setConfig('xdebug', [$key => '1'], '8.4');
    }

    public function invalidIniValueProvider(): array
    {
        return [
            ["debug\nxdebug.mode=trace"],
            ["debug\rxdebug.mode=trace"],
            ["debug\0null"],
        ];
    }

    /**
     * @test
     * @dataProvider invalidIniValueProvider
     */
    public function itRejectsControlCharactersInIniValues(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->extensionConfig->setConfig('xdebug', ['client_host' => $value], '8.4');
    }

    public function invalidXdebugModeProvider(): array
    {
        return [
            [''],
            ['   '],
            ['unknown'],
            ['debug,bogus'],
            ['debug,'],
            [',debug'],
            ['debug,,trace'],
            ['off,debug'],
            ['debug, off'],
        ];
    }

    /**
     * @test
     * @dataProvider invalidXdebugModeProvider
     */
    public function itRejectsInvalidXdebugModes(string $modes): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->extensionConfig->setXdebugMode($modes, '8.4');
    }

    /**
     * @test
     */
    public function itMergesExistingOverridesAcrossMultipleConfDirsAndSortsKeys(): void
    {
        Writer::fake();

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
            '/etc/php/8.4/cli/conf.d',
        ]);

        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnTrue();
        $this->files->shouldReceive('get')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturn(
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_port=9003\n"
            . "xdebug.mode=off\n"
        );
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_host=127.0.0.1\n"
            . "xdebug.client_port=9003\n"
            . "xdebug.mode=debug,coverage\n"
        )->once()->andReturn('1');

        $this->files->shouldReceive('exists')->with('/etc/php/8.4/cli/conf.d/99-valet-xdebug.ini')->once()->andReturnFalse();
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/cli/conf.d/99-valet-xdebug.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_host=127.0.0.1\n"
            . "xdebug.mode=debug,coverage\n"
        )->once()->andReturn('1');

        $this->phpFpm->shouldReceive('restart')->with('8.4')->once();

        $this->assertTrue($this->extensionConfig->setConfig('xdebug', [
            'mode'        => 'debug, coverage, debug',
            'client_host' => '127.0.0.1',
        ], '8.4'));
    }

    /**
     * @test
     */
    public function itAppliesCuratedPresetsAndRejectsUnknownPresets(): void
    {
        Writer::fake();

        $presets = $this->extensionConfig->presets();
        $this->assertArrayHasKey('xdebug', $presets);
        $this->assertArrayHasKey('opcache', $presets);
        $this->assertArrayHasKey('pcov', $presets);
        $this->assertArrayHasKey('apcu', $presets);
        $this->assertArrayHasKey('imagick', $presets);
        $this->assertArrayHasKey('redis', $presets);

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
        ]);
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-opcache.ini')->once()->andReturnFalse();
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/fpm/conf.d/99-valet-opcache.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "opcache.enable=1\n"
            . "opcache.enable_cli=0\n"
            . "opcache.revalidate_freq=0\n"
            . "opcache.validate_timestamps=1\n"
        )->once()->andReturn('1');
        $this->phpFpm->shouldReceive('restart')->with('8.4')->once();

        $this->assertTrue($this->extensionConfig->applyPreset('opcache', 'dev', '8.4'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Available presets: dev, prod, off');
        $this->extensionConfig->applyPreset('opcache', 'nonexistent', '8.4');
    }

    /**
     * @test
     */
    public function itResetsConfigAndRestartsFpmOnlyWhenFilesWereRemoved(): void
    {
        Writer::fake();

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->twice()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->twice()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
            '/etc/php/8.4/cli/conf.d',
        ]);

        // First call: one file exists, one does not -> unlink & restart
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnTrue();
        $this->files->shouldReceive('unlink')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once();
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/cli/conf.d/99-valet-xdebug.ini')->once()->andReturnFalse();
        $this->phpFpm->shouldReceive('restart')->with('8.4')->once();

        $this->assertTrue($this->extensionConfig->resetConfig('xdebug', '8.4'));

        // Second call: neither exists -> no restart
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnFalse();
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/cli/conf.d/99-valet-xdebug.ini')->once()->andReturnFalse();

        $this->assertFalse($this->extensionConfig->resetConfig('xdebug', '8.4'));
    }

    /**
     * @test
     */
    public function itReadsEffectiveIniValuesAndValetOverridesForNormalAndZendExtensions(): void
    {
        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
        ]);
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-opcache.ini')->once()->andReturnTrue();
        $this->files->shouldReceive('get')->with('/etc/php/8.4/fpm/conf.d/99-valet-opcache.ini')->once()->andReturn(
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "opcache.revalidate_freq=0\n"
            . "opcache.validate_timestamps=1\n"
        );

        $this->phpFpm->shouldReceive('getPhpExecutablePath')->with('8.4')->once()->andReturn('/usr/bin/php8.4');
        $this->files->shouldReceive('exists')->with('/usr/bin/php8.4')->once()->andReturnTrue();
        $this->cli->shouldReceive('run')
            ->withArgs(function (string $command): bool {
                return str_starts_with($command, "'/usr/bin/php8.4' -r ")
                    && str_contains($command, 'ini_get_all')
                    && str_contains($command, 'opcache.');
            })
            ->once()
            ->andReturn((string) json_encode([
                'opcache.enable'              => '1',
                'opcache.revalidate_freq'     => '0',
                'opcache.validate_timestamps' => '1',
            ]));

        $config = $this->extensionConfig->getConfig('opcache', '8.4');

        $this->assertSame('opcache', $config['extension']);
        $this->assertSame('8.4', $config['php_version']);
        $this->assertSame(['/etc/php/8.4/fpm/conf.d/99-valet-opcache.ini'], $config['override_files']);
        $this->assertSame([
            'opcache.revalidate_freq'     => '0',
            'opcache.validate_timestamps' => '1',
        ], $config['overrides']);
        $this->assertSame([
            'opcache.enable'              => '1',
            'opcache.revalidate_freq'     => '0',
            'opcache.validate_timestamps' => '1',
        ], $config['effective']);
        $this->assertSame([
            'opcache.enable' => ['effective' => '1', 'override' => null],
            'opcache.revalidate_freq' => ['effective' => '0', 'override' => '0'],
            'opcache.validate_timestamps' => ['effective' => '1', 'override' => '1'],
        ], $config['directives']);
    }

    /**
     * @test
     */
    public function itSetsXdebugModePreservingOtherOverridesAndWarnsWhenDisabled(): void
    {
        Writer::fake();

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('extensionStatus')->with('xdebug', '8.4')->once()->andReturn([
            'extension'   => 'xdebug',
            'php_version' => '8.4',
            'status'      => 'Disabled',
            'installed'   => true,
            'enabled'     => false,
            'package'     => 'php8.4-xdebug',
        ]);
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
        ]);
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnTrue();
        $this->files->shouldReceive('get')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturn(
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_port=9003\n"
            . "xdebug.mode=off\n"
        );
        $this->files->shouldReceive('put')->with(
            '/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini',
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.client_port=9003\n"
            . "xdebug.mode=debug,trace\n"
        )->once()->andReturn('1');
        $this->phpFpm->shouldReceive('restart')->with('8.4')->once();

        $this->assertTrue($this->extensionConfig->setXdebugMode('debug, trace, debug', '8.4'));
        $this->assertStringContainsString(
            'Extension [xdebug] is not currently enabled for PHP [8.4].',
            Writer::output()->fetch()
        );
    }

    /**
     * @test
     */
    public function itReturnsXdebugStatusWithEffectiveAndOverrideValues(): void
    {
        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('extensionStatus')->with('xdebug', '8.4')->once()->andReturn([
            'extension'   => 'xdebug',
            'php_version' => '8.4',
            'status'      => 'Enabled',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'php8.4-xdebug',
        ]);
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn([
            '/etc/php/8.4/fpm/conf.d',
        ]);
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturnTrue();
        $this->files->shouldReceive('get')->with('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini')->once()->andReturn(
            PhpExtensionConfig::MANAGED_HEADER . "\n"
            . "xdebug.mode=debug\n"
        );
        $this->phpFpm->shouldReceive('getPhpExecutablePath')->with('8.4')->once()->andReturn('/usr/bin/php8.4');
        $this->files->shouldReceive('exists')->with('/usr/bin/php8.4')->once()->andReturnTrue();
        $this->cli->shouldReceive('run')->once()->andReturn((string) json_encode([
            'xdebug.mode'               => 'debug',
            'xdebug.client_host'        => '127.0.0.1',
            'xdebug.client_port'        => '9003',
            'xdebug.start_with_request' => 'yes',
        ]));

        $status = $this->extensionConfig->xdebugStatus('8.4');

        $this->assertSame([
            'php_version'        => '8.4',
            'enabled'            => true,
            'mode'               => 'debug',
            'client_host'        => '127.0.0.1',
            'client_port'        => '9003',
            'start_with_request' => 'yes',
            'override_files'     => ['/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini'],
        ], $status);
    }

    /**
     * @test
     */
    public function itAppliesAllCuratedExtensionPresets(): void
    {
        Writer::fake();

        $presets = $this->extensionConfig->presets();
        $this->assertSame(['off', 'debug', 'coverage', 'develop', 'profile', 'trace'], array_keys($presets['xdebug']));
        $this->assertSame(['dev', 'prod', 'off'], array_keys($presets['opcache']));
        $this->assertSame(['on', 'off'], array_keys($presets['pcov']));
        $this->assertSame(['dev', 'off'], array_keys($presets['apcu']));
        $this->assertSame(['default'], array_keys($presets['imagick']));
        $this->assertSame(['default'], array_keys($presets['redis']));

        $cases = [
            ['xdebug', 'debug', "xdebug.client_host=127.0.0.1\nxdebug.client_port=9003\nxdebug.mode=debug\nxdebug.start_with_request=yes\n"],
            ['pcov', 'on', "pcov.enabled=1\n"],
            ['apcu', 'dev', "apc.enable_cli=1\napc.enabled=1\napc.shm_size=64M\n"],
            ['imagick', 'default', "imagick.skip_version_check=1\n"],
            ['redis', 'default', "redis.arrays.consistent=1\n"],
        ];

        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->times(count($cases))->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->times(count($cases))->andReturn(['/etc/php/8.4/fpm/conf.d']);
        $this->phpFpm->shouldReceive('restart')->with('8.4')->times(count($cases));

        foreach ($cases as [$ext, $preset, $body]) {
            $path = '/etc/php/8.4/fpm/conf.d/99-valet-' . $ext . '.ini';
            $this->files->shouldReceive('exists')->with($path)->once()->andReturnFalse();
            $this->files->shouldReceive('put')->with($path, PhpExtensionConfig::MANAGED_HEADER . "\n" . $body)->once()->andReturn('1');

            $this->assertTrue($this->extensionConfig->applyPreset($ext, $preset, '8.4'));
        }
    }

    /**
     * @test
     */
    public function itNormalizesNestedGlobalAndLocalIniValuesAndReturnsEmptyOverridesWhenUnconfigured(): void
    {
        $this->phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $this->phpFpm->shouldReceive('confDirsForVersion')->with('8.4')->once()->andReturn(['/etc/php/8.4/fpm/conf.d']);
        $this->files->shouldReceive('exists')->with('/etc/php/8.4/fpm/conf.d/99-valet-redis.ini')->once()->andReturnFalse();

        $this->phpFpm->shouldReceive('getPhpExecutablePath')->with('8.4')->once()->andReturn('/usr/bin/php8.4');
        $this->files->shouldReceive('exists')->with('/usr/bin/php8.4')->once()->andReturnTrue();
        $this->cli->shouldReceive('run')->once()->andReturn((string) json_encode([
            'redis.arrays.consistent' => ['global_value' => '0', 'local_value' => '1'],
        ]));

        $config = $this->extensionConfig->getConfig('redis', '8.4');

        $this->assertSame([], $config['override_files']);
        $this->assertSame([], $config['overrides']);
        $this->assertSame(['redis.arrays.consistent' => '1'], $config['effective']);
    }
}
