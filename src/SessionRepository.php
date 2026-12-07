<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Lms\Adapter;

/**
 * Sessions de formation, gérées par l'extension (type de contenu « assidua_session »), quel que soit le LMS.
 * Une session réunit : une ou plusieurs formations du LMS, des dates, une modalité, des stagiaires, des accompagnants.
 * Avec LearnDash, une session peut être créée puis resynchronisée depuis un groupe.
 * Lecture directe en base (testable hors WordPress) ; écritures par les fonctions WordPress.
 */
class SessionRepository {

	const POST_TYPE = 'assidua_session';

	const META_START   = '_assidua_start';
	const META_END     = '_assidua_end';
	const TYPE_META    = '_assidua_session_type';
	const META_LMS     = '_assidua_lms';
	const META_COURSE  = '_assidua_course';
	const META_LEARNER = '_assidua_learner';
	const META_GROUP   = '_assidua_source_group';
	const META_HOURS   = '_assidua_planned_hours';
	const COMPANIONS_META = '_assidua_accompagnants';

	const TYPE_ELEARN  = 'elearning';
	const TYPE_SUPPORT = 'presentiel_support';
	const TYPE_MIXED   = 'mixte';

	const TYPE_LABELS = array(
		self::TYPE_ELEARN  => 'E-learning',
		self::TYPE_MIXED   => 'Mixte (présentiel et e-learning)',
		self::TYPE_SUPPORT => 'Présentiel, LMS en support',
	);

	/** @var Db */
	private $db;

	public function __construct( Db $db ) {
		$this->db = $db;
	}

	/**
	 * Sessions dont la fin est postérieure ou égale à $from (AAAA-MM-JJ ou AAAAMMJJ), triées par date de début.
	 *
	 * @return array<int,array>
	 */
	public function list( ?string $from = null ): array {
		$from = $from ? self::date( $from ) : null;
		$out  = array();
		foreach ( $this->fetch() as $r ) {
			if ( $from && ( ! $r['fin'] || $r['fin'] < $from ) ) {
				continue;
			}
			$out[] = $r;
		}
		usort( $out, static function ( $a, $b ) { return strcmp( (string) $a['debut'], (string) $b['debut'] ); } );
		return $out;
	}

	public function get( int $session_id ): ?array {
		$rows = $this->fetch( $session_id );
		return $rows ? $rows[0] : null;
	}

	/** @return array<int,array> */
	private function fetch( int $only = 0 ): array {
		$p     = $this->db->table( 'posts' );
		$pm    = $this->db->table( 'postmeta' );
		$where = $only ? $this->db->prepare( 'AND p.ID = %d', array( $only ) ) : '';
		$posts = $this->db->rows(
			"SELECT p.ID, p.post_title FROM $p p
			 WHERE p.post_type = %s AND p.post_status IN ('publish','private','draft') $where",
			array( self::POST_TYPE )
		);
		if ( ! $posts ) {
			return array();
		}
		$ids   = array_column( $posts, 'ID' );
		$metas = $this->db->rows(
			"SELECT post_id, meta_key, meta_value FROM $pm WHERE post_id IN (" . Db::in_ints( $ids ) . ") AND meta_key LIKE '\_assidua\_%' ORDER BY meta_id"
		);
		$by = array();
		foreach ( $metas as $m ) {
			$by[ (int) $m['post_id'] ][ $m['meta_key'] ][] = $m['meta_value'];
		}
		$out = array();
		foreach ( $posts as $r ) {
			$id    = (int) $r['ID'];
			$m     = $by[ $id ] ?? array();
			$one   = static function ( string $k ) use ( $m ) { return isset( $m[ $k ][0] ) ? (string) $m[ $k ][0] : ''; };
			$type  = $one( self::TYPE_META );
			$out[] = array(
				'id'      => $id,
				'title'   => (string) $r['post_title'],
				'debut'   => self::date( $one( self::META_START ) ),
				'fin'     => self::date( $one( self::META_END ) ),
				'type'    => isset( self::TYPE_LABELS[ $type ] ) ? $type : self::TYPE_ELEARN,
				'lms'     => $one( self::META_LMS ),
				'group'   => (int) $one( self::META_GROUP ),
				'hours'   => '' === $one( self::META_HOURS ) ? null : (float) $one( self::META_HOURS ),
				'courses' => array_values( array_unique( array_map( 'intval', $m[ self::META_COURSE ] ?? array() ) ) ),
				'users'   => self::sorted_ints( $m[ self::META_LEARNER ] ?? array() ),
			);
		}
		return $out;
	}

	/** La session suit-elle des stagiaires en e-learning (liste « à relancer », relances automatiques) ? */
	public static function is_online( array $session ): bool {
		return self::TYPE_SUPPORT !== $session['type'];
	}

	/* ------------------------------------------------------------- Écriture */

	/**
	 * Crée ou met à jour une session.
	 *
	 * @param array{title?:string,debut?:?string,fin?:?string,type?:string,lms?:string,courses?:int[],users?:int[],group?:int,hours?:?float} $data
	 * @return int identifiant de la session, 0 en cas d'échec
	 */
	public function save( int $session_id, array $data ): int {
		if ( ! $session_id ) {
			$session_id = (int) wp_insert_post(
				array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_title' => (string) ( $data['title'] ?? 'Session' ) )
			);
			if ( ! $session_id ) {
				return 0;
			}
		} elseif ( isset( $data['title'] ) ) {
			wp_update_post( array( 'ID' => $session_id, 'post_title' => (string) $data['title'] ) );
		}
		$single = array(
			'debut' => self::META_START,
			'fin'   => self::META_END,
			'type'  => self::TYPE_META,
			'lms'   => self::META_LMS,
			'group' => self::META_GROUP,
			'hours' => self::META_HOURS,
		);
		foreach ( $single as $k => $meta ) {
			if ( array_key_exists( $k, $data ) ) {
				$v = $data[ $k ];
				if ( 'debut' === $k || 'fin' === $k ) {
					$v = self::date( (string) $v );
				}
				if ( null === $v || '' === $v ) {
					delete_post_meta( $session_id, $meta );
				} else {
					update_post_meta( $session_id, $meta, $v );
				}
			}
		}
		foreach ( array( 'courses' => self::META_COURSE, 'users' => self::META_LEARNER ) as $k => $meta ) {
			if ( array_key_exists( $k, $data ) ) {
				delete_post_meta( $session_id, $meta );
				foreach ( self::sorted_ints( (array) $data[ $k ] ) as $v ) {
					add_post_meta( $session_id, $meta, $v );
				}
			}
		}
		return $session_id;
	}

	/**
	 * Crée une session depuis un groupe natif du LMS (LearnDash), ou la resynchronise si elle existe déjà :
	 * formations et stagiaires du groupe, dates lues dans les champs du groupe s'ils sont réglés.
	 *
	 * @return int identifiant de la session, 0 si le groupe est inconnu
	 */
	public function import_group( Adapter $lms, int $group_id ): int {
		$group = null;
		foreach ( $lms->native_groups() as $g ) {
			if ( (int) $g['id'] === $group_id ) {
				$group = $g;
				break;
			}
		}
		if ( ! $group ) {
			return 0;
		}
		$existing = $this->by_group( $lms->id(), $group_id );
		$current  = $existing ? $this->get( $existing ) : null;
		$data     = array( 'lms' => $lms->id(), 'group' => $group_id, 'courses' => $group['courses'], 'users' => $group['users'] );
		if ( ! $existing ) {
			$data['title'] = $group['title'];
			$data['type']  = self::TYPE_ELEARN;
		}
		foreach ( array( 'debut' => 'group_start_meta', 'fin' => 'group_end_meta' ) as $k => $opt ) {
			$key = trim( (string) Options::get( $opt ) );
			if ( '' !== $key && empty( $current[ $k ] ) ) { // dates saisies sur la session : gardées
				$v = (string) $this->db->value(
					"SELECT meta_value FROM {$this->db->table('postmeta')} WHERE post_id = %d AND meta_key = %s LIMIT 1",
					array( $group_id, $key )
				);
				if ( self::date( $v ) ) {
					$data[ $k ] = $v;
				}
			}
		}
		return $this->save( $existing, $data );
	}

	/** Session déjà créée depuis ce groupe, ou 0. */
	public function by_group( string $lms, int $group_id ): int {
		foreach ( $this->fetch() as $s ) {
			if ( $s['group'] === $group_id && $s['lms'] === $lms ) {
				return $s['id'];
			}
		}
		return 0;
	}

	/**
	 * Accompagnants de la session (feuille d'émargement) : un nom par ligne.
	 *
	 * @return string[]
	 */
	public static function companions( int $session_id ): array {
		$raw = (string) get_post_meta( $session_id, self::COMPANIONS_META, true );
		return array_values( array_filter( array_map( 'trim', preg_split( '/\R/u', $raw ) ), 'strlen' ) );
	}

	/**
	 * Date normalisée AAAA-MM-JJ, ou null. Accepte AAAAMMJJ (ACF), AAAA-MM-JJ et JJ/MM/AAAA.
	 */
	public static function date( $v ): ?string {
		$v = trim( (string) $v );
		if ( preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', $v, $m ) || preg_match( '/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $n ) ) {
			if ( isset( $n ) && $n ) {
				$m = array( '', $n[3], $n[2], $n[1] );
			}
			return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? "$m[1]-$m[2]-$m[3]" : null;
		}
		return null;
	}

	/** Ancien nom, gardé pour la compatibilité. */
	public static function ymd( $v ): ?string {
		return self::date( $v );
	}

	/** @return int[] */
	private static function sorted_ints( array $v ): array {
		$v = array_values( array_unique( array_filter( array_map( 'intval', $v ) ) ) );
		sort( $v );
		return $v;
	}
}
