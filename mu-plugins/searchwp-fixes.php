<?php
/**
 * Plugin Name: SearchWP Fixes
 * Description: Two fixes for SearchWP. (1) Keeps ACF's field keys out of the index. ACF stores a private row next to every field, holding the field's key (_hotel_name => field_event_hotel_name). When an engine indexes "Any Meta Key", SearchWP splits that key into words, so a search for "hotel" matches every post that has the field, even where it's empty. (2) Gives FacetWP every match. FacetWP asks SearchWP for 200 at most, so a longer list is cut off.
 * Version: 1.0.0
 * Author: Threespot
 *
 * For sites that don't use threespot/wp-base-config. The package does the
 * same in its SearchwpConfig module; having both is harmless.
 *
 * Rebuild the index after adding or removing this file. Search results are
 * incomplete until it finishes:
 * wp searchwp index --rebuild
 *
 * Needs SearchWP 4. Does nothing without it. The second fix does nothing
 * without FacetWP and needs no rebuild.
 *
 * @package threespot
 */

namespace Threespot\SearchwpFixes;

add_filter( 'searchwp\source\post\attributes\meta', __NAMESPACE__ . '\\skip_field_keys', 10, 2 );
add_filter( 'searchwp\swp_query\args', __NAMESPACE__ . '\\remove_facetwp_limit' );

/**
 * Give FacetWP every match, not the first 200.
 *
 * FacetWP's searches carry 'facetwp' => true. Other searches keep their limit.
 *
 * @link https://facetwp.com/help-center/using-facetwp-with/searchwp/#remove-the-post-limit
 *
 * @param mixed $args SWP_Query args.
 * @return mixed
 */
function remove_facetwp_limit( $args ) {
	if ( is_array( $args ) && ! empty( $args['facetwp'] ) ) {
		$args['posts_per_page'] = -1;
	}

	return $args;
}

/**
 * Empty a private meta row that holds only ACF field keys.
 *
 * Other private meta (Yoast's, a SKU) is kept, since an engine may index it on
 * purpose.
 *
 * @param mixed $value The meta values SearchWP read, usually an array.
 * @param mixed $args  SearchWP's post_id, meta_key and meta_value.
 * @return mixed
 */
function skip_field_keys( $value, $args = [] ) {
	$meta_key = is_array( $args ) && isset( $args['meta_key'] ) ? (string) $args['meta_key'] : '';

	return 0 === strpos( $meta_key, '_' ) && is_field_key( $value ) ? [] : $value;
}

/**
 * Whether a meta value is an ACF field key, or a list of nothing else.
 *
 * @param mixed $value A meta value.
 * @return bool
 */
function is_field_key( $value ) {
	if ( is_array( $value ) ) {
		return [] !== $value && array_filter( $value, __NAMESPACE__ . '\\is_field_key' ) === $value;
	}

	// No spaces, so text that happens to start with "field_" is kept.
	return is_string( $value ) && 1 === preg_match( '/^field_\S+$/', $value );
}
