<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Lms\Adapter;
use Assidua\Lms\Registry;
use Assidua\Timer\Sources;
use Assidua\Timer\Store;

/**
 * Données de suivi réelles, enregistrées par le LMS, pour un ensemble de stagiaires et une formation.
 * Lecture seule. Accès, validations et quiz viennent du LMS (adaptateur) ; le temps actif vient de la source
 * de temps réglée (chronomètre de l'extension, historique Uncanny).
 */
class LearnerData {

	/** @var Db */
	private $db;
	/** @var Adapter */
	private $lms;

	public function __construct( Db $db, ?Adapter $lms = null ) {
		$this->db  = $db;
		$this->lms = $lms ?? Registry::current( $db );
	}

	/**
	 * Temps actif en secondes, par stagiaire et par étape (clé 0 = temps non rattaché à une étape existante).
	 *
	 * @return array<int,array<int,int>>
	 */
	public function timers( array $user_ids, int $course_id, array $step_ids ): array {
		return ( new Sources( $this->db ) )->timers( $user_ids, $course_id, $step_ids );
	}

	/**
	 * Jours actifs, dernière activité (chronomètre de l'extension) et connexions pendant la période.
	 *
	 * @return array<int,array{active_days:int,last_beat:?int,logins:int,last_login:?int}>
	 */
	public function engagement( array $user_ids, int $course_id, ?int $from = null, ?int $to = null ): array {
		return ( new Store( $this->db ) )->engagement( $user_ids, $course_id, $from, $to );
	}

	/**
	 * Premier accès et validation par étape, d'après le LMS ; le premier accès est complété (ou avancé)
	 * par le chronomètre de l'extension quand le LMS ne le note pas (Tutor LMS) ou le note plus tard.
	 */
	public function activity( array $user_ids, int $course_id ): array {
		$out = $this->lms->activity( $user_ids, $course_id );
		foreach ( ( new Store( $this->db ) )->first_access( $user_ids, $course_id ) as $uid => $steps ) {
			foreach ( $steps as $step => $first ) {
				if ( ! $step ) {
					continue;
				}
				$cur = $out[ $uid ][ $step ] ?? array( 'first' => null, 'completed' => null );
				if ( ! $cur['first'] || $first < $cur['first'] ) {
					$cur['first'] = $first;
				}
				$out[ $uid ][ $step ] = $cur;
			}
		}
		return $out;
	}

	public function quiz_attempts( array $user_ids, int $course_id ): array {
		return $this->lms->quiz_attempts( $user_ids, $course_id );
	}

	public function course_completed( array $user_ids, int $course_id ): array {
		return $this->lms->course_completed( $user_ids, $course_id );
	}
}
