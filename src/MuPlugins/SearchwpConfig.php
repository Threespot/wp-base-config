<?php

namespace Threespot\Wp\MuPlugins;

/**
 * SearchWP fixes shared across sites.
 *
 * mu-plugins load before plugins, so register() can't tell whether SearchWP is
 * active. The hooks are SearchWP's own, so they never run without it.
 *
 * Filters:
 *   threespot/searchwp/remove_facetwp_limit — bool (default true) give FacetWP every match, not the first 200
 *   threespot/searchwp/skip_acf_field_keys  — bool (default true) keep ACF's field keys out of the search index
 */
class SearchwpConfig
{
    private const DEFAULT_REMOVE_FACETWP_LIMIT = true;

    private const DEFAULT_SKIP_ACF_FIELD_KEYS = true;

    /**
     * Wire all SearchWP hooks. Called once from bootstrap.php.
     */
    public static function register(): void
    {
        add_filter('searchwp\source\post\attributes\meta', [self::class, 'skipAcfFieldKeys'], 10, 2);
        add_filter('searchwp\swp_query\args', [self::class, 'removeFacetwpLimit']);
    }

    /**
     * Give FacetWP every match, not the first 200.
     *
     * FacetWP asks SearchWP for 200 matches at most, then filters, counts and
     * pages those. A search with more says "200 results" and never shows the
     * rest, even when a facet is chosen. FacetWP's searches carry
     * 'facetwp' => true; other searches keep their own limit.
     *
     * @link https://facetwp.com/help-center/using-facetwp-with/searchwp/#remove-the-post-limit
     *
     * @param mixed $args SWP_Query args
     * @return mixed
     */
    public static function removeFacetwpLimit($args)
    {
        if (!is_array($args) || empty($args['facetwp'])) {
            return $args;
        }

        if (apply_filters('threespot/searchwp/remove_facetwp_limit', self::DEFAULT_REMOVE_FACETWP_LIMIT)) {
            $args['posts_per_page'] = -1;
        }

        return $args;
    }

    /**
     * Keep ACF's field keys out of the search index.
     *
     * ACF stores a second, private row next to every field, holding the
     * field's key: _hotel_name => field_event_hotel_name. With "Any Meta Key"
     * on, SearchWP indexes that row too and splits the key into words, so a
     * search for "hotel" matches every post that has the field, even where
     * it's empty.
     *
     * Only those rows are emptied. Other private meta (Yoast's, a SKU) stays,
     * since an engine may index it on purpose and this filter can't tell.
     * SearchWP's "ignored" filter can't do this: it takes exact meta keys, not
     * a pattern.
     *
     * A change here shows only after the index is rebuilt.
     *
     * @param mixed $value The meta values SearchWP read, usually an array
     * @param mixed $args SearchWP's post_id, meta_key and meta_value
     * @return mixed
     */
    public static function skipAcfFieldKeys($value, $args = [])
    {
        $meta_key = is_array($args) ? (string) ($args['meta_key'] ?? '') : '';

        if (!str_starts_with($meta_key, '_') || !self::isAcfFieldKey($value)) {
            return $value;
        }

        return apply_filters('threespot/searchwp/skip_acf_field_keys', self::DEFAULT_SKIP_ACF_FIELD_KEYS) ? [] : $value;
    }

    /**
     * Whether a meta value is an ACF field key, or a list of nothing else.
     *
     * @param mixed $value
     */
    private static function isAcfFieldKey($value): bool
    {
        if (is_array($value)) {
            return $value !== [] && array_filter($value, [self::class, 'isAcfFieldKey']) === $value;
        }

        // No spaces, so text that happens to start with "field_" is kept
        return is_string($value) && preg_match('/^field_\S+$/', $value) === 1;
    }
}
