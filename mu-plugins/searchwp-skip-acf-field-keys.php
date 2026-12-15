<?php
/**
 * Plugin Name: SearchWP: Skip ACF Field Keys
 * Description: Keeps ACF's field keys out of the SearchWP index. ACF stores a private row next to every field, holding the field's key (_hotel_name => field_event_hotel_name). When an engine indexes "Any Meta Key", SearchWP splits that key into words, so a search for "hotel" matches every post that has the field, even where it's empty.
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
 * Needs SearchWP 4. Does nothing without it.
 *
 * @package threespot
 */

namespace Threespot\SearchwpSkipAcfFieldKeys;

add_filter( 'searchwp\source\post\attributes\meta', __NAMESPACE__ . '\\skip_field_keys', 10, 2 );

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
