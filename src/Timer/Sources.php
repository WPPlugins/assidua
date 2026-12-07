<?php
namespace Assidua\Timer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;
use Assidua\Options;

/**
 * Source du temps actif affiché dans les relevés, selon le réglage « timer_source » :
 *  - module  : chronomètre de l'extension seulement ;
 *  - uncanny : historique Uncanny Toolkit seulement ;
 *  - max     : le plus grand des deux, étape par étape (les deux chronomètres tournent en même temps) ;
 *  - sum     : les deux additionnés (Uncanny arrêté quand le chronomètre de l'extension a été mis en service) ;
 *  - auto    : « max » si un historique Uncanny existe, sinon « module ».
 */
class Sources {

	const LABELS = array(
		'auto'    => 'Automatique (le plus grand des deux si un historique Uncanny existe, sinon le chronomètre de l\'extension)',
		'module'  => 'Chronomètre de l\'extension seulement',
		'uncanny' => 'Historique Uncanny Toolkit seulement',
		'max'     => 'Le plus grand des deux, étape par étape (les deux chronomètres tournent)',
		'sum'     => 'Les deux additionnés (Uncanny arrêté à la mise en service de l\'extension)',
	);

	/** @var Db */
	private $db;
	/** @var string|null */
	private $mode;

	public function __construct( Db $db, ?string $mode = null ) {
		$this->db   = $db;
		$this->mode = $mode;
	}

	public function mode(): string {
		$m = $this->mode ?? (string) Options::get( 'timer_source' );
		if ( ! isset( self::LABELS[ $m ] ) || 'auto' === $m ) {
			$m = ( new UncannySource( $this->db ) )->has_data() ? 'max' : 'module';
		}
		return $m;
	}

	/** @return array<int,array<int,int>> [stagiaire][étape] => secondes (clé 0 = hors parcours) */
	public function timers( array $user_ids, int $course_id, array $step_ids ): array {
		$mode = $this->mode();
		$own  = 'uncanny' === $mode ? array() : ( new Store( $this->db ) )->timers( $user_ids, $course_id, $step_ids );
		if ( 'module' === $mode ) {
			return $own;
		}
		$unc = ( new UncannySource( $this->db ) )->timers( $user_ids, $course_id, $step_ids );
		if ( 'uncanny' === $mode ) {
			return $unc;
		}
		$out = $own;
		foreach ( $unc as $uid => $steps ) {
			foreach ( $steps as $step => $sec ) {
				$mine = $out[ $uid ][ $step ] ?? 0;
				$out[ $uid ][ $step ] = 'sum' === $mode ? $mine + $sec : max( $mine, $sec );
			}
		}
		return $out;
	}
}
