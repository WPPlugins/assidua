<?php
namespace Assidua\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;

/**
 * LearnPress (version 4). Lecture directe en base :
 *  - parcours : tables learnpress_sections (sections de la formation) et learnpress_section_items (leçons, quiz,
 *    devoirs), dans l'ordre ; les sections ne sont pas des étapes : leur titre est gardé comme « section » ;
 *  - inscriptions, accès et validations : table learnpress_user_items (une ligne par stagiaire et par formation,
 *    leçon ou quiz ; dates en GMT) ;
 *  - résultats des quiz : table learnpress_user_item_results (une ligne par tentative, résultat en JSON).
 */
class LearnPressAdapter implements Adapter {

	const CONTENT_TYPES = array(
		'lp_lesson'     => 'lesson',
		'lp_quiz'       => 'quiz',
		'lp_assignment' => 'assignment',
	);

	/** Statuts d'inscription actifs. */
	const ENROLLED = array( 'enrolled', 'purchased', 'finished' );

	/** @var Db */
	private $db;
	/** @var bool|null forcé par les tests */
	private $active;

	public function __construct( Db $db, ?bool $active = null ) {
		$this->db     = $db;
		$this->active = $active;
	}

	public function id(): string {
		return 'learnpress';
	}

	public function label(): string {
		return 'LearnPress';
	}

	public function is_active(): bool {
		return null !== $this->active ? $this->active : ( defined( 'LEARNPRESS_VERSION' ) || defined( 'LP_PLUGIN_FILE' ) );
	}

	public function courses(): array {
		$rows = $this->db->rows( "SELECT ID, post_title FROM {$this->db->table('posts')} WHERE post_type = 'lp_course' AND post_status IN ('publish','private') ORDER BY post_title" );
		return array_map( 'strval', array_column( $rows, 'post_title', 'ID' ) );
	}

	public function steps( int $course_id ): array {
		if ( ! $this->has_table( 'learnpress_sections' ) ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT s.section_name, i.item_id, i.item_type, p.post_title
			 FROM {$this->db->table('learnpress_sections')} s
			 JOIN {$this->db->table('learnpress_section_items')} i ON i.section_id = s.section_id
			 JOIN {$this->db->table('posts')} p ON p.ID = i.item_id AND p.post_status IN ('publish','private')
			 WHERE s.section_course_id = %d
			 ORDER BY s.section_order, s.section_id, i.item_order, i.section_item_id",
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			if ( ! isset( self::CONTENT_TYPES[ $r['item_type'] ] ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (int) $r['item_id'],
				'type'    => self::CONTENT_TYPES[ $r['item_type'] ],
				'parent'  => 0,
				'depth'   => 0,
				'title'   => (string) $r['post_title'],
				'section' => (string) $r['section_name'],
			);
		}
		return $out;
	}

	public function enrolled_users( int $course_id ): array {
		if ( ! $this->has_table( 'learnpress_user_items' ) ) {
			return array();
		}
		$ids = array_map(
			'intval',
			$this->db->col(
				"SELECT DISTINCT user_id FROM {$this->db->table('learnpress_user_items')}
				 WHERE item_id = %d AND item_type = 'lp_course' AND status IN ('" . implode( "','", self::ENROLLED ) . "') AND user_id > 0",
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
		if ( ! $user_ids || ! $this->has_table( 'learnpress_user_items' ) ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, item_id, item_type, MIN(start_time) AS first,
			        MIN(CASE WHEN status IN ('completed','finished') THEN COALESCE(end_time, start_time) END) AS done
			 FROM {$this->db->table('learnpress_user_items')}
			 WHERE ref_id = %d AND user_id IN (" . Db::in_ints( $user_ids ) . ")
			   AND item_type IN ('" . implode( "','", array_keys( self::CONTENT_TYPES ) ) . "')
			 GROUP BY user_id, item_id, item_type",
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$done  = self::gmt( $r['done'] );
			$first = self::gmt( $r['first'] );
			$out[ (int) $r['user_id'] ][ (int) $r['item_id'] ] = array( 'first' => $first ?? $done, 'completed' => $done );
		}
		return $out;
	}

	public function quiz_attempts( array $user_ids, int $course_id ): array {
		if ( ! $user_ids || ! $this->has_table( 'learnpress_user_item_results' ) ) {
			return array();
		}
		$ui    = $this->db->table( 'learnpress_user_items' );
		$res   = $this->db->table( 'learnpress_user_item_results' );
		$extra = $this->has_column( 'learnpress_user_item_results', 'start_time' ) ? ', r.start_time AS r_start, r.end_time AS r_end' : ', NULL AS r_start, NULL AS r_end';
		$rows  = $this->db->rows(
			"SELECT u.user_id, u.item_id, u.status, u.graduation, u.start_time, u.end_time, r.id AS rid, r.result $extra
			 FROM $ui u JOIN $res r ON r.user_item_id = u.user_item_id
			 WHERE u.item_type = 'lp_quiz' AND u.ref_id = %d AND u.user_id IN (" . Db::in_ints( $user_ids ) . ')
			 ORDER BY r.id',
			array( $course_id )
		);
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['user_id'] ][ (int) $r['item_id'] ][] = $r;
		}
		$out = array();
		foreach ( $by as $uid => $quizzes ) {
			foreach ( $quizzes as $qid => $list ) {
				$last = count( $list ) - 1;
				foreach ( $list as $i => $r ) {
					$data = json_decode( (string) $r['result'], true );
					if ( ! is_array( $data ) || ! isset( $data['result'] ) ) {
						continue;
					}
					$status = (string) ( $data['status'] ?? ( $i === $last ? $r['status'] : 'completed' ) );
					if ( $i === $last && 'completed' !== $r['status'] && 'completed' !== $status ) {
						continue; // tentative en cours
					}
					$start = self::gmt( $r['r_start'] ) ?? ( $i === $last ? self::gmt( $r['start_time'] ) : null );
					$end   = self::gmt( $r['r_end'] ) ?? ( $i === $last ? self::gmt( $r['end_time'] ) : null );
					$pct   = round( (float) $data['result'], 1 );
					$out[ $uid ][ $qid ][] = array(
						'percentage' => $pct,
						'pass'       => self::passed( $data, $pct, $i === $last ? (string) $r['graduation'] : '' ),
						'started'    => $start,
						'completed'  => $end,
						'timespent'  => $start && $end ? (float) max( 0, $end - $start ) : null,
					);
				}
			}
		}
		return $out;
	}

	/** Réussite : indicateur du résultat, sinon note de passage, sinon statut de la ligne. */
	private static function passed( array $data, float $pct, string $graduation ): bool {
		if ( isset( $data['pass'] ) ) {
			return (bool) $data['pass'];
		}
		if ( isset( $data['passing_grade'] ) && '' !== (string) $data['passing_grade'] ) {
			return $pct >= (float) preg_replace( '/[^0-9.]/', '', (string) $data['passing_grade'] );
		}
		return 'passed' === $graduation;
	}

	public function course_completed( array $user_ids, int $course_id ): array {
		if ( ! $user_ids || ! $this->has_table( 'learnpress_user_items' ) ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT user_id, MIN(COALESCE(end_time, start_time)) AS done FROM {$this->db->table('learnpress_user_items')}
			 WHERE item_id = %d AND item_type = 'lp_course' AND status = 'finished' AND user_id IN (" . Db::in_ints( $user_ids ) . ')
			 GROUP BY user_id',
			array( $course_id )
		);
		$out = array();
		foreach ( $rows as $r ) {
			$ts = self::gmt( $r['done'] );
			if ( $ts ) {
				$out[ (int) $r['user_id'] ] = $ts;
			}
		}
		return $out;
	}

	public function locate( int $post_id ): ?array {
		$type = (string) $this->db->value( "SELECT post_type FROM {$this->db->table('posts')} WHERE ID = %d", array( $post_id ) );
		if ( 'lp_course' === $type ) {
			return array( 'course' => $post_id, 'step' => 0 );
		}
		if ( ! isset( self::CONTENT_TYPES[ $type ] ) || ! $this->has_table( 'learnpress_sections' ) ) {
			return null;
		}
		$course = (int) $this->db->value(
			"SELECT s.section_course_id FROM {$this->db->table('learnpress_section_items')} i
			 JOIN {$this->db->table('learnpress_sections')} s ON s.section_id = i.section_id
			 WHERE i.item_id = %d ORDER BY s.section_course_id LIMIT 1",
			array( $post_id )
		);
		return $course ? array( 'course' => $course, 'step' => $post_id ) : null;
	}

	/* ---------------------------------------------- État d'une étape (lecture) */

	public function is_complete( int $user_id, int $course_id, int $step_id ): bool {
		return (bool) $this->db->value(
			"SELECT 1 FROM {$this->db->table('learnpress_user_items')}
			 WHERE user_id = %d AND item_id = %d AND ref_id = %d AND item_type = 'lp_lesson' AND status = 'completed' LIMIT 1",
			array( $user_id, $step_id, $course_id )
		);
	}

	private function has_table( string $name ): bool {
		static $cache = array();
		if ( ! isset( $cache[ $name ] ) ) {
			$cache[ $name ] = (bool) $this->db->value( 'SHOW TABLES LIKE %s', array( $this->db->table( $name ) ) );
		}
		return $cache[ $name ];
	}

	private function has_column( string $table, string $col ): bool {
		static $cache = array();
		$k = $table . '.' . $col;
		if ( ! isset( $cache[ $k ] ) ) {
			$cache[ $k ] = (bool) $this->db->value( "SHOW COLUMNS FROM {$this->db->table($table)} LIKE %s", array( $col ) );
		}
		return $cache[ $k ];
	}

	/** Date GMT (AAAA-MM-JJ HH:MM:SS) → horodatage Unix. */
	public static function gmt( $v ): ?int {
		if ( ! $v || 0 === strpos( (string) $v, '0000' ) ) {
			return null;
		}
		$t = strtotime( (string) $v . ' UTC' );
		return false === $t ? null : $t;
	}
}
