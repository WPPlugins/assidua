<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Réglages de l'extension (une seule option) : identité de l'organisme, LMS, typage des quiz, chronomètre.
 * Les relances automatiques gardent leur propre option (voir AutoReminder).
 */
class Options {

	const KEY = 'assidua_settings';

	/** @var array|null cache de la requête */
	private static $cache = null;

	public static function defaults(): array {
		return array(
			// Identité, utilisée à l'écran, dans l'Excel et dans les PDF.
			'org_name'       => '',
			'org_nda'        => '',
			'org_address'    => '',
			'logo_id'        => 0,
			'color_primary'  => '#16295A',
			'color_accent'   => '#0B6E5A',
			'color_alert'    => '#B42318',
			'signature_text' => 'Fait pour servir et valoir ce que de droit. Signature et cachet de l\'organisme.',
			'data_note'      => 'Données issues du LMS, non retouchées. Toute correction est tracée, avec son motif, son auteur et sa date.',
			// LMS : « auto » = le premier LMS pris en charge qui est actif.
			'lms'            => 'auto',
			// Typage des quiz : mots-clés séparés par des virgules (voir QuizTyping).
			'quiz_keywords'  => QuizTyping::DEFAULT_KEYWORDS,
			// Chronomètre.
			'timer_enabled'  => true,
			'timer_source'   => 'auto',
			'idle_timeout'   => 1800,
			// Reprise des dates des groupes LearnDash (champs personnalisés, par exemple ACF « debut » / « fin »).
			'group_start_meta' => '',
			'group_end_meta'   => '',
			// Désinstallation : par défaut, les données (journal, temps, sessions) sont gardées.
			'delete_on_uninstall' => false,
		);
	}

	public static function all(): array {
		if ( null === self::$cache ) {
			$saved       = function_exists( 'get_option' ) ? get_option( self::KEY, array() ) : array();
			self::$cache = self::merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$cache;
	}

	/** @return mixed */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/** Enregistre des valeurs (fusion avec l'existant). */
	public static function update( array $values ): void {
		$all = self::merge( self::all(), $values );
		update_option( self::KEY, $all, false );
		self::$cache = $all;
	}

	/** Pour les tests. */
	public static function set_for_tests( array $values ): void {
		self::$cache = self::merge( self::defaults(), $values );
	}

	/** Nom de l'organisme affiché (réglage, sinon nom du site). */
	public static function org_name(): string {
		$n = trim( (string) self::get( 'org_name' ) );
		if ( '' === $n && function_exists( 'get_bloginfo' ) ) {
			$n = (string) get_bloginfo( 'name' );
		}
		return $n;
	}

	/** Chemin du fichier du logo (pour les PDF), ou null. */
	public static function logo_path(): ?string {
		$id = (int) self::get( 'logo_id' );
		if ( ! $id || ! function_exists( 'get_attached_file' ) ) {
			return null;
		}
		$file = get_attached_file( $id );
		return $file && is_file( $file ) && preg_match( '/\.(png|jpe?g)$/i', $file ) ? $file : null;
	}

	/** « #1F3A5F » → « 1F3A5F » (Excel) ; couleur par défaut si invalide. */
	public static function hex( string $key ): string {
		$v = (string) self::get( $key );
		if ( ! preg_match( '/^#?([0-9a-fA-F]{6})$/', $v, $m ) ) {
			$d = self::defaults();
			preg_match( '/^#?([0-9a-fA-F]{6})$/', $d[ $key ] ?? '#000000', $m );
		}
		return strtoupper( $m[1] );
	}

	/** Couleur en RVB (PDF). @return int[] */
	public static function rgb( string $key ): array {
		$h = self::hex( $key );
		return array( hexdec( substr( $h, 0, 2 ) ), hexdec( substr( $h, 2, 2 ) ), hexdec( substr( $h, 4, 2 ) ) );
	}

	/** Couleur éclaircie (fonds légers), $ratio de blanc entre 0 et 1. */
	public static function tint( string $key, float $ratio ): string {
		$rgb = self::rgb( $key );
		$out = '';
		foreach ( $rgb as $c ) {
			$out .= sprintf( '%02X', (int) round( $c + ( 255 - $c ) * $ratio ) );
		}
		return $out;
	}

	private static function merge( array $base, array $over ): array {
		foreach ( $over as $k => $v ) {
			if ( ! array_key_exists( $k, $base ) ) {
				continue; // clé inconnue : ignorée
			}
			$base[ $k ] = is_array( $base[ $k ] ) && is_array( $v ) ? array_merge( $base[ $k ], $v ) : $v;
		}
		return $base;
	}
}
