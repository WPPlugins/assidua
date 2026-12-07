<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Lms\Registry;

/**
 * Assemble les données d'une session : assiduité étape par étape, résultats, synthèse, stagiaires à relancer.
 * Aucune valeur n'est inventée ni complétée : seules les données enregistrées par le LMS sont restituées.
 * Les dates sont des horodatages Unix ; la mise en forme est faite à l'affichage.
 */
class SessionReport {

	const STATUS_DONE        = 'termine';
	const STATUS_IN_PROGRESS = 'en_cours';
	const STATUS_NOT_STARTED = 'non_commence';

	/** @var Db */
	private $db;
	/** @var SessionRepository */
	private $sessions;
	/** @var CourseStructure */
	private $structure;
	/** @var LearnerData */
	private $data;
	/** @var Corrections */
	private $corrections;

	public function __construct( Db $db ) {
		$this->db          = $db;
		$this->sessions    = new SessionRepository( $db );
		$this->corrections = new Corrections( $db );
	}

	/**
	 * @param int $session_id session de l'extension
	 * @param int $now        horodatage de référence pour « à relancer » (édition du relevé)
	 */
	public function build( int $session_id, int $now ): ?array {
		$session = $this->sessions->get( $session_id );
		if ( ! $session ) {
			return null;
		}
		$lms             = Registry::current( $this->db, (string) $session['lms'] );
		$this->structure = new CourseStructure( $this->db, $lms );
		$this->data      = new LearnerData( $this->db, $lms );
		$session['lms_label'] = $lms->label();
		$courses = array();
		foreach ( $session['courses'] as $course_id ) {
			$courses[] = $this->course( $session, $course_id, $now );
		}
		return array( 'session' => $session, 'generated_at' => $now, 'courses' => $courses );
	}

	private function course( array $session, int $course_id, int $now ): array {
		$users = $session['users'];
		$steps = array_values(
			array_filter(
				$this->structure->steps( $course_id ),
				static function ( $s ) { return CourseStructure::IGNORED !== $s['quiz_type']; }
			)
		);
		$step_ids  = array_column( $steps, 'id' );
		$timers    = $this->data->timers( $users, $course_id, $step_ids );
		$activity  = $this->data->activity( $users, $course_id );
		$attempts  = $this->data->quiz_attempts( $users, $course_id );
		$completed = $this->data->course_completed( $users, $course_id );
		$corr      = $this->corrections->for_course( $users, $course_id, (int) $session['id'] );
		$from      = $session['debut'] ? (int) strtotime( $session['debut'] . ' 00:00:00' ) : null;
		$to        = $session['fin'] ? (int) strtotime( $session['fin'] . ' 23:59:59' ) : null;
		$engage    = $this->data->engagement( $users, $course_id, $from, $to );
		$total     = count( $steps );

		$learners = array();
		foreach ( $users as $uid ) {
			$l               = $this->learner( $uid, $steps, $total, $timers[ $uid ] ?? array(), $activity[ $uid ] ?? array(), $attempts[ $uid ] ?? array(), $completed[ $uid ] ?? null, $corr['by_step'][ $uid ] ?? array(), $corr['manual'][ $uid ] ?? array() );
			$l['followups']  = $corr['followups'][ $uid ] ?? array();
			$l['exit']       = isset( $corr['exits'][ $uid ] ) ? self::exit_info( $corr['exits'][ $uid ] ) : null;
			$e               = $engage[ $uid ] ?? array( 'active_days' => 0, 'last_beat' => null, 'logins' => 0, 'last_login' => null );
			$l['active_days'] = $e['active_days'];
			$l['logins']      = $e['logins'];
			$l['last_login']  = $e['last_login'];
			if ( $e['last_beat'] && ( ! $l['last_activity'] || $e['last_beat'] > $l['last_activity'] ) ) {
				$l['last_activity'] = $e['last_beat'];
			}
			$learners[]      = $l;
		}
		return array(
			'course_id' => $course_id,
			'steps'     => $steps,
			'learners'  => $learners,
			'summary'   => self::summary( $learners, $session['hours'] ?? null ),
			'to_follow'   => self::to_follow( $session, $learners, $now ),
			'corrections' => $corr['entries'],
		);
	}

	private function learner( int $uid, array $steps, int $total, array $timer, array $act, array $attempts, ?int $course_done, array $corr, array $manual = array() ): array {
		$rows      = array();
		$validated = 0;
		$manual_n  = 0;
		$time      = 0;
		$measured  = 0;
		$last      = null;
		foreach ( $steps as $s ) {
			$a    = $act[ $s['id'] ] ?? array( 'first' => null, 'completed' => null );
			$raw  = $timer[ $s['id'] ] ?? 0;
			$fix  = $corr[ $s['id'] ] ?? 0;
			$sec  = max( 0, $raw + $fix );
			$done = null !== $a['completed'];
			$measured += $raw;
			// Validation manuelle tracée au journal, toujours en vigueur et confirmée par le LMS.
			$is_manual = $done && isset( $manual[ $s['id'] ] );
			if ( $done ) {
				$validated++;
				$manual_n += $is_manual ? 1 : 0;
			}
			$time += $sec;
			foreach ( array( $a['first'], $a['completed'] ) as $t ) {
				if ( $t && ( null === $last || $t > $last ) ) {
					$last = $t;
				}
			}
			$rows[] = array(
				'step_id'     => $s['id'],
				'title'       => $s['title'],
				'type'        => $s['type'],
				'quiz_type'   => $s['quiz_type'],
				'first'       => $a['first'],
				'completed'   => $a['completed'],
				'seconds'     => $sec,
				'measured'    => $raw,
				'correction'  => $fix,
				'manual'      => $is_manual ? array( 'reason' => $manual[ $s['id'] ]['reason'], 'author_id' => $manual[ $s['id'] ]['author_id'], 'created_at' => $manual[ $s['id'] ]['created_at'] ) : null,
				'status'      => $done ? self::STATUS_DONE : ( ( $a['first'] || $raw > 0 ) ? self::STATUS_IN_PROGRESS : self::STATUS_NOT_STARTED ),
				'progression' => $total ? round( 100 * $validated / $total ) : 0,
			);
		}
		$unassigned = $timer[0] ?? 0;
		$time      += $unassigned;
		$measured  += $unassigned;

		if ( $course_done || ( $total && $validated === $total ) ) {
			$status = self::STATUS_DONE;
		} elseif ( $validated > 0 || $measured > 0 || $last ) {
			$status = self::STATUS_IN_PROGRESS;
		} else {
			$status = self::STATUS_NOT_STARTED;
		}
		return array(
			'user_id'            => $uid,
			'steps'              => $rows,
			'unassigned_seconds' => $unassigned,
			'seconds'            => $time,
			'measured_seconds'   => $measured,
			'validated'          => $validated,
			'validated_manually' => $manual_n,
			'total'              => $total,
			'progression'        => $total ? round( 100 * $validated / $total ) : 0,
			'status'             => $status,
			'course_completed'   => $course_done,
			'last_activity'      => $last,
			'results'            => self::results( $steps, $attempts ),
		);
	}

	/**
	 * Résultats : pré-test = première tentative ; quiz de module et post-test = dernière tentative ;
	 * satisfaction = date de réponse. Nombre de tentatives conservé pour chaque quiz.
	 */
	private static function results( array $steps, array $attempts ): array {
		$out = array( 'pre_test' => null, 'modules' => array(), 'post_test' => null, 'satisfaction' => null, 'evolution' => null );
		foreach ( $steps as $s ) {
			if ( 'quiz' !== $s['type'] ) {
				continue;
			}
			$list = $attempts[ $s['id'] ] ?? array();
			$pick = $list ? ( CourseStructure::PRE_TEST === $s['quiz_type'] ? $list[0] : $list[ count( $list ) - 1 ] ) : null;
			$cell = $pick ? array( 'quiz_id' => $s['id'], 'percentage' => $pick['percentage'], 'pass' => $pick['pass'], 'date' => $pick['completed'], 'attempts' => count( $list ) )
				: array( 'quiz_id' => $s['id'], 'percentage' => null, 'pass' => null, 'date' => null, 'attempts' => 0 );
			switch ( $s['quiz_type'] ) {
				case CourseStructure::PRE_TEST:
					if ( null === $out['pre_test'] || null === $out['pre_test']['percentage'] ) {
						$out['pre_test'] = $cell;
					}
					break;
				case CourseStructure::POST_TEST:
					if ( null === $out['post_test'] || null !== $cell['percentage'] ) {
						$out['post_test'] = $cell;
					}
					break;
				case CourseStructure::SATISFACTION:
					$out['satisfaction'] = array( 'quiz_id' => $s['id'], 'answered' => $pick ? $pick['completed'] : null );
					break;
				default:
					$out['modules'][] = $cell;
			}
		}
		if ( isset( $out['pre_test']['percentage'], $out['post_test']['percentage'] ) ) {
			$out['evolution'] = round( $out['post_test']['percentage'] - $out['pre_test']['percentage'], 1 );
		}
		return $out;
	}

	/** Méthode de calcul du taux de réalisation (indicateur 2), reprise dans les exports. */
	const COMPLETION_METHOD = 'Taux de réalisation = étapes validées par l\'ensemble des stagiaires inscrits (leçons, chapitres, quiz, devoirs) / (étapes prévues × nombre de stagiaires inscrits). Une étape validée manuellement compte, avec son motif au journal. Les stagiaires sortis restent comptés. Méthode du guide de lecture Qualiopi V10 pour la formation à distance (indicateur 2).';

	private static function summary( array $learners, ?float $hours = null ): array {
		$count = array( self::STATUS_DONE => 0, self::STATUS_IN_PROGRESS => 0, self::STATUS_NOT_STARTED => 0 );
		$done  = array();
		$pre   = $post = $evo = array();
		$sat   = 0;
		foreach ( $learners as $l ) {
			$count[ $l['status'] ]++;
			if ( self::STATUS_DONE === $l['status'] ) {
				$done[] = $l['seconds'];
			}
			if ( isset( $l['results']['pre_test']['percentage'] ) ) {
				$pre[] = $l['results']['pre_test']['percentage'];
			}
			if ( isset( $l['results']['post_test']['percentage'] ) ) {
				$post[] = $l['results']['post_test']['percentage'];
			}
			if ( null !== $l['results']['evolution'] ) {
				$evo[] = $l['results']['evolution'];
			}
			if ( ! empty( $l['results']['satisfaction']['answered'] ) ) {
				$sat++;
			}
		}
		$avg = static function ( array $v ) { return $v ? round( array_sum( $v ) / count( $v ), 1 ) : null; };
		return array(
			'enrolled'                 => count( $learners ),
			'by_status'                => $count,
			'avg_seconds_completed'    => $done ? (int) round( array_sum( $done ) / count( $done ) ) : null,
			'avg_pre_test'             => $avg( $pre ),
			'avg_post_test'            => $avg( $post ),
			'avg_evolution'            => $avg( $evo ),
			'satisfaction_responses'   => $sat,
			'avg_active_days'          => $avg( array_column( $learners, 'active_days' ) ),
			// Heures prévues / réalisées (indicateur 32 : suivi des heures non réalisées). Réalisé = temps actif retenu.
			'planned_hours'            => $hours,
			'realized_seconds'         => array_sum( array_column( $learners, 'seconds' ) ),
			'not_realized_seconds'     => null === $hours ? null : array_sum( array_map( static function ( $l ) use ( $hours ) { return max( 0, (int) round( $hours * 3600 ) - ( $l['seconds'] - $l['seconds'] % 60 ) ); }, $learners ) ),
			'logins'                   => array_sum( array_column( $learners, 'logins' ) ),
			'manual_validations'       => array_sum( array_column( $learners, 'validated_manually' ) ),
			'followups'                => array_sum( array_map( 'count', array_column( $learners, 'followups' ) ) ),
			'exits'                    => self::exits_summary( $learners ),
			// Taux de réalisation (guide Qualiopi V10, indicateur 2, e-learning) : étapes validées / étapes prévues.
			'completion_rate'          => self::completion_rate( $learners ),
		);
	}

	private static function completion_rate( array $learners ): ?float {
		$v = $t = 0;
		foreach ( $learners as $l ) {
			$v += $l['validated'];
			$t += $l['total'];
		}
		return $t ? round( 100 * $v / $t, 1 ) : null;
	}

	/** @return array{type:string,cause:string,date:string,comment:string,author_id:int,created_at:string} */
	private static function exit_info( array $e ): array {
		list( $type, $cause ) = array_pad( explode( '|', $e['detail'], 2 ), 2, '' );
		return array( 'type' => $type, 'cause' => $cause, 'date' => (string) $e['event_date'], 'comment' => $e['reason'], 'author_id' => $e['author_id'], 'created_at' => $e['created_at'] );
	}

	/** Sorties de la session par type et par cause (indicateur 32). */
	private static function exits_summary( array $learners ): array {
		$out = array( 'abandon' => 0, 'desistement' => 0, 'causes' => array() );
		foreach ( $learners as $l ) {
			if ( ! empty( $l['exit'] ) ) {
				$out[ $l['exit']['type'] ] = ( $out[ $l['exit']['type'] ] ?? 0 ) + 1;
				$out['causes'][ $l['exit']['cause'] ] = ( $out['causes'][ $l['exit']['cause'] ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Stagiaires à relancer : session e-learning en cours, stagiaire non terminé dont la progression
	 * est inférieure à la part de la session déjà écoulée. Aucune relance automatique : liste pour l'équipe.
	 */
	private static function to_follow( array $session, array $learners, int $now ): array {
		$none = array( 'elapsed' => null, 'learners' => array() );
		if ( ! SessionRepository::is_online( $session ) || ! $session['debut'] || ! $session['fin'] ) {
			return $none;
		}
		$start = strtotime( $session['debut'] . ' 00:00:00' );
		$end   = strtotime( $session['fin'] . ' 23:59:59' );
		if ( $now < $start || $now > $end ) {
			return $none;
		}
		$elapsed = 100 * ( $now - $start ) / max( 1, $end - $start );
		$out     = array();
		foreach ( $learners as $l ) {
			if ( self::STATUS_DONE !== $l['status'] && ! $l['exit'] && $l['progression'] < $elapsed ) {
				$out[] = array(
					'last_followup' => $l['followups'] ? end( $l['followups'] ) : null,
					'followups'     => count( $l['followups'] ),
					'user_id'       => $l['user_id'],
					'status'        => $l['status'],
					'progression'   => $l['progression'],
					'last_activity' => $l['last_activity'],
					'days_left'     => (int) floor( ( $end - $now ) / DAY_IN_SECONDS ),
				);
			}
		}
		return array( 'elapsed' => round( $elapsed ), 'learners' => $out );
	}
}
