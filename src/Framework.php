<?php

declare(strict_types=1);

namespace RunResq\Php;

use Composer\InstalledVersions;
use Throwable;

/** The framework the app is built on, as the facts document names it (`versions.framework_name` and `versions.framework`), read from what Composer installed. */
final class Framework
{
    private const PACKAGES = ['symfony/framework-bundle' => 'symfony', 'codeigniter4/framework' => 'codeigniter', 'slim/slim' => 'slim'];

    /** @return array{framework_name: string, framework: string}|null null for an app with none of the three */
    public static function detect(): ?array
    {
        try {
            foreach (self::PACKAGES as $package => $name) {
                if (InstalledVersions::isInstalled($package)) {
                    $version = ltrim((string) InstalledVersions::getPrettyVersion($package), 'v');
                    if (preg_match('/^[A-Za-z0-9._+~-]{1,64}$/D', $version) === 1) {
                        return ['framework_name' => $name, 'framework' => $version];
                    }
                }
            }
        } catch (Throwable) {
            // No Composer data: no framework is named.
        }

        return null;
    }
}
