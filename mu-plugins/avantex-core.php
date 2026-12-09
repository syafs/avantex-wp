<?php
/**
 * Plugin Name: Avantex Core
 * Description: Site-specific code for avantex.com.my, deployed from GitHub via cPanel Git Version Control. Do not edit on the server — changes are overwritten on deploy.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Expose Rank Math's text SEO fields in the WordPress REST API so they can be
 * read and edited via /wp-json/wp/v2/pages/<id> (field: meta).
 *
 * This only adds API access. It does not change anything rendered on the site.
 * Writes require an authenticated user who can edit that post.
 */
add_action( 'init', function () {
	$keys = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_canonical_url',
	);

	foreach ( array( 'post', 'page' ) as $post_type ) {
		foreach ( $keys as $key ) {
			register_post_meta( $post_type, $key, array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			) );
		}
	}
} );
