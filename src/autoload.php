<?php
/**
 * Chargement des classes Assidua\*.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Assidua\\';
		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}
		$rel = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		// Code de base, puis code de la version Pro (absent de la version gratuite).
		foreach ( array( __DIR__ . '/' . $rel, dirname( __DIR__ ) . '/pro/src/' . $rel ) as $file ) {
			if ( is_file( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
);
