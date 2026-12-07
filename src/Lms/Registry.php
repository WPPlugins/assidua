<?php
namespace Assidua\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;
use Assidua\Options;

/**
 * Les LMS pris en charge et celui qui est utilisé.
 */
class Registry {

	/** @var array<string,Adapter>|null */
	private static $adapters = null;

	/** Pour les tests : remplace la liste des adaptateurs. @param Adapter[] $adapters */
	public static function set( array $adapters ): void {
		self::$adapters = array();
		foreach ( $adapters as $a ) {
			self::$adapters[ $a->id() ] = $a;
		}
	}

	/** @return array<string,Adapter> tous les LMS pris en charge */
	public static function all( ?Db $db = null ): array {
		if ( null === self::$adapters ) {
			$db             = $db ?? new Db();
			self::$adapters = array();
			foreach ( array( 'LearnDashAdapter', 'TutorAdapter', 'LearnPressAdapter' ) as $cls ) {
				$fq = __NAMESPACE__ . '\\' . $cls;
				if ( class_exists( $fq ) ) {
					$a                          = new $fq( $db );
					self::$adapters[ $a->id() ] = $a;
				}
			}
		}
		return self::$adapters;
	}

	/** @return array<string,Adapter> LMS actifs sur ce site */
	public static function active( ?Db $db = null ): array {
		return array_filter( self::all( $db ), static function ( Adapter $a ) { return $a->is_active(); } );
	}

	public static function get( string $id, ?Db $db = null ): ?Adapter {
		$all = self::all( $db );
		return $all[ $id ] ?? null;
	}

	/**
	 * LMS à utiliser : celui d'une session s'il est donné, sinon le réglage, sinon le premier actif.
	 * Ne renvoie jamais null : à défaut, LearnDash (lectures vides si absent).
	 */
	public static function current( ?Db $db = null, string $id = '' ): Adapter {
		$all    = self::all( $db );
		$choice = $id ?: (string) Options::get( 'lms' );
		if ( $choice && 'auto' !== $choice && isset( $all[ $choice ] ) ) {
			return $all[ $choice ];
		}
		foreach ( $all as $a ) {
			if ( $a->is_active() ) {
				return $a;
			}
		}
		return reset( $all );
	}
}
