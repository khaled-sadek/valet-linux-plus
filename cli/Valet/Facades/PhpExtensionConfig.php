<?php

namespace Valet\Facades;

/**
 * Class PhpExtensionConfig.
 *
 * @method static array<string, array<string, mixed>> presets(?string $extension = null)
 * @method static array<string, mixed>                getConfig(string $extension, ?string $version = null)
 * @method static bool                                setConfig(string $extension, array $settings, ?string $version = null, bool $restartFpm = true)
 * @method static bool                                applyPreset(string $extension, string $preset, ?string $version = null, bool $restartFpm = true, array $extraSettings = [])
 * @method static bool                                resetConfig(string $extension, ?string $version = null, bool $restartFpm = true)
 * @method static bool                                setXdebugMode(string $modes, ?string $version = null, bool $restartFpm = true)
 * @method static array<string, mixed>                xdebugStatus(?string $version = null)
 */
class PhpExtensionConfig extends Facade
{
}
