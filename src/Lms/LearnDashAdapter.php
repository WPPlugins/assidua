<?php
namespace Assidua\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;

/**
 * LearnDash. Lecture directe en base, sans dépendre de l'API LearnDash :
 *  - parcours : méta « ld_course_steps » (constructeur de formation), repli sur « course_id » pour les anciennes formations ;
 *  - accès, validations et quiz : tables learndash_user_activity et learndash_user_activity_meta ;
 *  - inscriptions : métas « course_{id}_access_from » et groupes (« learndash_group_enrolled_{groupe} », « learndash_group_users_{groupe} »).
 * Lecture seule : aucune donnée de LearnDash n'est modifiée.
 */
class LearnDashAdapter implements Adapter {

	const POST_TYPES = array(
		'sfwd-lessons' => 'lesson',
		'sfwd-topic'   => 'topic',
		'sfwd-quiz'    => 'quiz',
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
		return 'learndash';
	}

	public function label(): string {
		return 'LearnDash';
	}

	public function is_active(): bool {
		return null !== $this->active ? $this->active : defined( 'LEARNDASH_VERSION' );
	}

	public function courses(): array {
		$rows = $this->db->rows( "SELECT ID, post_title FROM {$this->db->table('posts')} WHERE post_type = 'sfwd-courses' AND post_status IN ('publish','private') ORDER BY post_title" );
		return array_map( 'strval', array_column( $rows, 'post_title', 'ID' ) );
	}

	/* ------------------------------------------------------------- Parcours */

	public function steps( int $course_id ): array {
		$raw   = $this->db->value(
			"SELECT meta_value FROM {$this->db->table('postmeta')} WHERE post_id = %d AND meta_key = 'ld_course_steps' LIMIT 1",
			array( $course_id )
		);
		$flat  = array();
		$steps = $raw ? Db::unserialize( $raw ) : null;
		if ( is_array( $steps ) && isset( $steps['steps']['h'] ) && is_array( $steps['steps']['h'] ) ) {
			$this->walk( $steps['steps']['h'], 0, 0, $flat );
		} else {
			$flat = $this->legacy_steps( $course_id );
		}
		$titles = $this->db->titles( array_column( $flat, 'id' ) );
		foreach ( $flat as &$s ) {
			$s['title'] = $titles[ $s['id'] ] ?? '';
		}
		unset( $s );
		return $flat;
	}

	/** Parcours récursif en conservant l'ordre du constructeur. */
	private function walk( array $node, int $parent, int $depth, array &$out ): void {
		foreach ( self::POST_TYPES as $post_type => $type ) {
			if ( empty( $node[ $post_type ] ) || ! is_array( $node[ $post_type ] ) ) {
				continue;
			}
			foreach ( $node[ $post_type ] as $id => $children ) {
				$out[] = array( 'id' => (int) $id, 'type' => $type, 'parent' => $parent, 'depth' => $depth );
				if ( is_array( $children ) && $children ) {
					$this->walk( $children, 'quiz' === $type ? $parent : (int) $id, $depth + 1, $out );
				}
			}
		}
	}

	/** Anciennes formations sans constructeur : leçons puis quiz rattachés par « course_id ». */
	private function legacy_steps( int $course_id ): array {
		$p   = $this->db->table( 'posts' );
		$pm  = $this->db->table( 'postmeta' );
		$out = array();
		$lessons = $this->db->rows(
			"SELECT p.ID FROM $p p JOIN $pm m ON m.post_id = p.ID AND m.meta_key = 'course_id' AND m.meta_value = %s
			 WHERE p.post_type = 'sfwd-lessons' AND p.post_status = 'publish' ORDER BY p.menu_order, p.ID",
			array( (string) $course_id )
		);
		foreach ( $lessons as $l ) {
			$out[] = array( 'id' => (int) $l['ID'], 'type' => 'lesson', 'parent' => 0, 'depth' => 0 );
		}
		$quizzes = $this->db->rows(
			"SELECT p.ID, COALESCE(l.meta_value, 0) AS lesson FROM $p p
			 JOIN $pm m ON m.post_id = p.ID AND m.meta_key = 'course_id' AND m.meta_value = %s
			 LEFT JOIN $pm l ON l.post_id = p.ID AND l.meta_key = 'lesson_id'
			 WHERE p.post_type = 'sfwd-quiz' AND p.post_status = 'publish' ORDER BY p.menu_order, p.ID",
			array( (string) $course_id )
		);
		foreach ( $quizzes as $q ) {
			$out[] = array( 'id' => (int) $q['ID'], 'type' => 'quiz', 'parent' => (int) $q['lesson'], 'depth' => $q['lesson'] ? 1 : 0 );
		}
		return $out;
	}

	/* --------------------------------------------------- Inscrits et groupes */

	public function enrolled_users( int $course_id ): array {
		$direct = $this->db->col(
			"SELECT user_id FROM {$this->db->table('usermeta')} WHERE meta_key = %s",
			array( 'course_' . $course_id . '_access_from' )
		);
		$groups = $this->db->col(
			"SELECT REPLACE(meta_key, 'learndash_group_enrolled_', '') FROM {$this->db->table('postmeta')}
			 WHERE post_id = %d AND meta_key LIKE %s",
			array( $course_id, 'learndash\_group\_enrolled\_%' )
		);
		$via = array();
		foreach ( $groups as $g ) {
			$via = array_merge( $via, $this->group_users( (int) $g ) );
		}
		$all = array_values( array_unique( array_map( 'intval', array_merge( $direct, $via ) ) ) );
		sort( $all );
		return $all;
	}

	public function native_groups(): array {
		$rows = $this->db->rows( "SELECT ID, post_title FROM {$this->db->table('posts')} WHERE post_type = 'groups' AND post_status IN ('publish','private') ORDER BY post_title" );
		$out  = array();
		foreach ( $rows as $r ) {
			$id    = (int) $r['ID'];
			$out[] = array( 'id' => $id, 'title' => (string) $r['post_title'], 'courses' => $this->group_courses( $id ), 'users' => $this->group_users( $id ) );
		}
		return $out;
	}

	/** Formations attribuées à un groupe. @return int[] */
	public function group_courses( int $group_id ): array {
		return array_map(
			'intval',
			$this->db->col(
				"SELECT post_id FROM {$this->db->table('postmeta')} WHERE meta_key = %s",
				array( 'learndash_group_enrolled_' . $group_id )
			)
		);
	}

	/** Membres d'un groupe. @return int[] */
	public function group_users( int $group_id ): array {
		return array_map(
			'intval',
			$this->db->col(
				"SELECT user_id FROM {$this->db->table('usermeta')} WHERE meta_key = %s ORDER BY user_id",
				array( 'learndash_group_users_' . $group_id )
			)
		);
	}

	/* ------------------------------------------------------------ Activité */

	public function activity( array $user_ids, int $course_id ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, post_id, activity_type,
			        MIN(NULLIF(activity_started, 0)) AS first_start,
			        MIN(NULLIF(activity_updated, 0)) AS first_update,
			        MAX(CASE WHEN activity_status = 1 THEN NULLIF(activity_completed, 0) END) AS completed
			 FROM {$this->db->table('learndash_user_activity')}
			 WHERE course_id = %d AND user_id IN (" . Db::in_ints( $user_ids ) . ")
			   AND activity_type IN ('lesson','topic','quiz')
			 GROUP BY user_id, post_id, activity_type",
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$first = $r['first_start'] ?: $r['first_update'];
			$out[ (int) $r['user_id'] ][ (int) $r['post_id'] ] = array(
				'first'     => $first ? (int) $first : ( $r['completed'] ? (int) $r['completed'] : null ),
				'completed' => $r['completed'] ? (int) $r['completed'] : null,
			);
		}
		return $out;
	}

	public function quiz_attempts( array $user_ids, int $course_id ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$a    = $this->db->table( 'learndash_user_activity' );
		$m    = $this->db->table( 'learndash_user_activity_meta' );
		$rows = $this->db->rows(
			"SELECT a.activity_id, a.user_id, a.post_id, a.activity_started, a.activity_completed, a.activity_status,
			        MAX(CASE WHEN m.activity_meta_key = 'percentage' THEN m.activity_meta_value END) AS percentage,
			        MAX(CASE WHEN m.activity_meta_key = 'pass' THEN m.activity_meta_value END) AS pass,
			        MAX(CASE WHEN m.activity_meta_key = 'timespent' THEN m.activity_meta_value END) AS timespent
			 FROM $a a LEFT JOIN $m m ON m.activity_id = a.activity_id
			 WHERE a.activity_type = 'quiz' AND a.course_id = %d AND a.user_id IN (" . Db::in_ints( $user_ids ) . ')
			 GROUP BY a.activity_id, a.user_id, a.post_id, a.activity_started, a.activity_completed, a.activity_status
			 ORDER BY a.activity_completed, a.activity_id',
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			if ( null === $r['percentage'] ) {
				continue; // quiz ouvert mais jamais soumis
			}
			$out[ (int) $r['user_id'] ][ (int) $r['post_id'] ][] = array(
				'percentage' => round( (float) $r['percentage'], 1 ),
				'pass'       => (bool) (int) $r['pass'],
				'started'    => $r['activity_started'] ? (int) $r['activity_started'] : null,
				'completed'  => $r['activity_completed'] ? (int) $r['activity_completed'] : null,
				'timespent'  => null !== $r['timespent'] ? (float) $r['timespent'] : null,
			);
		}
		return $out;
	}

	public function course_completed( array $user_ids, int $course_id ): array {
		if ( ! $user_ids ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, meta_value FROM {$this->db->table('usermeta')} WHERE meta_key = %s AND user_id IN (" . Db::in_ints( $user_ids ) . ')',
			array( 'course_completed_' . $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			if ( (int) $r['meta_value'] > 0 ) {
				$out[ (int) $r['user_id'] ] = (int) $r['meta_value'];
			}
		}
		return $out;
	}

	public function locate( int $post_id ): ?array {
		$type = $this->db->value( "SELECT post_type FROM {$this->db->table('posts')} WHERE ID = %d", array( $post_id ) );
		if ( 'sfwd-courses' === $type ) {
			return array( 'course' => $post_id, 'step' => 0 );
		}
		if ( ! isset( self::POST_TYPES[ (string) $type ] ) ) {
			return null;
		}
		$course = (int) $this->db->value(
			"SELECT meta_value FROM {$this->db->table('postmeta')} WHERE post_id = %d AND meta_key = 'course_id' LIMIT 1",
			array( $post_id )
		);
		return $course ? array( 'course' => $course, 'step' => $post_id ) : null;
	}

	/* ---------------------------------------------- État d'une étape (lecture) */

	public function is_complete( int $user_id, int $course_id, int $step_id ): bool {
		$type = function_exists( 'get_post_type' ) ? get_post_type( $step_id ) : null;
		if ( 'sfwd-topic' === $type && function_exists( 'learndash_is_topic_complete' ) ) {
			return (bool) learndash_is_topic_complete( $user_id, $step_id, $course_id );
		}
		if ( 'sfwd-lessons' === $type && function_exists( 'learndash_is_lesson_complete' ) ) {
			return (bool) learndash_is_lesson_complete( $user_id, $step_id, $course_id );
		}
		return false;
	}
}
