<?php
/**
 * Must-use plugin for the local two-site test only. Never install on a real site.
 *
 * WordPress's wp_safe_remote_request() refuses 127.0.0.1 and ports other than 80/443/8080; the two
 * test sites run on 127.0.0.1:8081, :8082 and :8083.
 *
 * @package Svmpforge\ProductSync
 */

add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', static fn ( $ports ) => array_merge( (array) $ports, array( 8081, 8082, 8083 ) ) );
