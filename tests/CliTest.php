<?php

namespace Valet\Tests;

use ConsoleComponents\Writer;
use DomainException;
use Mockery;
use Symfony\Component\Console\Output\BufferedOutput;
use Valet\Configuration;
use Valet\DnsMasq;
use Valet\Facades\Configuration as ConfigurationFacade;
use Valet\Filesystem;
use Valet\Mysql;
use Valet\Nginx;
use Valet\Ngrok;
use Valet\PhpExtensionConfig;
use Valet\PhpFpm;
use Valet\Site;
use Valet\SiteIsolate;
use Valet\SiteLink;
use Valet\SiteProxy;
use Valet\SiteSecure;

use function Valet\swap;

class CliTest extends TestCase
{
    /**
     * @test
     */
    public function itWillReadDomainFromConfig(): void
    {
        Writer::fake();
        $this->tester->run(['command' => 'domain']);

        $this->tester->assertCommandIsSuccessful();
        $domain = ConfigurationFacade::get('domain');

        $this->assertSame('test', $domain);

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('Your current Valet domain is [test]', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillSetDomainInConfig(): void
    {
        Writer::fake();
        $dnsmasq = Mockery::mock(DnsMasq::class);
        $dnsmasq->shouldReceive('updateDomain')->once()->with('localhost');
        swap(DnsMasq::class, $dnsmasq);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('get')->with('domain')->andReturn('test')->once();
        $config->shouldReceive('set')->with('domain', 'localhost')->once();
        swap(Configuration::class, $config);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('reSecureForNewDomain')->with('test', 'localhost')->once();
        swap(SiteSecure::class, $siteSecure);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('restart')->withNoArgs()->once();
        swap(PhpFpm::class, $phpFpm);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'domain', 'domain' => 'localhost']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('Your Valet domain has been updated to [localhost]', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillReadNginxPortFromConfig(): void
    {
        Writer::fake();

        $this->tester->run(['command' => 'port']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Current Nginx port (HTTP): 80', $content);
        $this->assertStringContainsString('Current Nginx port (HTTPS): 443', $content);
    }

    public function nginxPortDataProvider(): array
    {
        return [
            [8443, true, 'https_port', 'Your Nginx HTTPS port has been updated to [8443]'],
            [88, false, 'port', 'Your Nginx HTTP port has been updated to [88]'],
        ];
    }

    /**
     * @test
     * @dataProvider nginxPortDataProvider
     */
    public function itWillUpdateNginxPortSuccessfully(
        int $port,
        bool $isHttps,
        string $updateKey,
        string $expectedOutput
    ): void {
        Writer::fake();

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();

        if ($isHttps === false) {
            $nginx->shouldReceive('updatePort')->with($port)->once();
        }

        swap(Nginx::class, $nginx);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('set')->with($updateKey, $port)->once();
        swap(Configuration::class, $config);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('regenerateSecuredSitesConfig')->withNoArgs()->once();
        swap(SiteSecure::class, $siteSecure);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('restart')->withNoArgs()->once();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'port', 'port' => $port, '--https' => $isHttps]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString($expectedOutput, $output->fetch());
    }

    /**
     * @test
     */
    public function itWillValidateWhichCommand(): void
    {
        Writer::fake();

        $this->tester->run(['command' => 'which']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('This site is served by [Valet\Drivers\BasicValetDriver]', $output->fetch());
    }

    public function parkedDirectoryProvider(): array
    {
        return [
            ['/test/directory', '/test/directory'],
            [null, getcwd()],
        ];
    }

    /**
     * @test
     * @dataProvider parkedDirectoryProvider
     */
    public function itWillParkDirectoryToConfig(?string $directory, string $expectedDirectory): void
    {
        Writer::fake();

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('addPath')->with($expectedDirectory)->once();
        swap(Configuration::class, $config);

        $this->tester->run(['command' => 'park', 'path' => $directory]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            \sprintf('The [%s] directory has been added to Valet\'s paths.', $expectedDirectory),
            $output->fetch()
        );
    }

    public function directoryProvider(): array
    {
        return [
            [null, 'No paths have been registered.'],
            ['/test/directory', '/test/directory'],
        ];
    }

    /**
     * @test
     * @dataProvider directoryProvider
     */
    public function itWillReadParkedDirectories(?string $path, string $expectedMessage): void
    {
        Writer::fake();

        if ($path !== null) {
            ConfigurationFacade::addPath($path);
        }

        $this->tester->run(['command' => 'paths']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     * @dataProvider parkedDirectoryProvider
     */
    public function itWillForgetParkedDirectory(?string $directory, string $expectedDirectory): void
    {
        Writer::fake();

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('removePath')->with($expectedDirectory)->once();
        swap(Configuration::class, $config);

        $this->tester->run(['command' => 'forget', 'path' => $directory]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            \sprintf('The [%s] directory has been removed from Valet\'s paths.', $expectedDirectory),
            $output->fetch()
        );
    }

    public function nginxProxyDataProvider(): array
    {
        return [
            [
                'mails',
                'http://localhost:8045',
                true,
                'mails.test',
                'Valet will now proxy [https://mails.test] traffic to [http://localhost:8045]'
            ],
            [
                'withtld.test',
                'http://localhost:8045',
                true,
                'withtld.test',
                'Valet will now proxy [https://withtld.test] traffic to [http://localhost:8045]'
            ],
            [
                'mails',
                'http://localhost:8045',
                false,
                'mails.test',
                'Valet will now proxy [http://mails.test] traffic to [http://localhost:8045]'
            ]
        ];
    }

    /**
     * @test
     * @dataProvider nginxProxyDataProvider
     */
    public function itWillCreateNginxProxy(
        string $domain,
        string $host,
        bool $isSecure,
        string $expectedDomain,
        string $expectedMessage
    ): void {
        Writer::fake();

        $siteProxy = Mockery::mock(SiteProxy::class);
        $siteProxy->shouldReceive('proxyCreate')->with($expectedDomain, $host, $isSecure)->once();
        swap(SiteProxy::class, $siteProxy);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'proxy', 'domain' => $domain, 'host' => $host, '--secure' => $isSecure]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function invalidProxyDataProvider(): array
    {
        return [
            [
                [
                    'domain' => null,
                ],
                'Please provide domain'
            ],
            [
                [
                    'host' => null,
                ],
                'Please provide host'
            ],
            [
                [
                    'host' => 'invalid-url',
                ],
                '"invalid-url" is not a valid URL'
            ],
        ];
    }

    /**
     * @test
     * @dataProvider invalidProxyDataProvider
     */
    public function itWillFailToProxyDomainWhenValidParametersNotAvailable(
        array $overrides,
        string $expectedMessage
    ): void {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'mails';
        $host = array_key_exists('host', $overrides) ? $overrides['host'] : 'http://127.0.0.1:8025';

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('proxyDelete')->never();
        swap(Site::class, $site);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->never();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'proxy', 'domain' => $domain, 'host' => $host]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function nginxUnproxyDataProvider(): array
    {
        return [
            [
                'mails',
                'mails.test',
                'Valet will no longer proxy [mails.test]'
            ],
            [
                'withtld.test',
                'withtld.test',
                'Valet will no longer proxy [withtld.test]'
            ]
        ];
    }

    /**
     * @test
     * @dataProvider nginxUnproxyDataProvider
     */
    public function itWillRemoveNginxProxy(string $domain, string $expectedDomain, string $expectedMessage): void
    {
        Writer::fake();

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('unsecure')->with($expectedDomain)->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unproxy', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function invalidUnproxyDataProvider(): array
    {
        return [
            [
                [
                    'domain' => null,
                ],
                'Please provide domain'
            ],
        ];
    }

    /**
     * @test
     * @dataProvider invalidUnproxyDataProvider
     */
    public function itWillFailToUnproxyDomainWhenValidParametersNotAvailable(
        array $overrides,
        string $expectedMessage
    ): void {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'mails';

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('proxyDelete')->never();
        swap(Site::class, $site);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->never();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unproxy', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillListProxies(): void
    {
        Writer::fake();

        $siteProxies = Mockery::mock(SiteProxy::class);
        $siteProxies->shouldReceive('proxies')->withNoArgs()->once()->andReturn(collect([
            [
                'url'     => 'https://mails.localhost',
                'secured' => '✓',
                'path'    => 'http://127.0.0.1:8045',
            ],
            [
                'url'     => 'http://docker-host.localhost',
                'secured' => '✕',
                'path'    => 'http://127.0.0.1:8888',
            ],
        ]));
        swap(SiteProxy::class, $siteProxies);

        $this->tester->run(['command' => 'proxies']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'https://mails.localhost      | ✓   | http://127.0.0.1:8045',
            $content
        );
        $this->assertStringContainsString(
            'http://docker-host.localhost | ✕   | http://127.0.0.1:8888',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillLinkCwdToNginx(): void
    {
        Writer::fake();

        $currentDirectory = getcwd();
        $domainName = basename($currentDirectory);

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('link')
            ->with($currentDirectory, $domainName)
            ->once()
            ->andReturn('direct-path');
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'link']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'A [' . $domainName . '] symbolic link has been created in [direct-path]',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillUnlinkCwdToNginx(): void
    {
        Writer::fake();

        $domainName = basename(getcwd());

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('unlink')->with($domainName)->once();
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'unlink']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'The [' . $domainName . '] symbolic link has been removed',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListLinks(): void
    {
        Writer::fake();

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('links')->withNoArgs()->once()->andReturn(collect([
            [
                'url'        => 'http://scripts.test',
                'secured'    => '✕',
                'path'       => '/test/path',
            ],
        ]));
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'links']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'http://scripts.test | ✕   | /test/path',
            $content
        );
    }

    public function secureNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'test-domain',
                ],
                'The [test-domain.test] site has been secured with a fresh TLS certificate',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider secureNginxDomainProvider
     */
    public function itWillSecureNginxDomain(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('secure')->with($domain . '.test')->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'secure', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function unsecureNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'test-domain',
                ],
                'The [test-domain.test] site will now serve traffic over HTTP',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider unsecureNginxDomainProvider
     */
    public function itWillUnsecureNginxDomain(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('unsecure')->with($domain . '.test', true)->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unsecure', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function securedNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'domain-1',
                ],
                'domain-1.test is secured',
            ],
            [
                [
                    'domain' => null,
                ],
                'valet-linux-plus.test is secured',
            ],
            [
                [
                    'domain' => 'unsecure-domain.test',
                ],
                'unsecure-domain.test is not secured',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider securedNginxDomainProvider
     */
    public function itWillListSecuredNginxDomains(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecured = Mockery::mock(SiteSecure::class);
        $siteSecured->shouldReceive('secured')->withNoArgs()->once()->andReturn(collect([
            'domain-1.test',
            'domain-2.test',
            'valet-linux-plus.test',
        ]));
        swap(SiteSecure::class, $siteSecured);

        $this->tester->run(['command' => 'secured', 'site' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillChangePhpVersion(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.2')->andReturn('8.2');
        $phpFpm->shouldReceive('validateVersion')->with('8.2')->andReturnTrue();
        $phpFpm->shouldReceive('switchVersion')->with('8.2', true, false)->once();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'use', 'preferredVersion' => '8.2', '--update-cli' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            'PHP version successfully changed to [8.2]',
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillHandleInvalidPhpVersion(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('7.2')->andReturn('7.2');
        $phpFpm->shouldReceive('validateVersion')->with('7.2')->andReturnFalse();
        $phpFpm->shouldReceive('switchVersion')->never();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'use', 'preferredVersion' => '7.2', '--update-cli' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'Invalid version [7.2] used. Supported versions are: 8.2, 8.3',
            $content
        );
        $this->assertStringContainsString(
            \sprintf(
                'You can still use any version from [%s] list using `valet isolate` command',
                '7.0, 7.1, 7.2, 7.3, 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6',
            ),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListDatabases(): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('getDatabases')->withNoArgs()->andReturn([['database1'], ['database2']]);
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:list']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'database1',
            $content
        );
        $this->assertStringContainsString(
            'database2',
            $content
        );
    }

    public function databaseNamesProvider(): array
    {
        return [
            [
                'database1',
                'database1',
            ],
            [
                null,
                basename((string)getcwd())
            ]
        ];
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillCreateDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('createDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:create', 'databaseName' => $databaseName]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] created successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillDropDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('dropDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:drop', 'databaseName' => $databaseName, '-y' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] dropped successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillResetDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('dropDatabase')->with($expectedDatabaseName)->andReturnTrue();
        $mysql->shouldReceive('createDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:reset', 'databaseName' => $databaseName, '-y' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] reset successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillImportDatabase(): void
    {
        Writer::fake();

        $databaseName = 'database1';
        $dumpFilePath = '/path/to/sql-file';
        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('importDatabase')->with($dumpFilePath, $databaseName);
        swap(Mysql::class, $mysql);

        $fileSystem = Mockery::mock(Filesystem::class);
        $fileSystem->shouldReceive('exists')->with($dumpFilePath)->andReturnTrue();
        swap(Filesystem::class, $fileSystem);

        $this->tester->run(['command' => 'db:import', 'databaseName' => $databaseName, 'dumpFile' => $dumpFilePath]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'Importing database...',
            $content
        );
        $this->assertStringContainsString(
            \sprintf('Database [%s] imported successfully', $databaseName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillExportDatabase(): void
    {
        Writer::fake();

        $databaseName = 'database1';
        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('exportDatabase')->with($databaseName, true)->andReturn([
            'database' => $databaseName,
            'filename' => 'database1.sql',
        ]);
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:export', 'databaseName' => $databaseName, '--sql' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] exported into file database1.sql', $databaseName),
            $content
        );
    }

    public function isolateDirectoryDataProvider(): array
    {
        return [
            [
                '7.4',
                'info.test',
                'info.test',
                true,
            ],
            [
                '7.4',
                null,
                basename((string)getcwd()),
                true,
            ],
        ];
    }

    /**
     * @test
     * @dataProvider isolateDirectoryDataProvider
     */
    public function itWillIsolatePhpVersion(
        string $phpVersion,
        ?string $siteName,
        string $expectedSiteName,
        bool $isSecure
    ): void {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolateDirectory')
            ->with($expectedSiteName, $phpVersion, $isSecure)
            ->once()
            ->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $arguments = [
            'phpVersion' => $phpVersion,
            '--secure'   => $isSecure
        ];
        if ($siteName) {
            $arguments['--site'] = $siteName;
        }

        $this->tester->run([
            'command'    => 'isolate',
            ...$arguments
        ]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('The site [%s] is now using %s.', $expectedSiteName, $phpVersion),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillFailWhenRequireArgumentIsNotAvailable(): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolateDirectory')->never();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolate']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('Please select version to isolate'),
            $content
        );
    }

    public function unIsolateDirectoryDataProvider(): array
    {
        return [
            [
                'info.test',
                'info.test',
            ],
            [
                null,
                basename((string)getcwd()),
            ],
        ];
    }

    /**
     * @test
     * @dataProvider unIsolateDirectoryDataProvider
     */
    public function itWillUnIsolateDirectory(?string $domainName, string $expectedDomainName): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('unIsolateDirectory')->with($expectedDomainName)->once()->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $arguments = [];
        if ($domainName) {
            $arguments['--site'] = $domainName;
        }
        $this->tester->run(['command' => 'unisolate', ...$arguments]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('The site [%s] is now using the default PHP version.', $expectedDomainName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListIsolatedDirectories(): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedDirectories')
            ->withNoArgs()
            ->andReturn(
                collect([
                    [
                        'url'     => 'fpm-site.test',
                        'secured'     => '✓',
                        'version' => '7.2',
                    ],
                    [
                        'url'     => 'second.test',
                        'secured'     => '✕',
                        'version' => '8.1'
                    ]
                ])
            )->once();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolated']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('fpm-site.test | ✓   | 7.2', $content);
        $this->assertStringContainsString('second.test   | ✕   | 8.1', $content);
    }

    /**
     * @test
     */
    public function itWillStoreNgrokAuthToken(): void
    {
        Writer::fake();

        $ngrok = Mockery::mock(Ngrok::class);
        $ngrok->shouldReceive('setAuthToken')
            ->with('auth-token')->once();
        swap(Ngrok::class, $ngrok);

        $this->tester->run(['command' => 'ngrok-auth', 'authtoken' => 'auth-token']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Ngrok authentication token set', $content);
    }

    /**
     * @test
     */
    public function itWillThrowErrorWhenTokenNotProvided(): void
    {
        Writer::fake();

        $ngrok = Mockery::mock(Ngrok::class);
        $ngrok->shouldReceive('setAuthToken')->never();
        swap(Ngrok::class, $ngrok);

        $this->tester->run(['command' => 'ngrok-auth']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Please provide ngrok auth token', $content);
    }

    /**
     * @test
     */
    public function itWillListLoadedExtensions(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getCurrentVersion')->never();
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        $phpFpm->shouldReceive('loadedExtensions')->with('8.4')->once()->andReturn(['bcmath', 'curl']);
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:list', '--phpVersion' => '8.4']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $content = $output->fetch();
        $this->assertStringContainsString('Loaded Extensions (PHP 8.4)', $content);
        $this->assertStringContainsString('bcmath', $content);
        $this->assertStringContainsString('curl', $content);
    }

    /**
     * @test
     */
    public function itWillShowExtensionStatusTable(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getCurrentVersion')->never();
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.5')->once()->andReturn('8.5');
        $phpFpm->shouldReceive('extensionStatus')->with('imagick', '8.5')->once()->andReturn([
            'extension'   => 'imagick',
            'php_version' => '8.5',
            'status'      => 'Enabled',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'php85-imagick',
        ]);
        $phpFpm->shouldReceive('extensionStatus')->with('xdebug', '8.5')->once()->andReturn([
            'extension'   => 'xdebug',
            'php_version' => '8.5',
            'status'      => 'Disabled',
            'installed'   => true,
            'enabled'     => false,
            'package'     => 'php85-xdebug',
        ]);
        $phpFpm->shouldReceive('extensionStatus')->with('opcache', '8.5')->once()->andReturn([
            'extension'   => 'opcache',
            'php_version' => '8.5',
            'status'      => 'Enabled (Core)',
            'installed'   => true,
            'enabled'     => true,
            'package'     => 'Built-in',
        ]);
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:status', 'extensions' => ['imagick', 'xdebug', 'opcache'], '--phpVersion' => '8.5']);
        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $content = $output->fetch();
        $this->assertStringContainsString('Extension', $content);
        $this->assertStringContainsString('imagick', $content);
        $this->assertStringContainsString('php85-imagick', $content);
        $this->assertStringContainsString('Disabled', $content);
        $this->assertStringContainsString('Enabled (Core)', $content);
        $this->assertStringContainsString('Built-in', $content);
    }

    /**
     * @test
     */
    public function itWillEnableAndInstallExtensionsAndRestartFpmOnce(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->twice()->andReturn('8.4');
        $phpFpm->shouldReceive('enableExtension')->with('exif', '8.4', false)->twice()->andReturnTrue();
        $phpFpm->shouldReceive('enableExtension')->with('redis', '8.4', false)->twice()->andReturnTrue();
        $phpFpm->shouldReceive('restart')->with('8.4')->twice();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:enable', 'extensions' => ['exif', 'redis'], '--phpVersion' => '8.4']);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run(['command' => 'ext:install', 'extensions' => ['exif', 'redis'], '--phpVersion' => '8.4']);
        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillDisableExtensionsAndSkipRestartWhenNoneDisabled(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getCurrentVersion')->twice()->andReturn('8.5');
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.5')->twice()->andReturn('8.5');
        $phpFpm->shouldReceive('disableExtension')->with('xdebug', '8.5', false)->once()->andReturnTrue();
        $phpFpm->shouldReceive('disableExtension')->with('opcache', '8.5', false)->once()->andReturnFalse();
        $phpFpm->shouldReceive('restart')->with('8.5')->once();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:disable', 'extensions' => ['xdebug']]);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run(['command' => 'ext:disable', 'extensions' => ['opcache']]);
        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillValidateExtensionCommandArgumentsAndPhpVersion(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('invalid')->times(3)->andReturn('');
        $phpFpm->shouldReceive('loadedExtensions')->never();
        $phpFpm->shouldReceive('extensionStatus')->never();
        $phpFpm->shouldReceive('enableExtension')->never();
        $phpFpm->shouldReceive('disableExtension')->never();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:enable']);
        $this->tester->run(['command' => 'ext:status']);
        $this->assertStringContainsString('Please provide at least one PHP extension name.', Writer::output()->fetch());

        $this->tester->run(['command' => 'ext:list', '--phpVersion' => 'invalid']);
        $this->tester->run(['command' => 'ext:status', 'extensions' => ['imagick'], '--phpVersion' => 'invalid']);
        $this->tester->run(['command' => 'ext:disable', 'extensions' => ['xdebug'], '--phpVersion' => 'invalid']);
        $this->assertStringContainsString('Invalid PHP version [invalid] specified.', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itUsesIsolatedSitePhpVersionForExtCommandsWhenInIsolatedDirectory(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('getSiteUrl')->with('.')->times(4)->andReturn('app.test');
        $site->shouldReceive('phpRcVersion')->never();
        swap(Site::class, $site);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with('app.test')->times(4)->andReturn('8.4');
        swap(SiteIsolate::class, $siteIsolate);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getCurrentVersion')->never();
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->times(4)->andReturn('8.4');
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.5')->once()->andReturn('8.5');
        $phpFpm->shouldReceive('loadedExtensions')->with('8.4')->once()->andReturn(['bcmath', 'curl']);
        $phpFpm->shouldReceive('loadedExtensions')->with('8.5')->once()->andReturn(['zip']);
        $phpFpm->shouldReceive('extensionStatus')->with('imagick', '8.4')->once()->andReturn([
            'extension'   => 'imagick',
            'php_version' => '8.4',
            'status'      => 'Not Installed',
            'installed'   => false,
            'enabled'     => false,
            'package'     => 'php84-imagick',
        ]);
        $phpFpm->shouldReceive('enableExtension')->with('exif', '8.4', false)->once()->andReturnTrue();
        $phpFpm->shouldReceive('disableExtension')->with('xdebug', '8.4', false)->once()->andReturnTrue();
        $phpFpm->shouldReceive('restart')->with('8.4')->twice();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:list']);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run(['command' => 'ext:status', 'extensions' => ['imagick']]);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run(['command' => 'ext:enable', 'extensions' => ['exif']]);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run(['command' => 'ext:disable', 'extensions' => ['xdebug']]);
        $this->tester->assertCommandIsSuccessful();

        // Explicit --phpVersion overrides directory isolation.
        $this->tester->run(['command' => 'ext:list', '--phpVersion' => '8.5']);
        $this->tester->assertCommandIsSuccessful();

        $content = Writer::output()->fetch();
        $this->assertStringContainsString('Loaded Extensions (PHP 8.4)', $content);
        $this->assertStringContainsString('Not Installed', $content);
        $this->assertStringContainsString('Loaded Extensions (PHP 8.5)', $content);
    }

    /**
     * @test
     */
    public function itFallsBackToValetPhpRcForExtCommandsWhenSiteIsNotIsolated(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('getSiteUrl')->with('.')->once()->andReturn('app.test');
        $site->shouldReceive('phpRcVersion')->with('.')->once()->andReturn('8.3');
        swap(Site::class, $site);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with('app.test')->once()->andReturnNull();
        swap(SiteIsolate::class, $siteIsolate);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getCurrentVersion')->never();
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.3')->once()->andReturn('8.3');
        $phpFpm->shouldReceive('loadedExtensions')->with('8.3')->once()->andReturn(['curl']);
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'ext:list']);
        $this->tester->assertCommandIsSuccessful();

        $this->assertStringContainsString('Loaded Extensions (PHP 8.3)', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itResolvesWhichPhpUsingCurrentSiteIsolationAndFallback(): void
    {
        $site = Mockery::mock(Site::class);
        $site->shouldReceive('getSiteUrl')->with('.')->once()->andReturn('acceptix.test');
        $site->shouldReceive('getSiteUrl')->with('.')->once()->andThrow(new DomainException('Not found'));
        $site->shouldReceive('phpRcVersion')->with('explicit-site')->once()->andReturn('8.3');
        $site->shouldReceive('phpRcVersion')->with(basename((string) getcwd()))->once()->andReturnNull();
        swap(Site::class, $site);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with('acceptix.test')->once()->andReturn('8.4');
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with(basename((string) getcwd()) . '.test')->once()->andReturnNull();
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with('explicit-site.test')->once()->andReturnNull();
        swap(SiteIsolate::class, $siteIsolate);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('getPhpExecutablePath')->with('8.4')->once()->andReturn('/usr/bin/php84');
        $phpFpm->shouldReceive('getPhpExecutablePath')->with(null)->once()->andReturn('/usr/bin/php85');
        $phpFpm->shouldReceive('getPhpExecutablePath')->with('8.3')->once()->andReturn('/usr/bin/php83');
        swap(PhpFpm::class, $phpFpm);

        ob_start();
        $this->tester->run(['command' => 'which-php']);
        $out1 = ob_get_clean();
        $this->assertSame('/usr/bin/php84', $out1);

        ob_start();
        $this->tester->run(['command' => 'which-php']);
        $out2 = ob_get_clean();
        $this->assertSame('/usr/bin/php85', $out2);

        ob_start();
        $this->tester->run(['command' => 'which-php', 'site' => 'explicit-site']);
        $out3 = ob_get_clean();
        $this->assertSame('/usr/bin/php83', $out3);
    }

    /**
     * @test
     */
    public function itWillInspectExtensionConfigAndListPresets(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $extensionConfig = Mockery::mock(PhpExtensionConfig::class);
        $extensionConfig->shouldReceive('getConfig')->with('xdebug', '8.4')->once()->andReturn([
            'extension'      => 'xdebug',
            'php_version'    => '8.4',
            'override_files' => ['/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini'],
            'overrides'      => ['xdebug.mode' => 'debug'],
            'effective'      => ['xdebug.mode' => 'debug', 'xdebug.client_port' => '9003'],
            'directives'     => [
                'xdebug.client_port' => ['effective' => '9003', 'override' => null],
                'xdebug.mode'        => ['effective' => 'debug', 'override' => 'debug'],
            ],
        ]);
        $extensionConfig->shouldReceive('presets')->with('xdebug')->once()->andReturn([
            'off'   => ['xdebug.mode' => 'off'],
            'debug' => ['xdebug.mode' => 'debug'],
        ]);
        swap(PhpExtensionConfig::class, $extensionConfig);

        $this->tester->run(['command' => 'ext:config', 'extension' => 'xdebug', '--phpVersion' => '8.4']);
        $this->tester->assertCommandIsSuccessful();

        $content = Writer::output()->fetch();
        $this->assertStringContainsString('Directive', $content);
        $this->assertStringContainsString('Effective', $content);
        $this->assertStringContainsString('Valet Override', $content);
        $this->assertStringContainsString('xdebug.client_port', $content);
        $this->assertStringContainsString('9003', $content);
        $this->assertStringContainsString('Available presets (--preset=): off, debug', $content);
    }

    /**
     * @test
     */
    public function itWillSetExtensionConfigWithPresetAndExplicitOverrides(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->twice()->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $extensionConfig = Mockery::mock(PhpExtensionConfig::class);
        $extensionConfig->shouldReceive('applyPreset')
            ->with('xdebug', 'debug', '8.4', true, ['client_port' => '9004'])
            ->once()
            ->andReturnTrue();
        $extensionConfig->shouldReceive('setConfig')
            ->with('opcache', ['memory_consumption' => '512'], '8.4')
            ->once()
            ->andReturnTrue();
        swap(PhpExtensionConfig::class, $extensionConfig);

        $this->tester->run([
            'command'      => 'ext:config',
            'extension'    => 'xdebug',
            'settings'     => ['client_port=9004'],
            '--preset'     => 'debug',
            '--phpVersion' => '8.4',
        ]);
        $this->tester->assertCommandIsSuccessful();

        $this->tester->run([
            'command'      => 'ext:config',
            'extension'    => 'opcache',
            'settings'     => ['memory_consumption=512'],
            '--phpVersion' => '8.4',
        ]);
        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillRejectMalformedSettingInExtConfig(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $extensionConfig = Mockery::mock(PhpExtensionConfig::class);
        $extensionConfig->shouldReceive('setConfig')->never();
        $extensionConfig->shouldReceive('applyPreset')->never();
        swap(PhpExtensionConfig::class, $extensionConfig);

        $this->tester->run([
            'command'      => 'ext:config',
            'extension'    => 'xdebug',
            'settings'     => ['missing_equals'],
            '--phpVersion' => '8.4',
        ]);
        $this->tester->assertCommandIsSuccessful();

        $this->assertStringContainsString('Invalid setting [missing_equals]. Expected key=value format.', Writer::output()->fetch());
    }

    /**
     * @test
     */
    public function itWillResetExtensionConfig(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->once()->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $extensionConfig = Mockery::mock(PhpExtensionConfig::class);
        $extensionConfig->shouldReceive('resetConfig')->with('xdebug', '8.4')->once()->andReturnTrue();
        swap(PhpExtensionConfig::class, $extensionConfig);

        $this->tester->run([
            'command'      => 'ext:config:reset',
            'extension'    => 'xdebug',
            '--phpVersion' => '8.4',
        ]);
        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillShowAndSetXdebugModes(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.4')->twice()->andReturn('8.4');
        swap(PhpFpm::class, $phpFpm);

        $extensionConfig = Mockery::mock(PhpExtensionConfig::class);
        $extensionConfig->shouldReceive('xdebugStatus')->with('8.4')->once()->andReturn([
            'php_version'        => '8.4',
            'enabled'            => true,
            'mode'               => 'debug',
            'client_host'        => '127.0.0.1',
            'client_port'        => '9003',
            'start_with_request' => 'yes',
            'override_files'     => ['/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini'],
        ]);
        $extensionConfig->shouldReceive('setXdebugMode')->with('debug,coverage', '8.4')->once()->andReturnTrue();
        swap(PhpExtensionConfig::class, $extensionConfig);

        $this->tester->run(['command' => 'ext:xdebug', '--phpVersion' => '8.4']);
        $this->tester->assertCommandIsSuccessful();

        $content = Writer::output()->fetch();
        $this->assertStringContainsString('xdebug.mode', $content);
        $this->assertStringContainsString('9003', $content);
        $this->assertStringContainsString('/etc/php/8.4/fpm/conf.d/99-valet-xdebug.ini', $content);

        $this->tester->run(['command' => 'ext:xdebug', 'modes' => 'debug,coverage', '--phpVersion' => '8.4']);
        $this->tester->assertCommandIsSuccessful();
    }
}
