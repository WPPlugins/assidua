<?php
namespace Assidua\Timer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;

/**
 * Stockage du chronomètre intégré et des connexions.
 *  - {préfixe}assidua_time   : temps actif par stagiaire, formation, étape et jour (une ligne par jour) ;
 *  - {préfixe}assidua_events : connexions au site (une ligne par connexion).
 * Cette classe installe les tables et lit les temps enregistrés ; l'enregistrement (chronomètre intégré)
 * appartient à Assidua Pro. Les secondes ne sont jamais réécrites à la baisse.
 */
class Store {

	const TIME_TABLE   = 'assidua_time';
	const EVENTS_TABLE = 'assidua_events';
	const DB_VERSION   = '2';
	const OPTION       = 'assidua_timer_db_version';
	const SINCE_OPTION = 'assidua_timer_since';
	const LAST_BEAT    = '_assidua_last_beat';

	/** Plafond d'un signal, en secondes (intervalle de 30 s + marge). */
	const MAX_BEAT = 45;

	/** @var Db */
	protected $db;

	public function __construct( Db $db ) {
		$this->db = $db;
	}

	public static function create_sql( string $prefix, string $collate = '' ): array {
		return array(
			"CREATE TABLE {$prefix}" . self::TIME_TABLE . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  course_id bigint(20) unsigned NOT NULL,
  step_id bigint(20) unsigned NOT NULL DEFAULT 0,
  day date NOT NULL,
  seconds int(11) unsigned NOT NULL DEFAULT 0,
  first_beat int(11) unsigned NOT NULL DEFAULT 0,
  last_beat int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY user_step_day (user_id,course_id,step_id,day),
  KEY course_day (course_id,day)
) $collate;",
			"CREATE TABLE {$prefix}" . self::EVENTS_TABLE . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'login',
  created_at int(11) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY user_time (user_id,created_at)
) $collate;",
		);
	}

	public static function install(): void {
		global $wpdb;
		if ( get_option( self::OPTION ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::create_sql( $wpdb->prefix, $wpdb->get_charset_collate() ) as $sql ) {
			dbDelta( $sql );
		}
		if ( ! get_option( self::SINCE_OPTION ) ) {
			update_option( self::SINCE_OPTION, time(), false );
		}
		update_option( self::OPTION, self::DB_VERSION, false );
	}

	public function ready(): bool {
		return (bool) $this->db->value( 'SHOW TABLES LIKE %s', array( $this->db->table( self::TIME_TABLE ) ) );
	}

	/**
	 * Temps actif mesuré par l'extension, par stagiaire et par étape (clé 0 = page de la formation ou étape hors parcours).
	 *
	 * @return array<int,array<int,int>>
	 */
	public function timers( array $user_ids, int $course_id, array $step_ids ): array {
		if ( ! $user_ids || ! $this->ready() ) {
			return array();
		}
		$known = array_flip( array_map( 'intval', $step_ids ) );
		$rows  = $this->db->rows(
			"SELECT user_id, step_id, SUM(seconds) AS s FROM {$this->db->table(self::TIME_TABLE)}
			 WHERE course_id = %d AND user_id IN (" . Db::in_ints( $user_ids ) . ') GROUP BY user_id, step_id',
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$uid  = (int) $r['user_id'];
			$key  = isset( $known[ (int) $r['step_id'] ] ) ? (int) $r['step_id'] : 0;
			$out[ $uid ][ $key ] = ( $out[ $uid ][ $key ] ?? 0 ) + (int) $r['s'];
		}
		return $out;
	}

	/**
	 * Premier accès mesuré par le chronomètre, par stagiaire et par étape.
	 *
	 * @return array<int,array<int,int>>
	 */
	public function first_access( array $user_ids, int $course_id ): array {
		if ( ! $user_ids || ! $this->ready() ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, step_id, MIN(NULLIF(first_beat, 0)) AS first FROM {$this->db->table(self::TIME_TABLE)}
			 WHERE course_id = %d AND user_id IN (" . Db::in_ints( $user_ids ) . ') GROUP BY user_id, step_id',
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			if ( $r['first'] ) {
				$out[ (int) $r['user_id'] ][ (int) $r['step_id'] ] = (int) $r['first'];
			}
		}
		return $out;
	}

	/**
	 * Indicateurs d'engagement (indicateur 19) : jours actifs et dernière activité sur la formation,
	 * connexions au site pendant la période donnée.
	 *
	 * @return array<int,array{active_days:int,last_beat:?int,logins:int,last_login:?int}>
	 */
	public function engagement( array $user_ids, int $course_id, ?int $from = null, ?int $to = null ): array {
		$out = array();
		foreach ( $user_ids as $u ) {
			$out[ (int) $u ] = array( 'active_days' => 0, 'last_beat' => null, 'logins' => 0, 'last_login' => null );
		}
		if ( ! $user_ids || ! $this->ready() ) {
			return $out;
		}
		$in   = Db::in_ints( $user_ids );
		$rows = $this->db->rows(
			"SELECT user_id, COUNT(DISTINCT day) AS days, MAX(last_beat) AS last FROM {$this->db->table(self::TIME_TABLE)}
			 WHERE course_id = %d AND seconds > 0 AND user_id IN ($in) GROUP BY user_id",
			array( $course_id )
		);
		foreach ( $rows as $r ) {
			$out[ (int) $r['user_id'] ]['active_days'] = (int) $r['days'];
			$out[ (int) $r['user_id'] ]['last_beat']   = $r['last'] ? (int) $r['last'] : null;
		}
		$rows = $this->db->rows(
			"SELECT user_id, COUNT(*) AS n, MAX(created_at) AS last FROM {$this->db->table(self::EVENTS_TABLE)}
			 WHERE kind = 'login' AND user_id IN ($in) AND created_at BETWEEN %d AND %d GROUP BY user_id",
			array( $from ?? 0, $to ?? 2147483647 )
		);
		foreach ( $rows as $r ) {
			$out[ (int) $r['user_id'] ]['logins']     = (int) $r['n'];
			$out[ (int) $r['user_id'] ]['last_login'] = $r['last'] ? (int) $r['last'] : null;
		}
		return $out;
	}
}
