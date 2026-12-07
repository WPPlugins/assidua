<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Journal des corrections (Qualiopi : données de suivi réelles, toute correction tracée : motif, auteur, date).
 *
 * Cette classe installe la table et lit le journal (affichage des relevés). Elle n'écrit rien :
 * les écritures (corrections, validations, relances, sorties) appartiennent à Assidua Pro.
 * Le journal ne se modifie pas et ne se supprime pas : chaque geste ajoute une ligne.
 * Types de lignes :
 *  - temps        : correction de temps (écart en secondes). Le temps mesuré par le LMS n'est pas touché.
 *                   Une ligne qui annule une autre porte son identifiant dans ref_id.
 *  - validation   : étape validée manuellement dans le LMS, avec motif (débloque le stagiaire).
 *  - devalidation : retrait d'une validation manuelle, avec motif.
 *  - ld_action    : action faite directement dans le LMS par un autre utilisateur que le stagiaire
 *                   (enregistrée automatiquement ; motif à compléter).
 *  - motif        : motif ajouté après coup à une ligne ld_action (ref_id).
 *  - relance      : relance d'un stagiaire (date, canal, réponse) : indicateurs 12 et 19.
 *  - sortie       : abandon ou désistement d'un stagiaire, avec sa cause : indicateur 32.
 *  - retour       : annulation d'une sortie déclarée par erreur, avec motif.
 */
class Corrections {

	const TABLE      = 'assidua_corrections';
	const DB_VERSION = '3';
	const OPTION     = 'assidua_db_version';
	const CAP        = 'assidua_manage';
	const ROLE       = 'assidua_responsable_pedagogique';

	const KIND_TIME        = 'temps';
	const KIND_VALIDATION  = 'validation';
	const KIND_UNVALIDATE  = 'devalidation';
	const KIND_LD_ACTION   = 'ld_action';
	const KIND_REASON      = 'motif';
	const KIND_FOLLOWUP    = 'relance';
	const KIND_EXIT        = 'sortie';
	const KIND_RETURN      = 'retour';

	/** Canaux de relance. */
	const CHANNELS = array( 'email' => 'E-mail', 'telephone' => 'Téléphone', 'sms' => 'SMS', 'courrier' => 'Courrier', 'autre' => 'Autre' );
	/** Types de sortie. */
	const EXIT_TYPES = array( 'abandon' => 'Abandon en cours de formation', 'desistement' => 'Désistement avant le début' );
	/** Causes de sortie (analyse des abandons, indicateur 32). */
	const EXIT_CAUSES = array(
		'personnelle'    => 'Raisons personnelles',
		'professionnelle' => 'Raisons professionnelles (charge de travail, changement de poste)',
		'attentes'       => 'Contenu ou format ne correspondant pas aux attentes',
		'technique'      => 'Difficultés techniques ou d\'accès',
		'financement'    => 'Financement',
		'sans_nouvelles' => 'Sans nouvelles malgré les relances',
		'autre'          => 'Autre',
	);

	/** @var Db */
	protected $db;
	/** @var bool|null */
	protected $ready = null;

	public function __construct( Db $db ) {
		$this->db = $db;
	}

	public static function create_sql( string $table, string $charset_collate = '' ): string {
		return "CREATE TABLE $table (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL DEFAULT 'temps',
  user_id bigint(20) unsigned NOT NULL,
  course_id bigint(20) unsigned NOT NULL DEFAULT 0,
  step_id bigint(20) unsigned NOT NULL DEFAULT 0,
  group_id bigint(20) unsigned NOT NULL DEFAULT 0,
  delta_seconds int(11) NOT NULL DEFAULT 0,
  measured_seconds int(11) NOT NULL DEFAULT 0,
  reason text NOT NULL,
  detail varchar(255) NOT NULL DEFAULT '',
  ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_date date DEFAULT NULL,
  batch varchar(32) NOT NULL DEFAULT '',
  author_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_course (user_id,course_id),
  KEY group_id (group_id),
  KEY ref_id (ref_id)
) $charset_collate;";
	}

	/** Création ou mise à jour de la table et du droit d'accès (activation, puis à chaque version). */
	public static function install(): void {
		global $wpdb;
		if ( get_option( self::OPTION ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::create_sql( $wpdb->prefix . self::TABLE, $wpdb->get_charset_collate() ) );
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP );
		}
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'Responsable pédagogique', array( 'read' => true, self::CAP => true ) );
		}
		update_option( self::OPTION, self::DB_VERSION, false );
	}

	/** La table existe-t-elle ? (extension mise à jour sans réactivation : les relevés restent lisibles) */
	public function ready(): bool {
		if ( null === $this->ready ) {
			$this->ready = (bool) $this->db->value( 'SHOW TABLES LIKE %s', array( $this->db->table( self::TABLE ) ) );
		}
		return $this->ready;
	}

	/* ------------------------------------------------------------------ Lecture */

	/** Lignes d'un lot de corrections. @return array<int,array> */
	public function batch_rows( string $batch ): array {
		if ( '' === $batch || ! $this->ready() ) {
			return array();
		}
		return array_map( array( $this, 'row' ), $this->db->rows( "SELECT * FROM {$this->db->table(self::TABLE)} WHERE batch = %s AND ref_id = 0 AND kind = %s ORDER BY id", array( $batch, self::KIND_TIME ) ) );
	}

	public function cancelled( int $id ): bool {
		return (bool) $this->db->value( "SELECT COUNT(*) FROM {$this->db->table(self::TABLE)} WHERE ref_id = %d AND kind = %s", array( $id, self::KIND_TIME ) );
	}

	/** Somme des corrections déjà enregistrées pour une étape. */
	public function delta( int $user_id, int $course_id, int $step_id ): int {
		return (int) $this->db->value(
			"SELECT COALESCE(SUM(delta_seconds), 0) FROM {$this->db->table(self::TABLE)} WHERE kind = %s AND user_id = %d AND course_id = %d AND step_id = %d",
			array( self::KIND_TIME, $user_id, $course_id, $step_id )
		);
	}

	/** La dernière validation manuelle de cette étape est-elle toujours en vigueur ? */
	public function is_manual( int $user_id, int $course_id, int $step_id ): bool {
		$kind = $this->db->value(
			"SELECT kind FROM {$this->db->table(self::TABLE)} WHERE user_id = %d AND course_id = %d AND step_id = %d AND kind IN (%s, %s) ORDER BY id DESC LIMIT 1",
			array( $user_id, $course_id, $step_id, self::KIND_VALIDATION, self::KIND_UNVALIDATE )
		);
		return self::KIND_VALIDATION === $kind;
	}

	/** Sortie en vigueur (dernière sortie non annulée) pour un stagiaire dans une session. */
	public function current_exit( int $user_id, int $course_id, int $group_id ): ?array {
		if ( ! $this->ready() ) {
			return null;
		}
		$rows = $this->db->rows(
			"SELECT * FROM {$this->db->table(self::TABLE)} WHERE user_id = %d AND course_id = %d AND group_id = %d AND kind IN (%s, %s) ORDER BY id DESC LIMIT 1",
			array( $user_id, $course_id, $group_id, self::KIND_EXIT, self::KIND_RETURN )
		);
		return $rows && self::KIND_EXIT === $rows[0]['kind'] ? $this->row( $rows[0] ) : null;
	}

	public function get( int $id ): ?array {
		if ( ! $this->ready() ) {
			return null;
		}
		$rows = $this->db->rows( "SELECT * FROM {$this->db->table(self::TABLE)} WHERE id = %d", array( $id ) );
		return $rows ? $this->row( $rows[0] ) : null;
	}

	/**
	 * Journal d'une formation pour des stagiaires (les actions sans formation, comme un effacement complet, sont incluses).
	 *
	 * @return array{by_step:array<int,array<int,int>>,manual:array<int,array<int,array>>,followups:array<int,array<int,array>>,exits:array<int,array>,entries:array<int,array>}
	 */
	public function for_course( array $user_ids, int $course_id, int $group_id = 0 ): array {
		$out = array( 'by_step' => array(), 'manual' => array(), 'followups' => array(), 'exits' => array(), 'entries' => array() );
		if ( ! $user_ids || ! $this->ready() ) {
			return $out;
		}
		$rows = $this->db->rows(
			"SELECT * FROM {$this->db->table(self::TABLE)} WHERE course_id IN (%d, 0) AND user_id IN (" . Db::in_ints( $user_ids ) . ') ORDER BY created_at, id',
			array( $course_id )
		);
		$reasons = array();
		foreach ( $rows as $r ) {
			$e = $this->row( $r );
			$u = $e['user_id'];
			$s = $e['step_id'];
			// Relances et sorties : propres à une session.
			if ( $group_id && $e['group_id'] !== $group_id && in_array( $e['kind'], array( self::KIND_FOLLOWUP, self::KIND_EXIT, self::KIND_RETURN ), true ) ) {
				continue;
			}
			switch ( $e['kind'] ) {
				case self::KIND_TIME:
					$out['by_step'][ $u ][ $s ] = ( $out['by_step'][ $u ][ $s ] ?? 0 ) + $e['delta_seconds'];
					break;
				case self::KIND_VALIDATION:
					$out['manual'][ $u ][ $s ] = $e;
					break;
				case self::KIND_UNVALIDATE:
					unset( $out['manual'][ $u ][ $s ] );
					break;
				case self::KIND_REASON:
					$reasons[ $e['ref_id'] ] = $e;
					break;
				case self::KIND_FOLLOWUP:
					$out['followups'][ $u ][] = $e;
					break;
				case self::KIND_EXIT:
					$out['exits'][ $u ] = $e;
					break;
				case self::KIND_RETURN:
					unset( $out['exits'][ $u ] );
					break;
			}
			$out['entries'][] = $e;
		}
		$cancelled = array();
		foreach ( $out['entries'] as $e ) {
			if ( self::KIND_TIME === $e['kind'] && $e['ref_id'] ) {
				$cancelled[ $e['ref_id'] ] = $e['id'];
			}
		}
		foreach ( $out['entries'] as &$e ) {
			$e['cancelled_by'] = $cancelled[ $e['id'] ] ?? 0;
			$e['added_reason'] = $reasons[ $e['id'] ] ?? null;
		}
		unset( $e );
		return $out;
	}

	protected function row( array $r ): array {
		return array(
			'id'               => (int) $r['id'],
			'kind'             => (string) $r['kind'],
			'user_id'          => (int) $r['user_id'],
			'course_id'        => (int) $r['course_id'],
			'step_id'          => (int) $r['step_id'],
			'group_id'         => (int) $r['group_id'],
			'delta_seconds'    => (int) $r['delta_seconds'],
			'measured_seconds' => (int) $r['measured_seconds'],
			'reason'           => (string) $r['reason'],
			'detail'           => (string) $r['detail'],
			'ref_id'           => (int) $r['ref_id'],
			'batch'            => (string) $r['batch'],
			'author_id'        => (int) $r['author_id'],
			'created_at'       => (string) $r['created_at'],
			'event_date'       => isset( $r['event_date'] ) && $r['event_date'] ? (string) $r['event_date'] : null,
		);
	}
}
