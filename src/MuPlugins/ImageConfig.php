<?php

namespace Threespot\Wp\MuPlugins;

/**
 * Keys for the image lookup cache, and clearing it when resized files are deleted.
 *
 * The cache itself is bis_image_src() in src/Helpers/image.php.
 *
 * Filters (fired by bis_image_src()):
 *   threespot/helpers/cache_image_lookups — bool (default true) remember resized image URLs in the object cache
 */
class ImageConfig
{
    public const CACHE_GROUP = 'threespot_images';

    private const VERSION_KEY = 'version';

    private const PAUSED = 'paused';

    /**
     * Wire all image cache hooks. Called once from bootstrap.php.
     */
    public static function register(): void
    {
        // Tools > Better image sizes, where resized files are deleted. The plugin fires no hook when it does.
        add_action('load-tools_page_better-image-sizes/better-image-sizes', [self::class, 'clearAfterDeletion']);
    }

    /**
     * The cache key for an image, or '' while resized files are being deleted.
     *
     * It holds the image's file name, which WordPress changes when an image is
     * edited or replaced, so a page that started before the change can't put
     * the old URLs back.
     */
    public static function cacheKey(int $img_id, string $file): string
    {
        $version = self::version();

        return $version === self::PAUSED ? '' : $version . ':' . $img_id . ':' . md5($file);
    }

    /**
     * Clear the cache when the page's "delete" or "Regenerate" action is used.
     *
     * The plugin deletes the files while its page prints, which can take minutes,
     * so stop using the cache until the end. If the request is cut off, the pause
     * ends by itself and a new version replaces it.
     */
    public static function clearAfterDeletion(): void
    {
        // The plugin checks the nonce itself before deleting. Its page is open to every logged-in user.
        $deletes = isset($_POST['bis_nonce']) || isset($_GET['delete-bis-image']);

        if ($deletes && (current_user_can('manage_options') || current_user_can('regenerate_images'))) {
            wp_cache_set(self::VERSION_KEY, self::PAUSED, self::CACHE_GROUP, 10 * MINUTE_IN_SECONDS);
            add_action('shutdown', [self::class, 'clearAll']);
        }
    }

    /**
     * Forget every image's lookups, by changing the version in their keys.
     */
    public static function clearAll(): void
    {
        wp_cache_set(self::VERSION_KEY, uniqid('', true), self::CACHE_GROUP);
    }

    /**
     * A lost version is replaced with a new one, so old entries can't come back.
     */
    private static function version(): string
    {
        $version = wp_cache_get(self::VERSION_KEY, self::CACHE_GROUP);

        if (!is_string($version) || $version === '') {
            $version = uniqid('', true);
            wp_cache_set(self::VERSION_KEY, $version, self::CACHE_GROUP);
        }

        return $version;
    }
}
