<?php
namespace Assidua\Timer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;

/**
 * Historique du chronomètre Uncanny Toolkit (LearnDash) : méta utilisateur « uo_timer_{formation}_{étape} », en secondes.
 * Lecture seule ; sert à reprendre l'existant.
 */
class UncannySource {

	/** @var Db */
	private $db;

	public function __construct( Db $db ) {
		$this->db = $db;
	}

	/** Des données Uncanny existent-elles sur ce site ? */
	public function has_data(): bool {
		return (bool) $this->db->value( "SELECT 1 FROM {$this->db->table('usermeta')} WHERE meta_key LIKE 'uo\_timer\_%' LIMIT 1" );
	}

	/**
	 * Temps actif en secondes, par stagiaire et par étape (clé 0 = temps non rattaché à une étape du parcours).
	 *
	 * @param int[] $user_ids
	 * @param int[] $step_ids étapes connues du parcours
	 * @return array<int,array<int,int>>
	 */
	public function timers( array $user_ids, int $course_id, array $step_ids ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$known = array_flip( array_map( 'intval', $step_ids ) );
		$rows  = $this->db->rows(
			"SELECT user_id, meta_key, meta_value FROM {$this->db->table('usermeta')}
			 WHERE user_id IN (" . Db::in_ints( $user_ids ) . ') AND meta_key LIKE %s',
			array( 'uo\_timer\_' . $course_id . '\_%' )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$step = (int) substr( $r['meta_key'], strlen( 'uo_timer_' . $course_id . '_' ) );
			$sec  = max( 0, (int) $r['meta_value'] );
			$key  = isset( $known[ $step ] ) ? $step : 0;
			$uid  = (int) $r['user_id'];
			$out[ $uid ][ $key ] = ( $out[ $uid ][ $key ] ?? 0 ) + $sec;
		}
		return $out;
	}
}
