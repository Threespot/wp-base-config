<?php

namespace Threespot\Wp\MuPlugins;

/**
 * Keeps the image lookup cache in step with the files Better Image Sizes makes.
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

    /**
     * Wire all image cache hooks. Called once from bootstrap.php.
     */
    public static function register(): void
    {
        add_action('delete_attachment', [self::class, 'clearImage']);
        add_filter('wp_update_attachment_metadata', [self::class, 'clearUpdatedImage'], 10, 2);
        // Tools > Better image sizes, where resized files are deleted. The plugin fires no hook when it does.
        add_action('load-tools_page_better-image-sizes/better-image-sizes', [self::class, 'clearAllAfterPage']);
    }

    /**
     * The cache key for an image. It changes for every image when clearAll() runs.
     */
    public static function cacheKey(int $img_id): string
    {
        return (string) wp_cache_get(self::VERSION_KEY, self::CACHE_GROUP) . ':' . $img_id;
    }

    /**
     * Forget one image's lookups.
     *
     * @param mixed $img_id
     */
    public static function clearImage($img_id): void
    {
        wp_cache_delete(self::cacheKey((int) $img_id), self::CACHE_GROUP);
    }

    /**
     * Forget an image's lookups when its file is replaced, edited or regenerated.
     *
     * @param mixed $metadata
     * @param mixed $img_id
     * @return mixed $metadata, unchanged
     */
    public static function clearUpdatedImage($metadata, $img_id)
    {
        self::clearImage($img_id);

        return $metadata;
    }

    /**
     * The plugin deletes files while its page prints, so clear once that's done.
     */
    public static function clearAllAfterPage(): void
    {
        add_action('shutdown', [self::class, 'clearAll']);
    }

    /**
     * Forget every image's lookups, by changing the version in their keys.
     *
     * The version expires with the newest entry it replaced, so losing it can't
     * bring an old entry back.
     */
    public static function clearAll(): void
    {
        wp_cache_set(self::VERSION_KEY, uniqid(), self::CACHE_GROUP, DAY_IN_SECONDS);
    }
}
