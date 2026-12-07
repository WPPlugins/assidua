<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accès en lecture à la base, via $wpdb en production.
 * Les tests fournissent un objet compatible (prepare, get_results, get_col, get_var, prefix).
 */
class Db {

	/** @var object */
	private $wpdb;

	public function __construct( $wpdb = null ) {
		if ( null === $wpdb ) {
			global $wpdb;
		}
		$this->wpdb = $wpdb;
	}

	public function table( string $name ): string {
		return $this->wpdb->prefix . $name;
	}

	/** Requête préparée (texte SQL). */
	public function prepare( string $sql, array $args ): string {
		return $this->wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
	}

	/** @return array<int,array<string,mixed>> */
	public function rows( string $sql, array $args = array() ): array {
		$q = $args ? $this->wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
		return (array) $this->wpdb->get_results( $q, ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
	}

	/** @return array<int,string> */
	public function col( string $sql, array $args = array() ): array {
		$q = $args ? $this->wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
		return (array) $this->wpdb->get_col( $q ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
	}

	/** @return string|null */
	public function value( string $sql, array $args = array() ) {
		$q = $args ? $this->wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
		return $this->wpdb->get_var( $q ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- requête préparée par l'appelant ou limitée à des entiers.
	}

	/** Titres de contenus. @return array<int,string> */
	public function titles( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		$rows = $this->rows( "SELECT ID, post_title FROM {$this->table('posts')} WHERE ID IN (" . self::in_ints( $ids ) . ')' );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['ID'] ] = (string) $r['post_title'];
		}
		return $out;
	}

	/** Désérialisation sûre (aucun objet). */
	public static function unserialize( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$v = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore
		return false === $v && 'b:0;' !== $value ? null : $v;
	}

	/** Liste d'entiers pour une clause IN (valeurs déjà converties en entiers). */
	public static function in_ints( array $ids ): string {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		return $ids ? implode( ',', $ids ) : '0';
	}
}
