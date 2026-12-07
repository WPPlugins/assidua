<?php
namespace Assidua\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contrat commun à tous les LMS pris en charge. Le reste de l'extension ne parle qu'à ce contrat.
 * Toutes les dates sont des horodatages Unix ; toutes les lectures sont en lecture seule.
 */
interface Adapter {

	/** Identifiant court (« learndash », « tutor », « learnpress »). */
	public function id(): string;

	/** Nom affiché. */
	public function label(): string;

	/** Le LMS est-il installé et actif sur ce site ? */
	public function is_active(): bool;

	/** Formations publiées. @return array<int,string> id => titre */
	public function courses(): array;

	/**
	 * Parcours ordonné d'une formation.
	 * type : « lesson », « topic » (chapitre ou sous-leçon), « quiz », « assignment ».
	 * parent : étape qui contient celle-ci (0 = racine) ; depth : niveau d'imbrication ;
	 * section (facultatif) : titre du regroupement qui n'est pas une étape (sujet Tutor LMS, section LearnPress).
	 *
	 * @return array<int,array{id:int,type:string,parent:int,depth:int,title:string,section?:string}>
	 */
	public function steps( int $course_id ): array;

	/** Stagiaires inscrits à une formation. @return int[] */
	public function enrolled_users( int $course_id ): array;

	/**
	 * Groupes natifs du LMS, pour créer des sessions (vide si le LMS n'en a pas).
	 *
	 * @return array<int,array{id:int,title:string,courses:int[],users:int[]}>
	 */
	public function native_groups(): array;

	/**
	 * Premier accès et validation par étape.
	 *
	 * @param int[] $user_ids
	 * @return array<int,array<int,array{first:?int,completed:?int}>> [stagiaire][étape]
	 */
	public function activity( array $user_ids, int $course_id ): array;

	/**
	 * Tentatives de quiz soumises, triées par date.
	 *
	 * @param int[] $user_ids
	 * @return array<int,array<int,array<int,array{percentage:float,pass:bool,started:?int,completed:?int,timespent:?float}>>>
	 */
	public function quiz_attempts( array $user_ids, int $course_id ): array;

	/** Date de fin de formation enregistrée par le LMS. @return array<int,int> [stagiaire] => horodatage */
	public function course_completed( array $user_ids, int $course_id ): array;

	/**
	 * Formation et étape d'un contenu (pour le chronomètre). Une page de formation donne l'étape 0.
	 *
	 * @return array{course:int,step:int}|null null si le contenu n'appartient pas au LMS
	 */
	public function locate( int $post_id ): ?array;

	/** L'étape (leçon ou chapitre) est-elle validée pour ce stagiaire ? */
	public function is_complete( int $user_id, int $course_id, int $step_id ): bool;
}
