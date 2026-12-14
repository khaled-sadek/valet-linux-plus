<?php

namespace Valet;

/**
 * Curated INI preset definitions for common PHP extensions.
 */
class ExtensionPresetCatalog
{
    /**
     * @var array<string, array<string, array<string, string>>>
     */
    private const PRESETS = [
        'xdebug' => [
            'off' => [
                'xdebug.mode' => 'off',
            ],
            'debug' => [
                'xdebug.mode'               => 'debug',
                'xdebug.start_with_request' => 'yes',
                'xdebug.client_host'        => '127.0.0.1',
                'xdebug.client_port'        => '9003',
            ],
            'coverage' => [
                'xdebug.mode' => 'coverage',
            ],
            'develop' => [
                'xdebug.mode' => 'develop',
            ],
            'profile' => [
                'xdebug.mode' => 'profile',
            ],
            'trace' => [
                'xdebug.mode' => 'trace',
            ],
        ],
        'opcache' => [
            'dev' => [
                'opcache.enable'              => '1',
                'opcache.enable_cli'          => '0',
                'opcache.validate_timestamps' => '1',
                'opcache.revalidate_freq'     => '0',
            ],
            'prod' => [
                'opcache.enable'                  => '1',
                'opcache.validate_timestamps'     => '0',
                'opcache.memory_consumption'      => '256',
                'opcache.interned_strings_buffer' => '16',
                'opcache.max_accelerated_files'   => '20000',
            ],
            'off' => [
                'opcache.enable' => '0',
            ],
        ],
        'pcov' => [
            'on' => [
                'pcov.enabled' => '1',
            ],
            'off' => [
                'pcov.enabled' => '0',
            ],
        ],
        'apcu' => [
            'dev' => [
                'apc.enabled'    => '1',
                'apc.enable_cli' => '1',
                'apc.shm_size'   => '64M',
            ],
            'off' => [
                'apc.enabled'    => '0',
                'apc.enable_cli' => '0',
            ],
        ],
        'imagick' => [
            'default' => [
                'imagick.skip_version_check' => '1',
            ],
        ],
        'redis' => [
            'default' => [
                'redis.arrays.consistent' => '1',
            ],
        ],
    ];

    /**
     * Return the complete curated preset catalog keyed by extension name.
     *
     * @return array<string, array<string, array<string, string>>>
     */
    public function all(): array
    {
        return self::PRESETS;
    }

    /**
     * Return curated presets for a single normalized extension name.
     *
     * @return array<string, array<string, string>>
     */
    public function forExtension(string $normalizedExtension): array
    {
        return self::PRESETS[$normalizedExtension] ?? [];
    }
}
