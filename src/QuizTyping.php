<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Type d'un quiz d'après son titre et celui de l'étape qui le contient, selon des mots-clés réglables.
 *
 * Syntaxe des mots-clés (séparés par des virgules, sans accents ni majuscules nécessaires) :
 *  - « initial » trouve « initial », « initiale », « initiales » (mot entier, avec « e » et « s » possibles dès 4 lettres) ;
 *  - « satisf* » trouve tout mot qui commence par « satisf » ;
 *  - « pre-test » trouve « pre-test », « pre test », « pretest » ;
 *  - « avant formation » trouve l'expression.
 * Ordre d'examen : à ignorer, satisfaction, pré-test, post-test ; sinon quiz de module.
 */
class QuizTyping {

	const PRE_TEST     = 'pre_test';
	const MODULE_QUIZ  = 'module';
	const POST_TEST    = 'post_test';
	const SATISFACTION = 'satisfaction';
	const IGNORED      = 'ignored';

	const LABELS = array(
		self::PRE_TEST     => 'Pré-test',
		self::MODULE_QUIZ  => 'Quiz de module',
		self::POST_TEST    => 'Post-test',
		self::SATISFACTION => 'Questionnaire de satisfaction',
		self::IGNORED      => 'À ignorer dans les relevés',
	);

	const DEFAULT_KEYWORDS = array(
		self::IGNORED      => '',
		self::SATISFACTION => 'satisf*',
		self::PRE_TEST     => 'initial, pre-test, pre, positionnement, avant formation, entree en formation',
		self::POST_TEST    => 'final, post-test, apres formation, fin de formation',
	);

	/** @var array<string,string[]> expressions compilées */
	private $patterns = array();

	/** @param array<string,string>|null $keywords null = réglages de l'extension */
	public function __construct( ?array $keywords = null ) {
		$keywords = $keywords ?? (array) Options::get( 'quiz_keywords' );
		foreach ( array( self::IGNORED, self::SATISFACTION, self::PRE_TEST, self::POST_TEST ) as $type ) {
			$this->patterns[ $type ] = self::compile( (string) ( $keywords[ $type ] ?? '' ) );
		}
	}

	public function classify( string $title, string $parent_title = '' ): string {
		$text = ' ' . self::normalize( $title . ' | ' . $parent_title ) . ' ';
		foreach ( $this->patterns as $type => $regexes ) {
			foreach ( $regexes as $re ) {
				if ( preg_match( $re, $text ) ) {
					return $type;
				}
			}
		}
		return self::MODULE_QUIZ;
	}

	/** @return string[] */
	public static function compile( string $list ): array {
		$out = array();
		foreach ( explode( ',', $list ) as $kw ) {
			$kw = trim( self::normalize( $kw ) );
			if ( '' === $kw ) {
				continue;
			}
			$prefix = '*' === substr( $kw, -1 );
			$kw     = rtrim( $kw, '*' );
			$parts  = preg_split( '/[\s\-_.]+/', $kw, -1, PREG_SPLIT_NO_EMPTY );
			if ( ! $parts ) {
				continue;
			}
			$body = implode( '[\s\-_.]?', array_map( static function ( $p ) { return preg_quote( $p, '/' ); }, $parts ) );
			if ( $prefix ) {
				$out[] = '/\b' . $body . '/u';
			} elseif ( strlen( $kw ) >= 4 ) {
				$out[] = '/\b' . $body . 'e?s?\b/u';
			} else {
				$out[] = '/\b' . $body . '\b/u';
			}
		}
		return $out;
	}

	public static function normalize( string $s ): string {
		$s = html_entity_decode( $s, ENT_QUOTES, 'UTF-8' );
		$s = strtr(
			$s,
			array(
				'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i',
				'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', '°' => ' ', '’' => "'",
				'À' => 'a', 'Â' => 'a', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Î' => 'i', 'Ô' => 'o', 'Ù' => 'u', 'Û' => 'u', 'Ç' => 'c',
			)
		);
		return strtolower( $s );
	}
}
