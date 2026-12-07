<?php
namespace Assidua\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;

/**
 * Tutor LMS. Lecture directe en base :
 *  - parcours : sujets (« topics », enfants de la formation) puis leur contenu dans l'ordre (leçons, quiz, devoirs) ;
 *    les sujets ne sont pas des étapes à valider : leur titre est gardé comme « section » ;
 *  - inscriptions : contenus « tutor_enrolled » (parent = formation, auteur = stagiaire, statut « completed ») ;
 *  - leçons validées : méta utilisateur « _tutor_completed_lesson_id_{leçon} » (heure locale du site) ;
 *  - quiz : table tutor_quiz_attempts (une tentative terminée vaut validation, comme dans Tutor) ;
 *  - devoirs : commentaires « tutor_assignment » au statut « submitted » ;
 *  - fin de formation : commentaire « course_completed ».
 * Tutor ne note pas le premier accès à une leçon : il vient du chronomètre de l'extension (voir LearnerData).
 */
class TutorAdapter implements Adapter {

	const CONTENT_TYPES = array(
		'lesson'            => 'lesson',
		'tutor_quiz'        => 'quiz',
		'tutor_assignments' => 'assignment',
	);

	/** @var Db */
	private $db;
	/** @var bool|null forcé par les tests */
	private $active;

	public function __construct( Db $db, ?bool $active = null ) {
		$this->db     = $db;
		$this->active = $active;
	}

	public function id(): string {
		return 'tutor';
	}

	public function label(): string {
		return 'Tutor LMS';
	}

	public function is_active(): bool {
		return null !== $this->active ? $this->active : ( defined( 'TUTOR_VERSION' ) || function_exists( 'tutor' ) );
	}

	private function course_type(): string {
		return function_exists( 'tutor' ) && ! empty( tutor()->course_post_type ) ? (string) tutor()->course_post_type : 'courses';
	}

	private function lesson_type(): string {
		return function_exists( 'tutor' ) && ! empty( tutor()->lesson_post_type ) ? (string) tutor()->lesson_post_type : 'lesson';
	}

	/** Types de contenu étapes : [type WordPress => type de l'extension]. */
	private function content_types(): array {
		$types = self::CONTENT_TYPES;
		$lesson = $this->lesson_type();
		if ( 'lesson' !== $lesson ) {
			unset( $types['lesson'] );
			$types[ $lesson ] = 'lesson';
		}
		return $types;
	}

	public function courses(): array {
		$rows = $this->db->rows(
			"SELECT ID, post_title FROM {$this->db->table('posts')} WHERE post_type = %s AND post_status IN ('publish','private') ORDER BY post_title",
			array( $this->course_type() )
		);
		return array_map( 'strval', array_column( $rows, 'post_title', 'ID' ) );
	}

	public function steps( int $course_id ): array {
		$p      = $this->db->table( 'posts' );
		$topics = $this->db->rows(
			"SELECT ID, post_title FROM $p WHERE post_parent = %d AND post_type = 'topics' AND post_status IN ('publish','private') ORDER BY menu_order, ID",
			array( $course_id )
		);
		if ( ! $topics ) {
			return array();
		}
		$types = $this->content_types();
		$in    = implode( ',', array_map( static function ( $t ) { return "'" . preg_replace( '/[^a-z0-9_\-]/i', '', $t ) . "'"; }, array_keys( $types ) ) );
		$items = $this->db->rows(
			"SELECT ID, post_title, post_type, post_parent FROM $p
			 WHERE post_parent IN (" . Db::in_ints( array_column( $topics, 'ID' ) ) . ") AND post_type IN ($in) AND post_status IN ('publish','private')
			 ORDER BY menu_order, ID"
		);
		$by_topic = array();
		foreach ( $items as $it ) {
			$by_topic[ (int) $it['post_parent'] ][] = $it;
		}
		$out = array();
		foreach ( $topics as $t ) {
			foreach ( $by_topic[ (int) $t['ID'] ] ?? array() as $it ) {
				$out[] = array(
					'id'      => (int) $it['ID'],
					'type'    => $types[ $it['post_type'] ],
					'parent'  => 0,
					'depth'   => 0,
					'title'   => (string) $it['post_title'],
					'section' => (string) $t['post_title'],
				);
			}
		}
		return $out;
	}

	public function enrolled_users( int $course_id ): array {
		$ids = array_map(
			'intval',
			$this->db->col(
				"SELECT DISTINCT post_author FROM {$this->db->table('posts')} WHERE post_type = 'tutor_enrolled' AND post_parent = %d AND post_status = 'completed' ORDER BY post_author",
				array( $course_id )
			)
		);
		sort( $ids );
		return $ids;
	}

	public function native_groups(): array {
		return array();
	}

	public function activity( array $user_ids, int $course_id ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$steps = $this->steps( $course_id );
		$by    = array();
		foreach ( $steps as $s ) {
			$by[ $s['type'] ][] = $s['id'];
		}
		$out = array();
		$in  = Db::in_ints( $user_ids );
		// Leçons : méta « _tutor_completed_lesson_id_{id} » = heure locale du site (tutor_time()).
		if ( ! empty( $by['lesson'] ) ) {
			$keys = array_map( static function ( $id ) { return "'_tutor_completed_lesson_id_" . (int) $id . "'"; }, $by['lesson'] );
			$rows = $this->db->rows(
				"SELECT user_id, meta_key, meta_value FROM {$this->db->table('usermeta')} WHERE user_id IN ($in) AND meta_key IN (" . implode( ',', $keys ) . ')'
			);
			foreach ( $rows as $r ) {
				$ts = self::local_ts_to_unix( (int) $r['meta_value'] );
				$id = (int) substr( $r['meta_key'], strlen( '_tutor_completed_lesson_id_' ) );
				$out[ (int) $r['user_id'] ][ $id ] = array( 'first' => $ts, 'completed' => $ts );
			}
		}
		// Quiz : première tentative commencée, première tentative terminée.
		if ( ! empty( $by['quiz'] ) && $this->has_table( 'tutor_quiz_attempts' ) ) {
			$rows = $this->db->rows(
				"SELECT user_id, quiz_id, MIN(attempt_started_at) AS first,
				        MIN(CASE WHEN attempt_status <> 'attempt_started' THEN COALESCE(attempt_ended_at, attempt_started_at) END) AS done
				 FROM {$this->db->table('tutor_quiz_attempts')}
				 WHERE user_id IN ($in) AND quiz_id IN (" . Db::in_ints( $by['quiz'] ) . ') GROUP BY user_id, quiz_id'
			);
			foreach ( $rows as $r ) {
				$out[ (int) $r['user_id'] ][ (int) $r['quiz_id'] ] = array( 'first' => self::local_dt_to_unix( $r['first'] ), 'completed' => self::local_dt_to_unix( $r['done'] ) );
			}
		}
		// Devoirs : premier envoi.
		if ( ! empty( $by['assignment'] ) ) {
			$rows = $this->db->rows(
				"SELECT user_id, comment_post_ID AS id, MIN(comment_date_gmt) AS done FROM {$this->db->table('comments')}
				 WHERE comment_type = 'tutor_assignment' AND comment_approved = 'submitted' AND user_id IN ($in) AND comment_post_ID IN (" . Db::in_ints( $by['assignment'] ) . ')
				 GROUP BY user_id, comment_post_ID'
			);
			foreach ( $rows as $r ) {
				$ts = self::gmt_dt_to_unix( $r['done'] );
				$out[ (int) $r['user_id'] ][ (int) $r['id'] ] = array( 'first' => $ts, 'completed' => $ts );
			}
		}
		return $out;
	}

	public function quiz_attempts( array $user_ids, int $course_id ): array {
		if ( ! $user_ids || ! $this->has_table( 'tutor_quiz_attempts' ) ) {
			return array();
		}
		$quiz_ids = array_column( array_filter( $this->steps( $course_id ), static function ( $s ) { return 'quiz' === $s['type']; } ), 'id' );
		if ( ! $quiz_ids ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT attempt_id, user_id, quiz_id, total_marks, earned_marks, attempt_status, attempt_started_at, attempt_ended_at, result
			 FROM {$this->db->table('tutor_quiz_attempts')}
			 WHERE user_id IN (" . Db::in_ints( $user_ids ) . ') AND quiz_id IN (' . Db::in_ints( $quiz_ids ) . ")
			   AND attempt_status <> 'attempt_started'
			 ORDER BY attempt_ended_at, attempt_id"
		);
		$out = array();
		foreach ( $rows as $r ) {
			$total = (float) $r['total_marks'];
			$pct   = $total > 0 ? round( 100 * (float) $r['earned_marks'] / $total, 1 ) : 0.0;
			$start = self::local_dt_to_unix( $r['attempt_started_at'] );
			$end   = self::local_dt_to_unix( $r['attempt_ended_at'] );
			$out[ (int) $r['user_id'] ][ (int) $r['quiz_id'] ][] = array(
				'percentage' => $pct,
				'pass'       => 'pass' === $r['result'],
				'started'    => $start,
				'completed'  => $end ?? $start,
				'timespent'  => $start && $end ? (float) max( 0, $end - $start ) : null,
			);
		}
		return $out;
	}

	public function course_completed( array $user_ids, int $course_id ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, MIN(comment_date_gmt) AS done FROM {$this->db->table('comments')}
			 WHERE comment_type = 'course_completed' AND comment_post_ID = %d AND user_id IN (" . Db::in_ints( $user_ids ) . ')
			 GROUP BY user_id',
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$ts = self::gmt_dt_to_unix( $r['done'] );
			if ( $ts ) {
				$out[ (int) $r['user_id'] ] = $ts;
			}
		}
		return $out;
	}

	public function locate( int $post_id ): ?array {
		$row = $this->db->rows( "SELECT post_type, post_parent FROM {$this->db->table('posts')} WHERE ID = %d", array( $post_id ) );
		if ( ! $row ) {
			return null;
		}
		$type = (string) $row[0]['post_type'];
		if ( $this->course_type() === $type ) {
			return array( 'course' => $post_id, 'step' => 0 );
		}
		if ( ! isset( $this->content_types()[ $type ] ) ) {
			return null;
		}
		$topic  = (int) $row[0]['post_parent'];
		$course = $topic ? $this->db->rows( "SELECT post_type, post_parent FROM {$this->db->table('posts')} WHERE ID = %d", array( $topic ) ) : array();
		if ( $course && 'topics' === $course[0]['post_type'] && (int) $course[0]['post_parent'] ) {
			return array( 'course' => (int) $course[0]['post_parent'], 'step' => $post_id );
		}
		return null;
	}

	public function is_complete( int $user_id, int $course_id, int $step_id ): bool {
		return (bool) $this->db->value(
			"SELECT 1 FROM {$this->db->table('usermeta')} WHERE user_id = %d AND meta_key = %s LIMIT 1",
			array( $user_id, '_tutor_completed_lesson_id_' . $step_id )
		);
	}

	private function has_table( string $name ): bool {
		static $cache = array();
		if ( ! isset( $cache[ $name ] ) ) {
			$cache[ $name ] = (bool) $this->db->value( 'SHOW TABLES LIKE %s', array( $this->db->table( $name ) ) );
		}
		return $cache[ $name ];
	}

	/* --------------------------------------------------------------- Dates */

	private static function tz(): \DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( date_default_timezone_get() );
	}

	/** Horodatage « heure locale du site » (tutor_time()) → horodatage Unix. */
	public static function local_ts_to_unix( int $v ): ?int {
		if ( $v <= 0 ) {
			return null;
		}
		$offset = self::tz()->getOffset( new \DateTime( '@' . $v ) );
		return $v - $offset;
	}

	/** Date « heure locale du site » (AAAA-MM-JJ HH:MM:SS) → horodatage Unix. */
	public static function local_dt_to_unix( $v ): ?int {
		if ( ! $v || 0 === strpos( (string) $v, '0000' ) ) {
			return null;
		}
		try {
			return ( new \DateTime( (string) $v, self::tz() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/** Date GMT → horodatage Unix. */
	public static function gmt_dt_to_unix( $v ): ?int {
		if ( ! $v || 0 === strpos( (string) $v, '0000' ) ) {
			return null;
		}
		$t = strtotime( (string) $v . ' UTC' );
		return false === $t ? null : $t;
	}
}
