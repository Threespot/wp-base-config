<?php
/**
 * Stand-ins for WP_CLI and SearchWP's settings, for SearchwpCommandTest.
 *
 * WP_CLI::error() throws, since the command relies on it stopping. SearchWP's
 * engines live in a static array; a test can set $on_save to drop parts of an
 * engine the way SearchWP drops a source that doesn't exist on the site.
 */

namespace Threespot\Wp\Tests\Cli {
    class WpCliError extends \RuntimeException
    {
    }
}

namespace {
    if (!class_exists('WP_CLI')) {
        class WP_CLI
        {
            /** @var array<int, array{0: string, 1: string}> */
            public static array $messages = [];

            public static function error(string $message): void
            {
                self::$messages[] = ['error', $message];
                throw new \Threespot\Wp\Tests\Cli\WpCliError($message);
            }

            public static function warning(string $message): void
            {
                self::$messages[] = ['warning', $message];
            }

            public static function success(string $message): void
            {
                self::$messages[] = ['success', $message];
            }

            public static function log(string $message): void
            {
                self::$messages[] = ['log', $message];
            }
        }
    }
}

namespace SearchWP {
    if (!class_exists('SearchWP\Settings')) {
        class Settings
        {
            /** @var array<string, mixed> */
            public static array $engines = [];

            /** @var (callable(array<string, mixed>): array<string, mixed>)|null */
            public static $on_save = null;

            /**
             * @return array<string, mixed>
             */
            public static function _get_engines_settings(bool $skip_cache = false): array
            {
                return self::$engines;
            }

            /**
             * @param array<string, mixed> $config
             */
            public static function update_engines_config(array $config): void
            {
                self::$engines = self::$on_save ? (self::$on_save)($config) : $config;
            }
        }
    }
}
