<?php

namespace Threespot\Wp\Helpers;

use Threespot\Wp\MuPlugins\ImageConfig;

/**
 * Calculate height from width based on aspect ratio.
 *
 * @param int $width
 * @param string $ratio  Format e.g. '16:9', '1:1', '3:2'
 * @return int
 */
function calculate_height($width, $ratio) {
    $parts = explode(':', $ratio);
    if (count($parts) !== 2) {
        return $width; // Fallback to square if invalid ratio
    }

    $ratio_width = (int) $parts[0];
    $ratio_height = (int) $parts[1];
    return (int) round($width * ($ratio_height / $ratio_width));
}

/**
 * Get all registered image sizes with their dimensions.
 * Reads the site-defined IMAGE_SIZES constant.
 *
 * @return array<string, array{0:int, 1:int, 2:int|bool}>
 */
function get_registered_image_sizes() {
    static $sizes = null;

    if ($sizes !== null) {
        return $sizes;
    }

    $sizes = [];

    if (!defined('IMAGE_SIZES')) {
        return $sizes;
    }

    foreach (IMAGE_SIZES as $base_name => $config) {
        $ratio = $config['ratio'];
        $crop = $config['crop'];

        foreach ($config['widths'] as $width) {
            // When crop is disabled, height = 0 keeps the original aspect ratio
            $height = $crop ? calculate_height($width, $ratio) : 0;
            $sizes["{$base_name}_{$width}"] = [$width, $height, $crop];
        }
    }

    return $sizes;
}

/**
 * 1px transparent GIF as a base64 data URI.
 *
 * @return string
 */
function blank_gif() {
    return 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
}

/**
 * Get the file extension of an image attachment, lowercased.
 *
 * @param int $attachment_id
 * @return string|false
 */
function get_image_file_type($attachment_id) {
    $metadata = wp_get_attachment_metadata($attachment_id);

    if (!$metadata || !isset($metadata['file'])) {
        return false;
    }

    return strtolower(pathinfo($metadata['file'], PATHINFO_EXTENSION));
}

/**
 * Get array of image size names from a base name.
 * Compatible with Better Image Sizes plugin.
 *
 * @param int $img_id
 * @param string $sizes Base size name (e.g. 'square', 'sixteen_nine')
 * @return array|false
 */
function bis_get_sizes($img_id, $sizes) {
    if (empty($img_id) || empty($sizes) || !is_string($sizes)) {
        return false;
    }

    $all_sizes = get_registered_image_sizes();

    // Match base_name followed by underscore + digits only,
    // so 'square' doesn't match 'square_scaled_360'.
    $matched_sizes = preg_grep("/^{$sizes}_\d+$/", array_keys($all_sizes));

    if (empty($matched_sizes)) {
        return false;
    }

    return $matched_sizes;
}

/**
 * Backwards-compat alias for fly_get_sizes().
 *
 * @deprecated Use bis_get_sizes() instead.
 */
function fly_get_sizes($img_id, $sizes) {
    return bis_get_sizes($img_id, $sizes);
}

/**
 * A resized image that Better Image Sizes already made, without opening the file.
 *
 * The plugin opens the file to read its dimensions, which takes about 25 ms on
 * Pantheon's network file system. They follow from the original's dimensions,
 * so checking that the file exists is enough.
 *
 * A damaged file isn't noticed unless it's empty. The plugin would leave it out
 * of the page, but noticing it means opening every file.
 *
 * @param int $img_id
 * @param array{0:int, 1:int} $size  [width, height]
 * @param array|bool $crop  What resolve_bis_crop_param() returns
 * @return array{src: string, width: int, height: int}|null  Null when the plugin has to handle it
 */
function bis_existing_image($img_id, array $size, $crop) {
    static $plugin = null;

    $metadata = wp_get_attachment_metadata($img_id);
    $original_width = (int) ($metadata['width'] ?? 0);
    $original_height = (int) ($metadata['height'] ?? 0);
    [$width, $height] = array_map('intval', $size);

    if (
        empty($metadata['file'])
        || !$original_width
        || !$original_height
        || !class_exists('Better_image_sizes_resizer')
        || !in_array(get_post_mime_type($img_id), BIS_ALLOWED_MIME_TYPES, true)
    ) {
        return null;
    }

    // The plugin never crops when either is 0
    if (!$width || !$height) {
        $crop = false;
    }

    // Other crops (true, 'face', named positions) are left to the plugin
    if ($crop !== false && !(is_array($crop) && is_numeric($crop[0] ?? null) && is_numeric($crop[1] ?? null))) {
        return null;
    }

    $plugin = $plugin ?: new \Better_image_sizes_resizer();
    $path = $plugin->get_bis_dir($img_id) . DIRECTORY_SEPARATOR
        . $plugin->get_bis_file_name(basename($metadata['file']), $width, $height, $crop);

    // filesize() uses the answer file_exists() got. The plugin skips an empty file too.
    if (!file_exists($path) || !filesize($path)) {
        return null;
    }

    if (is_full_size_copy($img_id, $width, $height, $crop)) {
        [$width, $height] = [$original_width, $original_height];
    } elseif (!$crop) {
        $resized = image_resize_dimensions($original_width, $original_height, $width, $height, false);
        [$width, $height] = $resized ? [(int) $resized[4], (int) $resized[5]] : [$original_width, $original_height];
    }

    return ['src' => $plugin->get_bis_path($path), 'width' => $width, 'height' => $height];
}

/**
 * bis_get_attachment_image_src(), remembered in the object cache.
 *
 * Better Image Sizes looks for the resized file on every call. On Pantheon's
 * network file system that can take 15-40 ms, and an image needs one call per
 * width, so a page with many images (a logo strip) spends seconds on it.
 *
 * All of an image's sizes share one cache entry, and each size lasts a day. The
 * URL is stored without the uploads address, because one entry can serve several
 * domains. Does nothing without a persistent object cache.
 *
 * @param int $img_id
 * @param array{0:int, 1:int} $size  [width, height]
 * @param array|bool $crop  What resolve_bis_crop_param() returns
 * @return array{src?: string, width?: int, height?: int}
 */
function bis_image_src($img_id, array $size, $crop) {
    $metadata = wp_get_attachment_metadata($img_id);
    $file = is_array($metadata) ? (string) ($metadata['file'] ?? '') : '';
    $look_up = fn () => bis_existing_image($img_id, $size, $crop) ?? bis_get_attachment_image_src($img_id, $size, $crop);

    if (
        $file === ''
        || !wp_using_ext_object_cache()
        || !apply_filters('threespot/helpers/cache_image_lookups', true)
    ) {
        return $look_up();
    }

    $uploads = wp_upload_dir();
    $key = ImageConfig::cacheKey((int) $img_id, $file);

    if ($key === '') {
        return $look_up();
    }

    $lookup = $size[0] . 'x' . $size[1] . ':' . wp_json_encode($crop);

    $found = wp_cache_get($key, ImageConfig::CACHE_GROUP);
    $found = is_array($found) ? $found : [];

    if (isset($found[$lookup]) && $found[$lookup]['expires'] > time()) {
        return [
            'src' => $uploads['baseurl'] . $found[$lookup]['path'],
            'width' => $found[$lookup]['width'],
            'height' => $found[$lookup]['height'],
        ];
    }

    $img = $look_up();

    if (empty($img['src']) || !str_starts_with($img['src'], $uploads['baseurl'] . '/')) {
        return $img;
    }

    $path = substr($img['src'], strlen($uploads['baseurl']));

    // The plugin returns a URL even when it couldn't save the file. Don't keep that, so the next view tries again.
    if (file_exists($uploads['basedir'] . $path)) {
        $found[$lookup] = [
            'path' => $path,
            'width' => $img['width'],
            'height' => $img['height'],
            'expires' => time() + DAY_IN_SECONDS,
        ];
        wp_cache_set($key, $found, ImageConfig::CACHE_GROUP, DAY_IN_SECONDS);
    }

    return $img;
}

/**
 * Whether a size would only be another copy of the original image.
 *
 * Better Image Sizes doesn't enlarge images, so every size larger than the
 * original is the same image saved under another name.
 *
 * @param int $img_id
 * @param int $width   0 means any width
 * @param int $height  0 means any height
 * @param array|bool $crop  What resolve_bis_crop_param() returns
 * @return bool
 */
function is_full_size_copy($img_id, $width, $height, $crop) {
    $metadata = wp_get_attachment_metadata($img_id);
    $original_width = (int) ($metadata['width'] ?? 0);
    $original_height = (int) ($metadata['height'] ?? 0);

    if (!$original_width || !$original_height) {
        return false;
    }

    // The plugin never crops when either is 0
    if (!$crop || !$width || !$height) {
        return (!$width || $width >= $original_width) && (!$height || $height >= $original_height);
    }

    if (!(int) get_option('bis_disabled_upscaling', 1)) {
        return false;
    }

    // When a crop is larger in either direction, the plugin saves the whole image, not cropped
    return $width > $original_width
        || $height > $original_height
        || ((int) $width === $original_width && (int) $height === $original_height);
}

/**
 * Generate "srcset" attribute using array of image sizes (see IMAGE_SIZES constant).
 * Compatible with Better Image Sizes plugin.
 *
 * @param int $img_id
 * @param array|string $sizes        Preset name OR custom size array.
 *                                   Custom format: [width => [width, height, crop], ...]
 * @param array|null   $focal_point  Optional focal point [x, y] (0.0-1.0) override.
 * @return string
 */
function bis_srcset($img_id, $sizes, $focal_point = null) {
    if (empty($img_id) || empty($sizes)) {
        return '';
    }

    if (is_string($sizes)) {
        $sizes = bis_get_sizes($img_id, $sizes);
    }

    if (is_array($sizes)) {
        $first_value = reset($sizes);

        if (is_array($first_value) && isset($first_value[0]) && isset($first_value[1])) {
            // Custom sizes: convert to assoc array keyed by width
            $custom_sizes = $sizes;
            $sizes = [];

            foreach ($custom_sizes as $key => $size_def) {
                if (is_numeric($key)) {
                    $sizes[$size_def[0]] = $size_def;
                } else {
                    $sizes[$key] = $size_def;
                }
            }
        }
    }

    $srcset = [];
    $all_sizes = get_registered_image_sizes();
    $full_size_copy = null;

    // Copies of the original share one file, so PHP doesn't make and check the same image once per width.
    // Each keeps its own "w" value, because the browser works out the image's natural size from it.
    $srcset_image = function ($width, $height, $crop) use ($img_id, &$full_size_copy) {
        if (!is_full_size_copy($img_id, $width, $height, $crop)) {
            return bis_image_src($img_id, [$width, $height], $crop);
        }

        return $full_size_copy = $full_size_copy ?: bis_image_src($img_id, [$width, $height], $crop);
    };

    // Three ways a size can be specified, tried in order:
    //   1. Custom inline definition — [width, height, crop?] tuple
    //   2. Registered size name (string) — looked up in IMAGE_SIZES via get_registered_image_sizes()
    //   3. Legacy Fly plugin fallback — for sites that haven't migrated to BIS yet
    foreach ($sizes as $size) {
        if (is_array($size) && count($size) >= 2) {
            // Custom size: [width, height, crop, ...]
            $width = $size[0];
            $height = $size[1];
            $crop = $size[2] ?? true;

            $crop_param = resolve_bis_crop_param($img_id, $crop, $focal_point);
            $img = $srcset_image($width, $height, $crop_param);
        } elseif (isset($all_sizes[$size])) {
            list($width, $height, $crop) = $all_sizes[$size];

            $crop_param = resolve_bis_crop_param($img_id, $crop, $focal_point);
            $img = $srcset_image($width, $height, $crop_param);
        } else {
            // Fallback for sites still on the legacy Fly Dynamic Image Resizer plugin
            $img = fly_get_attachment_image_src($img_id, $size);
        }

        if (!empty($img)) {
            // BIS sometimes returns the wrong width due to WP max-image-size settings —
            // prefer the requested width when they disagree.
            $width_descriptor = $img['width'];

            if (is_array($size) && isset($size[0])) {
                $requested_width = $size[0];
                if ($width_descriptor !== $requested_width) {
                    $width_descriptor = $requested_width;
                }
            } elseif (isset($all_sizes[$size])) {
                list($preset_width) = $all_sizes[$size];
                if ($width_descriptor !== $preset_width) {
                    $width_descriptor = $preset_width;
                }
            }

            $srcset[] = "{$img['src']} {$width_descriptor}w";
        }
    }

    return implode(',', $srcset);
}

/**
 * Backwards-compat alias for fly_srcset().
 *
 * @deprecated Use bis_srcset() instead.
 */
function fly_srcset($img_id, $sizes, $focal_point = null) {
    return bis_srcset($img_id, $sizes, $focal_point);
}

/**
 * Convert an associative array to HTML attribute formatting.
 *
 * @param array $attrs
 * @return string Leading-space-prefixed attribute string, or '' if $attrs is empty.
 */
function buildAttributes(array $attrs = []) {
    if (empty($attrs)) {
        return '';
    }

    // Only run wptexturize() on attributes that may contain user-facing prose.
    // Class/id/src/etc. must NOT get curly quotes — that would break selectors and URLs.
    $textured = ['alt', 'title', 'aria-label', 'data-caption'];
    $pairs = [];

    foreach ($attrs as $attr => $value) {
        // Convert straight quotes to curly quotes for user-generated text
        if (!empty($value) && in_array($attr, $textured, true) && function_exists('wptexturize')) {
            $value = wptexturize($value);
        }

        $pairs[] = sprintf('%s="%s"', $attr, $value);
    }

    return ' ' . implode(' ', $pairs);
}

/**
 * Generate image tag markup using array of image sizes (see IMAGE_SIZES constant).
 * Compatible with Better Image Sizes plugin.
 *
 * @param int $img_id
 * @param array $attrs Attributes including:
 *   - 'ratio': Size name (e.g. 'square', 'sixteen_nine') OR custom size array.
 *   - 'focal_point': Optional [x, y] (0.0-1.0) override.
 *   - Standard img attributes ('class', 'alt', 'loading', etc.)
 * @return string
 */
function img_tag($img_id, array $attrs = []) {
    if (empty($img_id) || empty($attrs)) {
        return '';
    }

    // Support "crop" and "srcset" aliases for "ratio" (older Fly plugin sites)
    if (empty($attrs['ratio'])) {
        if (!empty($attrs['crop'])) {
            $attrs['ratio'] = $attrs['crop'];
        } elseif (!empty($attrs['srcset'])) {
            $attrs['ratio'] = $attrs['srcset'];
        }
    }

    unset($attrs['crop'], $attrs['srcset']);

    $focal_point = $attrs['focal_point'] ?? null;

    if (empty($attrs['ratio'])) {
        unset($attrs['ratio']);

        if (empty($attrs['src'])) {
            return '';
        }
    } else {
        if (!array_key_exists('src', $attrs) || empty($attrs['src'])) {
            if (array_key_exists('blank_src', $attrs) && $attrs['blank_src'] === true) {
                $attrs['src'] = blank_gif();
            } else {
                if (is_array($attrs['ratio'])) {
                    $first_value = reset($attrs['ratio']);

                    if (is_array($first_value)) {
                        // Custom size definition (assoc or indexed)
                        $img_size = $first_value;
                    } else {
                        // Legacy array of size names
                        $img_size = $attrs['ratio'][0];
                    }
                } elseif (is_string($attrs['ratio'])) {
                    $img_size = current(bis_get_sizes($img_id, $attrs['ratio']));
                } else {
                    return '';
                }

                $all_sizes = get_registered_image_sizes();

                if (is_array($img_size) && count($img_size) >= 2) {
                    $width = $img_size[0];
                    $height = $img_size[1];
                    $crop = $img_size[2] ?? true;

                    $crop_param = resolve_bis_crop_param($img_id, $crop, $focal_point);
                    $img_src = bis_image_src($img_id, [$width, $height], $crop_param);
                } elseif (isset($all_sizes[$img_size])) {
                    list($width, $height, $crop) = $all_sizes[$img_size];

                    $crop_param = resolve_bis_crop_param($img_id, $crop, $focal_point);
                    $img_src = bis_image_src($img_id, [$width, $height], $crop_param);
                } else {
                    $img_src = fly_get_attachment_image_src($img_id, $img_size);
                }

                if (empty($img_src)) {
                    return '';
                }

                $attrs['src'] = $img_src['src'];
            }
        }

        if (!empty($attrs['alt']) && substr($attrs['alt'], -1) !== '.') {
            $attrs['alt'] = str_replace('alt="', '', $attrs['alt']);
            $attrs['alt'] = esc_attr($attrs['alt']);
            // Append period to improve screen reader experience — https://axesslab.com/alt-texts/
            $attrs['alt'] .= '.';
        }

        $attrs['srcset'] = bis_srcset($img_id, $attrs['ratio'], $focal_point);
    }

    if (array_key_exists('blank_src', $attrs) && $attrs['blank_src'] === true) {
        // Blank GIF width must be at least 2w; 5w covers 4x DPR displays.
        $attrs['srcset'] = blank_gif() . ' 5w,' . $attrs['srcset'];
        unset($attrs['blank_src']);
    }

    // Add --focal-point CSS variable via inline style (BIS-provided)
    $stored_focal_point = function_exists('sanitize_focal_point')
        ? sanitize_focal_point(get_post_meta($img_id, 'focal_point', true))
        : [0.5, 0.5];

    $focal_point_x = $stored_focal_point[0] * 100;
    $focal_point_y = $stored_focal_point[1] * 100;
    $focal_point_css = "--focal-point: $focal_point_x% $focal_point_y%;";

    if (array_key_exists('style', $attrs) && !empty($attrs['style'])) {
        $attrs['style'] = $focal_point_css . $attrs['style'];
    } else {
        $attrs['style'] = $focal_point_css;
    }

    // JS-driven lazy load: swap src/srcset to data-*.
    if (array_key_exists('lazy_load', $attrs) && $attrs['lazy_load'] === true) {
        $attrs['data-src'] = $attrs['src'];
        $attrs['data-srcset'] = $attrs['srcset'];
        unset($attrs['src'], $attrs['srcset'], $attrs['lazy_load']);
    }

    unset($attrs['ratio'], $attrs['focal_point']);

    $attrs = array_merge([
        'alt' => get_img_alt($img_id) ?? '',
    ], $attrs);

    return sprintf('<img%s>', buildAttributes($attrs));
}

/**
 * Get image alt text.
 *
 * @param int $img_id
 * @return string|false
 */
function get_img_alt($img_id) {
    if (empty($img_id)) {
        return false;
    }

    return get_post_meta($img_id, '_wp_attachment_image_alt', true) ?? '';
}

/**
 * Get image focal point (Better Image Sizes plugin).
 *
 * @param int $img_id
 * @return array{0: float, 1: float}|false
 */
function get_img_focal_point($img_id) {
    if (empty($img_id)) {
        return false;
    }

    $focal_point = get_post_meta($img_id, 'focal_point', true);

    if (function_exists('sanitize_focal_point')) {
        return sanitize_focal_point($focal_point);
    }

    if (is_array($focal_point) && count($focal_point) === 2) {
        return [
            max(0, min(1, (float) $focal_point[0])),
            max(0, min(1, (float) $focal_point[1])),
        ];
    }

    return false;
}

/**
 * Resolve crop parameter for BIS.
 *
 * @param int $img_id
 * @param bool|int $crop
 * @param array|null $focal_point
 * @return array{0: float, 1: float}|false
 */
function resolve_bis_crop_param($img_id, $crop, $focal_point = null) {
    if (!$crop) {
        return false;
    }

    if ($focal_point !== null) {
        return $focal_point;
    }

    $saved_focal_point = get_img_focal_point($img_id);

    // BIS requires [x, y] for cropping; bool true would skip focal-point logic.
    return $saved_focal_point ?: [0.5, 0.5];
}

/**
 * Set image alt text.
 *
 * @param int $img_id
 * @param string $alt_text
 * @return int|bool
 */
function set_img_alt($img_id, $alt_text) {
    if (empty($img_id) || empty($alt_text)) {
        return false;
    }

    return update_post_meta($img_id, '_wp_attachment_image_alt', $alt_text);
}
