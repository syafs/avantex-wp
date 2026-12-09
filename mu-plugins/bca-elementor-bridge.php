<?php
/**
 * Plugin Name: BCA Elementor Bridge
 * Description: Authenticated REST endpoints for reading/writing Elementor page data, Kit (global colours/fonts) and site files. STAGING USE ONLY. Remove before launch.
 * Version: 1.2.0
 * Author: Brand Chapter Agency
 */

defined( 'ABSPATH' ) || exit;

// 1.2.0: never let LiteSpeed (or any page cache) store bridge responses.
// Requests are signed in with an Application Password, not a login cookie,
// so LiteSpeed treated them as public and served cached copies to anyone.
add_filter( 'rest_post_dispatch', function ( $response, $server, $request ) {
	if ( 0 === strpos( $request->get_route(), '/bca-elementor/' ) ) {
		do_action( 'litespeed_control_set_nocache', 'bca bridge' );
		if ( $response instanceof WP_HTTP_Response ) {
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			$response->header( 'Cache-Control', 'no-store, private' );
		}
	}
	return $response;
}, 10, 3 );

add_action( 'rest_api_init', function () {
	$ns = 'bca-elementor/v1';

	// POST = purge the whole LiteSpeed page cache (same as LiteSpeed > Purge All)
	register_rest_route( $ns, '/purge-cache', array(
		'methods'             => 'POST',
		'callback'            => function () {
			do_action( 'litespeed_purge_all' );
			return array( 'purged' => (bool) has_action( 'litespeed_purge_all' ) );
		},
		'permission_callback' => 'bca_el_is_admin',
	) );

	// GET  = read page's Elementor data
	// POST = write page's Elementor data  (body: {"elements":[...], "settings":{...optional}})
	register_rest_route( $ns, '/page/(?P<id>\d+)', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'bca_el_get_page',
			'permission_callback' => 'bca_el_can_edit',
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'bca_el_save_page',
			'permission_callback' => 'bca_el_can_edit',
		),
	) );

	// GET  = read active Kit settings (Global Colors, Global Fonts, layout, breakpoints)
	// POST = write Kit settings (body: {"settings":{...full settings...}})
	register_rest_route( $ns, '/kit', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'bca_el_get_kit',
			'permission_callback' => 'bca_el_is_admin',
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'bca_el_save_kit',
			'permission_callback' => 'bca_el_is_admin',
		),
	) );

	// POST = clear Elementor CSS cache (same as Elementor > Tools > Regenerate CSS)
	register_rest_route( $ns, '/flush-css', array(
		'methods'             => 'POST',
		'callback'            => 'bca_el_flush_css',
		'permission_callback' => 'bca_el_is_admin',
	) );

	// Files inside the WordPress folder (public_html). Admin only.
	// GET    /files?dir=wp-content/mu-plugins        list a folder
	// GET    /file?path=checklist.html               read a file (content is base64)
	// POST   /file  {"path":"...","content_base64":"..."}  create or overwrite (previous copy backed up)
	// DELETE /file?path=...                          delete (backed up first)
	register_rest_route( $ns, '/files', array(
		'methods'             => 'GET',
		'callback'            => 'bca_el_list_files',
		'permission_callback' => 'bca_el_is_admin',
	) );
	register_rest_route( $ns, '/file', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'bca_el_read_file',
			'permission_callback' => 'bca_el_is_admin',
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'bca_el_write_file',
			'permission_callback' => 'bca_el_is_admin',
		),
		array(
			'methods'             => 'DELETE',
			'callback'            => 'bca_el_delete_file',
			'permission_callback' => 'bca_el_is_admin',
		),
	) );
} );

function bca_el_is_admin() {
	return current_user_can( 'manage_options' );
}

function bca_el_can_edit( WP_REST_Request $r ) {
	$id = (int) $r['id'];
	return $id && get_post( $id ) && current_user_can( 'edit_post', $id );
}

function bca_el_elementor_ready() {
	if ( ! class_exists( '\Elementor\Plugin' ) ) {
		return new WP_Error( 'bca_no_elementor', 'Elementor is not active.', array( 'status' => 500 ) );
	}
	return true;
}

function bca_el_get_page( WP_REST_Request $r ) {
	$id  = (int) $r['id'];
	$raw = get_post_meta( $id, '_elementor_data', true );

	return array(
		'id'             => $id,
		'title'          => get_the_title( $id ),
		'status'         => get_post_status( $id ),
		'edit_mode'      => get_post_meta( $id, '_elementor_edit_mode', true ),
		'template'       => get_post_meta( $id, '_wp_page_template', true ),
		'page_settings'  => get_post_meta( $id, '_elementor_page_settings', true ) ?: new stdClass(),
		'elementor_data' => $raw ? json_decode( $raw, true ) : array(),
	);
}

function bca_el_save_page( WP_REST_Request $r ) {
	$ready = bca_el_elementor_ready();
	if ( is_wp_error( $ready ) ) {
		return $ready;
	}

	$id   = (int) $r['id'];
	$body = $r->get_json_params();

	if ( ! is_array( $body ) || ! isset( $body['elements'] ) || ! is_array( $body['elements'] ) ) {
		return new WP_Error( 'bca_bad_body', 'Body must be JSON with an "elements" array.', array( 'status' => 400 ) );
	}

	// Keep the previous layout so a bad write can be rolled back.
	update_post_meta( $id, '_bca_el_backup', wp_slash( get_post_meta( $id, '_elementor_data', true ) ) );

	$doc = \Elementor\Plugin::$instance->documents->get( $id, false );
	if ( ! $doc ) {
		return new WP_Error( 'bca_no_document', 'Could not load Elementor document for this post.', array( 'status' => 500 ) );
	}

	$data = array( 'elements' => $body['elements'] );
	if ( isset( $body['settings'] ) && is_array( $body['settings'] ) ) {
		$data['settings'] = $body['settings'];
	}

	if ( ! $doc->save( $data ) ) {
		return new WP_Error( 'bca_save_failed', 'Elementor rejected the save.', array( 'status' => 500 ) );
	}

	update_post_meta( $id, '_elementor_edit_mode', 'builder' );

	return bca_el_get_page( $r );
}

function bca_el_get_kit() {
	$kit_id = (int) get_option( 'elementor_active_kit' );

	return array(
		'kit_id'   => $kit_id,
		'settings' => $kit_id ? ( get_post_meta( $kit_id, '_elementor_page_settings', true ) ?: new stdClass() ) : new stdClass(),
	);
}

function bca_el_save_kit( WP_REST_Request $r ) {
	$ready = bca_el_elementor_ready();
	if ( is_wp_error( $ready ) ) {
		return $ready;
	}

	$kit_id = (int) get_option( 'elementor_active_kit' );
	$body   = $r->get_json_params();

	if ( ! $kit_id ) {
		return new WP_Error( 'bca_no_kit', 'No active Elementor Kit found.', array( 'status' => 500 ) );
	}
	if ( ! is_array( $body ) || ! isset( $body['settings'] ) || ! is_array( $body['settings'] ) ) {
		return new WP_Error( 'bca_bad_body', 'Body must be JSON with a "settings" object.', array( 'status' => 400 ) );
	}

	update_post_meta( $kit_id, '_bca_el_kit_backup', wp_slash( get_post_meta( $kit_id, '_elementor_page_settings', true ) ) );

	$doc = \Elementor\Plugin::$instance->documents->get( $kit_id, false );
	if ( ! $doc || ! $doc->save( array( 'settings' => $body['settings'] ) ) ) {
		return new WP_Error( 'bca_save_failed', 'Elementor rejected the Kit save.', array( 'status' => 500 ) );
	}

	return bca_el_get_kit();
}

function bca_el_flush_css() {
	$ready = bca_el_elementor_ready();
	if ( is_wp_error( $ready ) ) {
		return $ready;
	}

	\Elementor\Plugin::$instance->files_manager->clear_cache();

	return array( 'flushed' => true );
}

/* ---------------------------------------------------------------------
 * Files
 * ------------------------------------------------------------------- */

/** Root that file access is limited to: the WordPress folder (public_html). */
function bca_el_root() {
	return rtrim( wp_normalize_path( realpath( ABSPATH ) ), '/' );
}

/**
 * Where backups of overwritten or deleted files go: one level above
 * public_html (the account's home folder), so the web can never serve them.
 */
function bca_el_backup_dir() {
	$dir = rtrim( wp_normalize_path( dirname( realpath( ABSPATH ) ) ), '/' ) . '/bca-file-backups';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	return $dir;
}

/**
 * Turn a relative path into an absolute one inside the root.
 * Returns WP_Error if it escapes the root or touches a blocked file.
 * $must_exist: the target itself must exist (read/delete); otherwise only its folder must.
 */
function bca_el_resolve( $rel, $must_exist ) {
	$rel = ltrim( wp_normalize_path( (string) $rel ), '/' );
	if ( '' === $rel || false !== strpos( $rel, "\0" ) ) {
		return new WP_Error( 'bca_bad_path', 'A path relative to public_html is required.', array( 'status' => 400 ) );
	}

	$root = bca_el_root();
	$abs  = $root . '/' . $rel;

	if ( $must_exist ) {
		$real = realpath( $abs );
		if ( false === $real ) {
			return new WP_Error( 'bca_not_found', 'File not found.', array( 'status' => 404 ) );
		}
	} else {
		$parent = realpath( dirname( $abs ) );
		if ( false === $parent ) {
			return new WP_Error( 'bca_no_folder', 'The folder does not exist.', array( 'status' => 400 ) );
		}
		$real = $parent . '/' . basename( $abs );
	}

	$real = wp_normalize_path( $real );
	if ( $real !== $root && 0 !== strpos( $real, $root . '/' ) ) {
		return new WP_Error( 'bca_outside', 'Path is outside public_html.', array( 'status' => 403 ) );
	}

	$blocked = array( $root . '/wp-config.php' );
	if ( in_array( $real, $blocked, true ) || 0 === strpos( $real, bca_el_backup_dir() . '/' ) ) {
		return new WP_Error( 'bca_blocked', 'This file is off-limits.', array( 'status' => 403 ) );
	}

	return $real;
}

function bca_el_backup( $abs ) {
	if ( ! is_file( $abs ) ) {
		return '';
	}
	$name = str_replace( '/', '__', ltrim( substr( $abs, strlen( bca_el_root() ) ), '/' ) );
	$dest = bca_el_backup_dir() . '/' . gmdate( 'Ymd-His' ) . '--' . $name;
	copy( $abs, $dest );
	return basename( $dest );
}

function bca_el_list_files( WP_REST_Request $r ) {
	$dir = (string) $r->get_param( 'dir' );
	$abs = '' === trim( $dir, '/' ) ? bca_el_root() : bca_el_resolve( $dir, true );
	if ( is_wp_error( $abs ) ) {
		return $abs;
	}
	if ( ! is_dir( $abs ) ) {
		return new WP_Error( 'bca_not_dir', 'Not a folder.', array( 'status' => 400 ) );
	}

	$out = array();
	foreach ( scandir( $abs ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$p     = $abs . '/' . $name;
		$out[] = array(
			'name'     => $name,
			'type'     => is_dir( $p ) ? 'dir' : 'file',
			'size'     => is_file( $p ) ? filesize( $p ) : null,
			'modified' => gmdate( 'c', filemtime( $p ) ),
		);
	}
	return array( 'dir' => ltrim( substr( $abs, strlen( bca_el_root() ) ), '/' ), 'items' => $out );
}

function bca_el_read_file( WP_REST_Request $r ) {
	$abs = bca_el_resolve( $r->get_param( 'path' ), true );
	if ( is_wp_error( $abs ) ) {
		return $abs;
	}
	if ( ! is_file( $abs ) ) {
		return new WP_Error( 'bca_not_file', 'Not a file.', array( 'status' => 400 ) );
	}
	if ( filesize( $abs ) > 10 * MB_IN_BYTES ) {
		return new WP_Error( 'bca_too_big', 'File is larger than 10 MB.', array( 'status' => 413 ) );
	}
	return array(
		'path'           => ltrim( substr( $abs, strlen( bca_el_root() ) ), '/' ),
		'size'           => filesize( $abs ),
		'modified'       => gmdate( 'c', filemtime( $abs ) ),
		'sha1'           => sha1_file( $abs ),
		'content_base64' => base64_encode( file_get_contents( $abs ) ),
	);
}

function bca_el_write_file( WP_REST_Request $r ) {
	$body = $r->get_json_params();
	if ( ! is_array( $body ) || empty( $body['path'] ) || ! isset( $body['content_base64'] ) ) {
		return new WP_Error( 'bca_bad_body', 'Body must be JSON with "path" and "content_base64".', array( 'status' => 400 ) );
	}
	$abs = bca_el_resolve( $body['path'], false );
	if ( is_wp_error( $abs ) ) {
		return $abs;
	}
	if ( is_dir( $abs ) ) {
		return new WP_Error( 'bca_is_dir', 'Path is a folder.', array( 'status' => 400 ) );
	}
	$content = base64_decode( (string) $body['content_base64'], true );
	if ( false === $content ) {
		return new WP_Error( 'bca_bad_base64', 'content_base64 is not valid base64.', array( 'status' => 400 ) );
	}

	$backup = bca_el_backup( $abs );
	if ( false === file_put_contents( $abs, $content, LOCK_EX ) ) {
		return new WP_Error( 'bca_write_failed', 'Could not write the file.', array( 'status' => 500 ) );
	}
	if ( function_exists( 'opcache_invalidate' ) && '.php' === substr( $abs, -4 ) ) {
		opcache_invalidate( $abs, true );
	}

	return array(
		'path'   => ltrim( substr( $abs, strlen( bca_el_root() ) ), '/' ),
		'size'   => filesize( $abs ),
		'sha1'   => sha1_file( $abs ),
		'backup' => $backup,
	);
}

function bca_el_delete_file( WP_REST_Request $r ) {
	$abs = bca_el_resolve( $r->get_param( 'path' ), true );
	if ( is_wp_error( $abs ) ) {
		return $abs;
	}
	if ( ! is_file( $abs ) ) {
		return new WP_Error( 'bca_not_file', 'Only files can be deleted.', array( 'status' => 400 ) );
	}
	// Move the file into the private backup folder instead of copying then
	// unlinking: no extra disk space, and nothing is lost if a step fails.
	$name = str_replace( '/', '__', ltrim( substr( $abs, strlen( bca_el_root() ) ), '/' ) );
	$dest = bca_el_backup_dir() . '/' . gmdate( 'Ymd-His' ) . '--' . $name;
	if ( ! rename( $abs, $dest ) ) {
		return new WP_Error( 'bca_delete_failed', 'Could not move the file to the backup folder. Nothing was changed.', array( 'status' => 500 ) );
	}
	return array( 'deleted' => true, 'backup' => basename( $dest ) );
}
