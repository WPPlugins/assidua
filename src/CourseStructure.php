<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Lms\Adapter;
use Assidua\Lms\Registry;

/**
 * Parcours d'une formation, quel que soit le LMS, avec le type de chaque quiz.
 * Type d'un quiz : réglage manuel (méta « _assidua_quiz_type » sur le quiz) en priorité, sinon règle des mots-clés (QuizTyping).
 */
class CourseStructure {

	const QUIZ_TYPE_META = '_assidua_quiz_type';

	const PRE_TEST     = QuizTyping::PRE_TEST;
	const MODULE_QUIZ  = QuizTyping::MODULE_QUIZ;
	const POST_TEST    = QuizTyping::POST_TEST;
	const SATISFACTION = QuizTyping::SATISFACTION;
	const IGNORED      = QuizTyping::IGNORED;

	const QUIZ_TYPE_LABELS = QuizTyping::LABELS;

	/** @var Db */
	private $db;
	/** @var Adapter */
	private $lms;
	/** @var QuizTyping */
	private $typing;
	/** @var array<int,array> cache par formation */
	private $cache = array();

	public function __construct( Db $db, ?Adapter $lms = null, ?QuizTyping $typing = null ) {
		$this->db     = $db;
		$this->lms    = $lms ?? Registry::current( $db );
		$this->typing = $typing ?? new QuizTyping();
	}

	/**
	 * Étapes ordonnées, avec quiz_type (null hors quiz) et quiz_type_source (« manuel » ou « regle »).
	 *
	 * @return array<int,array{id:int,type:string,parent:int,depth:int,title:string,quiz_type:?string,quiz_type_source:?string}>
	 */
	public function steps( int $course_id ): array {
		if ( isset( $this->cache[ $course_id ] ) ) {
			return $this->cache[ $course_id ];
		}
		$flat      = $this->lms->steps( $course_id );
		$overrides = $this->quiz_type_overrides( array_column( array_filter( $flat, static function ( $s ) { return 'quiz' === $s['type']; } ), 'id' ) );
		$by_id     = array_column( $flat, null, 'id' );
		foreach ( $flat as &$s ) {
			$s['quiz_type']        = null;
			$s['quiz_type_source'] = null;
			if ( 'quiz' === $s['type'] ) {
				if ( isset( $overrides[ $s['id'] ] ) ) {
					$s['quiz_type']        = $overrides[ $s['id'] ];
					$s['quiz_type_source'] = 'manuel';
				} else {
					$s['quiz_type']        = $this->typing->classify( $s['title'], $this->parent_title( $s, $by_id ) );
					$s['quiz_type_source'] = 'regle';
				}
			}
		}
		unset( $s );
		return $this->cache[ $course_id ] = $flat;
	}

	/** Type par défaut (règle des mots-clés), sans le réglage manuel. @return array<int,string> */
	public function auto_types( int $course_id ): array {
		$steps = $this->lms->steps( $course_id );
		$by_id = array_column( $steps, null, 'id' );
		$out   = array();
		foreach ( $steps as $s ) {
			if ( 'quiz' === $s['type'] ) {
				$out[ $s['id'] ] = $this->typing->classify( $s['title'], $this->parent_title( $s, $by_id ) );
			}
		}
		return $out;
	}

	/** Règle par défaut, pour les tests et la compatibilité. */
	public static function classify_quiz( string $title, string $parent_title = '' ): string {
		return ( new QuizTyping( QuizTyping::DEFAULT_KEYWORDS ) )->classify( $title, $parent_title );
	}

	private function parent_title( array $s, array $by_id ): string {
		if ( $s['parent'] && isset( $by_id[ $s['parent'] ] ) ) {
			return (string) $by_id[ $s['parent'] ]['title'];
		}
		return (string) ( $s['section'] ?? '' ); // sujet (Tutor LMS) ou section (LearnPress)
	}

	/** Réglage manuel du type (écran Réglages). Valeur vide = automatique. */
	private function quiz_type_overrides( array $quiz_ids ): array {
		if ( ! $quiz_ids ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT post_id, meta_value FROM {$this->db->table('postmeta')} WHERE meta_key = %s AND post_id IN (" . Db::in_ints( $quiz_ids ) . ')',
			array( self::QUIZ_TYPE_META )
		);
		$out = array();
		foreach ( $rows as $r ) {
			if ( isset( QuizTyping::LABELS[ $r['meta_value'] ] ) ) {
				$out[ (int) $r['post_id'] ] = $r['meta_value'];
			}
		}
		return $out;
	}
}
