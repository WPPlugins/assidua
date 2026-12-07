<?php
namespace Assidua\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Plan;
use Assidua\Db;
use Assidua\CourseStructure;
use Assidua\SessionRepository;
use Assidua\SessionReport;
use Assidua\Corrections;
use Assidua\Lms\Registry;
use Assidua\Options;
use Assidua\LearnerData;

/**
 * Écran d'administration « Assidua > Relevés » : choix d'une session et aperçu des relevés.
 * Les données du LMS ne sont réécrites que par une validation manuelle, motif obligatoire, tracée au journal.
 */
class Page {

	const SLUG = 'assidua';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( 'Assidua\\Corrections', 'install' ) );
		add_action( 'admin_init', array( 'Assidua\\Timer\\Store', 'install' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Écran d'administration de l'extension (pages « assidua… » et sessions). */
	public static function is_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		return false !== strpos( (string) $screen->id, 'assidua' ) || SessionRepository::POST_TYPE === (string) $screen->post_type;
	}

	/** Styles (aux couleurs réglées dans « Identité ») et script des écrans de l'extension. */
	public static function assets(): void {
		if ( ! self::is_own_screen() ) {
			return;
		}
		wp_register_style( 'assidua-admin', false, array(), ASSIDUA_VERSION );
		wp_enqueue_style( 'assidua-admin' );
		wp_add_inline_style( 'assidua-admin', self::css() );
		wp_enqueue_script( 'assidua-admin', plugins_url( 'assets/admin.js', ASSIDUA_FILE ), array( 'jquery' ), ASSIDUA_VERSION, true );
	}

	/**
	 * Droit d'accès : « assidua_manage », donné aux administrateurs et au rôle « Responsable pédagogique ».
	 * Modifiable par le filtre « assidua_capability ».
	 */
	public static function capability(): string {
		return (string) apply_filters( 'assidua_capability', Corrections::CAP );
	}

	public static function menu(): void {
		add_menu_page( 'Assidua', 'Assidua', self::capability(), self::SLUG, array( __CLASS__, 'render' ), self::menu_icon(), 31 );
	}

	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'assidua' ) );
		}
		$db       = new Db();
		$repo     = new SessionRepository( $db );
		$all      = isset( $_GET['toutes'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$from     = $all ? null : gmdate( 'Ymd', strtotime( '-12 months' ) );
		$sessions = $repo->list( $from );
		$selected = isset( $_GET['session'] ) ? absint( $_GET['session'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification

		echo '<div class="wrap assidua">';
		echo '<h1>Relevés des sessions</h1>';
		echo '<p class="description">Données enregistrées par le LMS, non retouchées. Le temps est un temps actif : le chronomètre s\'arrête après une période sans activité et ne compte pas la lecture hors ligne des documents téléchargés.</p>';

		echo '<form method="get" class="assidua-choix"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		if ( $all ) {
			echo '<input type="hidden" name="toutes" value="1">';
		}
		echo '<label for="assidua-session"><strong>Session</strong></label> <select id="assidua-session" name="session"><option value="">Choisir une session</option>';
		foreach ( array_reverse( $sessions ) as $s ) {
			$label = $s['title'] . ( $s['debut'] ? ' (' . self::d( $s['debut'] ) . ' au ' . self::d( $s['fin'] ) . ')' : '' );
			printf( '<option value="%d"%s>%s</option>', (int) $s['id'], selected( $selected, $s['id'], false ), esc_html( $label ) );
		}
		echo '</select> <button class="button button-primary">Afficher</button> ';
		$toggle = $all ? remove_query_arg( 'toutes' ) : add_query_arg( 'toutes', '1' );
		echo '<a href="' . esc_url( $toggle ) . '">' . ( $all ? 'Sessions des 12 derniers mois' : 'Toutes les sessions' ) . '</a></form>';

		if ( isset( $_GET['assidua_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$cls = ! empty( $_GET['assidua_ok'] ) ? 'notice-success' : 'notice-error'; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['assidua_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( $selected ) {
			$report = ( new SessionReport( $db ) )->build( $selected, time() );
			if ( ! $report ) {
				echo '<div class="notice notice-error"><p>Session introuvable.</p></div>';
			} else {
				self::report( $report );
			}
		}
		echo '</div>';
	}

	private static function report( array $r ): void {
		$s = $r['session'];
		echo '<h2>' . esc_html( $s['title'] ) . '</h2>';
		echo '<p>Du ' . esc_html( self::d( $s['debut'] ) ) . ' au ' . esc_html( self::d( $s['fin'] ) ) . ' · '
			. esc_html( SessionRepository::TYPE_LABELS[ $s['type'] ] ?? $s['type'] ) . ' · ' . esc_html( $s['lms_label'] ?? '' )
			. ( current_user_can( 'edit_post', $s['id'] ) ? ' (<a href="' . esc_url( (string) get_edit_post_link( $s['id'] ) ) . '">modifier la session</a>)' : '' )
			. ' · édité le ' . esc_html( wp_date( 'd/m/Y à H:i', $r['generated_at'] ) ) . '</p>';
		do_action( 'assidua_report_header', $s );
		if ( ! $r['courses'] ) {
			echo '<div class="notice notice-warning inline"><p>Aucune formation n\'est choisie pour cette session : <a href="' . esc_url( (string) get_edit_post_link( $s['id'] ) ) . '">modifier la session</a>.</p></div>';
			return;
		}
		$names = self::names( $s['users'] );
		do_action( 'assidua_report_forms', $r, $names );
		if ( ! Plan::pro() ) {
			echo wp_kses_post( Plan::notice( 'Exports Excel et PDF, feuille d\'émargement, relances notées, sorties, validations et corrections tracées' ) );
		}
		foreach ( $r['courses'] as $c ) {
			echo '<h3>' . esc_html( get_the_title( $c['course_id'] ) ) . '</h3>';
			do_action( 'assidua_report_exports', $s, (int) $c['course_id'] );
			self::summary( $c['summary'], count( $c['steps'] ) );
			self::to_follow( $c['to_follow'], $names, $c['course_id'], $s );
			self::results( $c, $names );
			self::attendance( $c, $names, $s );
			self::followups_and_exits( $c, $names, $s );
			self::journal( $c, $names, $s );
		}
	}

	private static function summary( array $m, int $steps ): void {
		$b = $m['by_status'];
		$rows = array(
			'Inscrits'                                 => $m['enrolled'],
			'Terminé / en cours / non commencé'        => $b['termine'] . ' / ' . $b['en_cours'] . ' / ' . $b['non_commence'],
			'Étapes du parcours'                       => $steps,
			'Taux de réalisation (étapes validées / prévues)' => self::pct( $m['completion_rate'] ) . ( ! empty( $m['manual_validations'] ) ? ' (dont ' . (int) $m['manual_validations'] . ' étape(s) validée(s) manuellement)' : '' ),
			'Temps actif moyen (stagiaires ayant terminé)' => null === $m['avg_seconds_completed'] ? '–' : self::h( $m['avg_seconds_completed'] ),
			'Heures réalisées / prévues (tous stagiaires)' => null === $m['planned_hours'] ? 'durée prévue non renseignée sur la session' : self::h( $m['realized_seconds'] ) . ' / ' . self::h( (int) round( $m['planned_hours'] * 3600 ) * $m['enrolled'] ) . ' (non réalisé : ' . self::h( (int) $m['not_realized_seconds'] ) . ')',
			'Jours actifs en moyenne / connexions pendant la session' => ( null === $m['avg_active_days'] ? '–' : str_replace( '.', ',', (string) $m['avg_active_days'] ) ) . ' / ' . (int) $m['logins'],
			'Pré-test / post-test (moyennes)'          => self::pct( $m['avg_pre_test'] ) . ' / ' . self::pct( $m['avg_post_test'] ),
			'Évolution moyenne'                        => null === $m['avg_evolution'] ? '–' : self::signed( $m['avg_evolution'] ) . ' points',
			'Réponses au questionnaire de satisfaction' => $m['satisfaction_responses'],
			'Sorties : abandons / désistements'       => (int) ( $m['exits']['abandon'] ?? 0 ) . ' / ' . (int) ( $m['exits']['desistement'] ?? 0 ),
			'Relances notées'                         => (int) ( $m['followups'] ?? 0 ),
		);
		echo '<table class="widefat striped assidua-synthese"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function to_follow( array $f, array $names, int $course_id, array $session ): void {
		echo '<h4>Stagiaires à relancer</h4>';
		if ( null === $f['elapsed'] ) {
			echo '<p class="description">Sans objet (session terminée, à venir, ou présentiel avec le LMS en support).</p>';
			return;
		}
		if ( ! $f['learners'] ) {
			echo '<p>Aucun : tous les stagiaires avancent au rythme de la session (' . (int) $f['elapsed'] . ' % écoulés).</p>';
			return;
		}
		$can = self::can_act();
		echo '<p class="description">Session écoulée à ' . (int) $f['elapsed'] . ' %. Stagiaires dont la progression est inférieure (les stagiaires sortis ne sont pas listés).' . ( $can ? ' Après chaque relance, la noter ici : date, moyen et réponse.' : '' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>Stagiaire</th><th>Statut</th><th>Progression</th><th>Dernière activité</th><th>Fin de session dans</th><th>Dernière relance</th>' . ( $can ? '<th></th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $f['learners'] as $l ) {
			$last = $l['last_followup'];
			$key  = $l['user_id'] . '-' . $course_id;
			printf(
				'<tr><td>%s</td><td>%s</td><td>%d %%</td><td>%s</td><td>%d jours</td><td>%s</td>%s</tr>',
				esc_html( $names[ $l['user_id'] ] ?? '#' . $l['user_id'] ),
				esc_html( self::status( $l['status'] ) ),
				(int) $l['progression'],
				esc_html( $l['last_activity'] ? wp_date( 'd/m/Y', $l['last_activity'] ) : 'jamais' ),
				(int) $l['days_left'],
				esc_html( $last ? self::d( $last['event_date'] ) . ', ' . ( Corrections::CHANNELS[ $last['detail'] ] ?? $last['detail'] ) . ( $l['followups'] > 1 ? ' (' . $l['followups'] . ' relances)' : '' ) : 'aucune' ),
				$can ? '<td class="assidua-actions">' . wp_kses( self::links( 'follow', array( 'session' => $session, 'course_id' => $course_id, 'learner' => $l ) ), self::action_tags() ) . '</td>' : ''
			);
		}
		echo '</tbody></table>';
	}

	/** Relances notées et sorties de la session (indicateurs 12, 19 et 32). */
	private static function followups_and_exits( array $c, array $names, array $session ): void {
		echo '<h4>Relances et sorties</h4>';
		$rows = array();
		foreach ( $c['learners'] as $l ) {
			foreach ( $l['followups'] as $e ) {
				$rows[] = array( $e['event_date'], $l['user_id'], 'Relance', ( Corrections::CHANNELS[ $e['detail'] ] ?? $e['detail'] ), $e['reason'], $e['author_id'], '' );
			}
			if ( $l['exit'] ) {
				$x      = $l['exit'];
				$action = self::can_act() ? self::links( 'exit', array( 'session' => $session, 'course_id' => $c['course_id'], 'learner' => $l ) ) : '';
				$rows[] = array( $x['date'], $l['user_id'], Corrections::EXIT_TYPES[ $x['type'] ] ?? $x['type'], Corrections::EXIT_CAUSES[ $x['cause'] ] ?? $x['cause'], $x['comment'], $x['author_id'], $action );
			}
		}
		if ( ! $rows ) {
			echo '<p class="description">Aucune relance notée et aucune sortie déclarée pour cette session.</p>';
		} else {
			usort( $rows, static function ( $a, $b ) { return strcmp( (string) $a[0], (string) $b[0] ); } );
			echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Stagiaire</th><th>Nature</th><th>Moyen ou cause</th><th>Réponse ou commentaire</th><th>Noté par</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td class="assidua-actions">%s</td></tr>',
					esc_html( self::d( $r[0] ) ),
					esc_html( $names[ $r[1] ] ?? '#' . $r[1] ),
					esc_html( $r[2] ),
					esc_html( $r[3] ),
					esc_html( $r[4] ),
					esc_html( self::author( $r[5] ) ),
					wp_kses( $r[6], self::action_tags() )
				);
			}
			echo '</tbody></table>';
		}
		$causes = $c['summary']['exits']['causes'] ?? array();
		if ( $causes ) {
			$parts = array();
			foreach ( $causes as $k => $n ) {
				$parts[] = ( Corrections::EXIT_CAUSES[ $k ] ?? $k ) . ' : ' . (int) $n;
			}
			echo '<p><strong>Causes des sorties</strong> : ' . esc_html( implode( ' ; ', $parts ) ) . '</p>';
		}
		echo '<p class="description">Une relance ou une sortie ne modifie pas les données du LMS. Les stagiaires sortis restent dans les relevés et ne figurent plus dans la liste à relancer. Une sortie déclarée par erreur s\'annule avec un motif.</p>';
	}

	private static function results( array $c, array $names ): void {
		$modules = array_values( array_filter( $c['steps'], static function ( $s ) { return CourseStructure::MODULE_QUIZ === $s['quiz_type']; } ) );
		echo '<h4>Relevé de résultats</h4><div class="assidua-scroll"><table class="widefat striped"><thead><tr><th>Stagiaire</th><th>Statut</th><th>Pré-test</th>';
		foreach ( $modules as $i => $m ) {
			echo '<th title="' . esc_attr( $m['title'] ) . '">Quiz ' . (int) ( $i + 1 ) . '</th>';
		}
		echo '<th>Post-test</th><th>Évolution</th><th>Satisfaction</th></tr></thead><tbody>';
		foreach ( $c['learners'] as $l ) {
			$r = $l['results'];
			echo '<tr><td>' . esc_html( $names[ $l['user_id'] ] ?? '#' . $l['user_id'] ) . '</td><td>' . esc_html( self::status( $l['status'] ) ) . '</td>';
			echo '<td>' . esc_html( self::cell( $r['pre_test'] ) ) . '</td>';
			$by = array_column( $r['modules'], null, 'quiz_id' );
			foreach ( $modules as $m ) {
				echo '<td>' . esc_html( self::cell( $by[ $m['id'] ] ?? null ) ) . '</td>';
			}
			echo '<td>' . esc_html( self::cell( $r['post_test'] ) ) . '</td><td>' . esc_html( null === $r['evolution'] ? '–' : self::signed( $r['evolution'] ) ) . '</td>';
			echo '<td>' . ( empty( $r['satisfaction']['answered'] ) ? '–' : esc_html( 'répondu le ' . wp_date( 'd/m/Y', $r['satisfaction']['answered'] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table></div><p class="description">Pré-test : première tentative. Quiz de module et post-test : dernière tentative (nombre de tentatives entre parenthèses s\'il y en a plusieurs).</p>';
	}

	private static function attendance( array $c, array $names, array $session ): void {
		echo '<h4>Relevé d\'assiduité, étape par étape</h4>';
		$can = self::can_act();
		if ( $can && count( $c['learners'] ) > 1 ) {
			echo wp_kses( self::links( 'batch', array( 'session' => $session, 'course_id' => $c['course_id'] ) ), self::action_tags() );
		}
		foreach ( $c['learners'] as $l ) {
			$corrected = $l['seconds'] !== $l['measured_seconds'];
			printf(
				'<details class="assidua-stagiaire"%s><summary><strong>%s</strong> · %s · %d/%d étapes (%d %%) · temps actif %s%s%s</summary>',
				self::open_for( $l['user_id'] ) ? ' open' : '',
				esc_html( $names[ $l['user_id'] ] ?? '#' . $l['user_id'] ),
				esc_html( self::status( $l['status'] ) . ( $l['exit'] ? ' · ' . ( 'desistement' === $l['exit']['type'] ? 'désistement' : 'abandon' ) . ' le ' . self::d( $l['exit']['date'] ) : '' ) ),
				(int) $l['validated'],
				(int) $l['total'],
				(int) $l['progression'],
				esc_html( self::h( $l['seconds'] ) ),
				$corrected ? esc_html( ' (dont correction ' . self::hs( $l['seconds'] - $l['measured_seconds'] ) . ')' ) : '',
				esc_html( self::engagement_text( $l ) )
			);
			if ( $can ) {
				echo '<p class="assidua-actions-ligne">' . wp_kses( self::links( 'learner', array( 'session' => $session, 'course_id' => $c['course_id'], 'learner' => $l ) ), self::action_tags() ) . '</p>';
			}
			echo '<table class="widefat striped"><thead><tr><th>Étape</th><th>Type</th><th>1er accès</th><th>Validée le</th><th>Temps mesuré</th><th>Correction</th><th>Temps retenu</th><th>Statut</th><th>Progression</th>' . ( $can ? '<th></th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $l['steps'] as $st ) {
				$link = $can ? self::links( 'step', array( 'session' => $session, 'course_id' => $c['course_id'], 'learner' => $l, 'step' => $st ) ) : '';
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d %%</td>%s</tr>',
					esc_html( $st['title'] ),
					esc_html( self::type( $st ) ),
					esc_html( $st['first'] ? wp_date( 'd/m/Y', $st['first'] ) : '' ),
					esc_html( $st['completed'] ? wp_date( 'd/m/Y', $st['completed'] ) : '' ),
					esc_html( $st['measured'] ? self::h( $st['measured'] ) : '' ),
					$st['correction'] ? '<strong>' . esc_html( self::hs( $st['correction'] ) ) . '</strong>' : '',
					esc_html( $st['seconds'] ? self::h( $st['seconds'] ) : '' ),
					esc_html( self::status( $st['status'] ) . ( $st['manual'] ? ' (validation manuelle)' : '' ) . ( $st['correction'] ? ' (temps corrigé)' : '' ) ),
					(int) $st['progression'],
					$can ? '<td class="assidua-actions">' . wp_kses( $link, self::action_tags() ) . '</td>' : ''
				);
			}
			if ( $l['unassigned_seconds'] ) {
				echo '<tr><td><em>Temps non rattaché à une étape actuelle du parcours</em></td><td></td><td></td><td></td><td>' . esc_html( self::h( $l['unassigned_seconds'] ) ) . '</td><td></td><td>' . esc_html( self::h( $l['unassigned_seconds'] ) ) . '</td><td></td><td></td>' . ( $can ? '<td></td>' : '' ) . '</tr>';
			}
			echo '<tr class="assidua-total"><td>Total</td><td></td><td></td><td>' . esc_html( $l['course_completed'] ? 'formation terminée le ' . wp_date( 'd/m/Y', $l['course_completed'] ) : '' ) . '</td><td>' . esc_html( self::h( $l['measured_seconds'] ) ) . '</td><td>' . ( $corrected ? esc_html( self::hs( $l['seconds'] - $l['measured_seconds'] ) ) : '' ) . '</td><td>' . esc_html( self::h( $l['seconds'] ) ) . '</td><td>' . esc_html( self::status( $l['status'] ) ) . '</td><td>' . (int) $l['progression'] . ' %</td>' . ( $can ? '<td></td>' : '' ) . '</tr>';
			echo '</tbody></table></details>';
		}
	}

	/** Journal de la formation pour les stagiaires de la session. */
	private static function journal( array $c, array $names, array $session ): void {
		echo '<h4>Journal des corrections</h4>';
		if ( ! $c['corrections'] ) {
			echo '<p class="description">Aucune correction : tous les temps et toutes les validations sont ceux enregistrés par le LMS.</p>';
			return;
		}
		$titles = array_column( $c['steps'], 'title', 'id' );
		$can    = self::can_act();
		echo '<div class="assidua-scroll"><table class="widefat striped"><thead><tr><th>N°</th><th>Date</th><th>Stagiaire</th><th>Étape</th><th>Nature</th><th>Détail</th><th>Motif</th><th>Auteur</th>' . ( $can ? '<th></th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $c['corrections'] as $e ) {
			if ( in_array( $e['kind'], array( Corrections::KIND_REASON, Corrections::KIND_FOLLOWUP, Corrections::KIND_EXIT, Corrections::KIND_RETURN ), true ) ) {
				continue; // motif : affiché avec l'action qu'il complète ; relances et sorties : section dédiée
			}
			list( $nature, $detail ) = self::describe( $e );
			$reason = $e['reason'];
			if ( Corrections::KIND_LD_ACTION === $e['kind'] ) {
				$reason = $e['added_reason'] ? $e['added_reason']['reason'] . ' (motif ajouté le ' . mysql2date( 'd/m/Y', $e['added_reason']['created_at'] ) . ' par ' . self::author( $e['added_reason']['author_id'] ) . ')' : '';
			} elseif ( Corrections::KIND_TIME === $e['kind'] && ! $e['ref_id'] && $e['cancelled_by'] ) {
				$detail .= ' · annulée (n° ' . $e['cancelled_by'] . ')';
			}
			$action = $can ? self::links( 'journal', array( 'session' => $session, 'course_id' => $c['course_id'], 'entry' => $e ) ) : '';
			printf(
				'<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>%s</tr>',
				(int) $e['id'],
				esc_html( mysql2date( 'd/m/Y H:i', $e['created_at'] ) ),
				esc_html( $names[ $e['user_id'] ] ?? '#' . $e['user_id'] ),
				esc_html( $e['step_id'] ? ( $titles[ $e['step_id'] ] ?? get_the_title( $e['step_id'] ) ?: '#' . $e['step_id'] ) : 'Toute la formation' ),
				esc_html( $nature ),
				esc_html( $detail ),
				'' === $reason ? '<strong class="assidua-alerte">À compléter</strong>' : esc_html( $reason ),
				esc_html( self::author( $e['author_id'] ) ),
				$can ? '<td class="assidua-actions">' . wp_kses( $action, self::action_tags() ) . '</td>' : ''
			);
		}
		echo '</tbody></table></div><p class="description">Le journal ne se modifie pas et ne se supprime pas : une annulation ajoute une ligne de sens contraire, avec son motif.' . ( $can ? ' Les actions faites directement dans le LMS sur la progression d\'un stagiaire sont ajoutées automatiquement.' : '' ) . '</p>';
	}

	/** @return array{0:string,1:string} nature, détail */
	public static function describe( array $e ): array {
		switch ( $e['kind'] ) {
			case Corrections::KIND_TIME:
				$d = 'Temps mesuré ' . self::h( $e['measured_seconds'] ) . ', correction ' . self::hs( $e['delta_seconds'] );
				return array( $e['ref_id'] ? 'Annulation de la correction n° ' . $e['ref_id'] : ( '' !== $e['batch'] ? 'Correction de temps (groupée)' : 'Correction de temps' ), $d );
			case Corrections::KIND_VALIDATION:
				return array( 'Validation manuelle', $e['detail'] );
			case Corrections::KIND_UNVALIDATE:
				return array( 'Retrait de validation', $e['detail'] );
			case Corrections::KIND_LD_ACTION:
				return array( 'Action dans le LMS', $e['detail'] );
		}
		return array( $e['kind'], $e['detail'] );
	}

	/** Les actions tracées (version Pro) sont-elles disponibles pour l'utilisateur courant ? */
	public static function can_act(): bool {
		return current_user_can( self::capability() ) && has_filter( 'assidua_action_links' );
	}

	/** Liens d'action fournis par la version Pro (chaîne vide sinon). */
	public static function links( string $type, array $args ): string {
		return (string) apply_filters( 'assidua_action_links', '', $type, $args );
	}

	/**
	 * Balises et attributs autorisés (wp_kses) pour les liens et formulaires d'action ajoutés par le filtre
	 * « assidua_action_links ».
	 */
	public static function action_tags(): array {
		$common = array( 'class' => true, 'id' => true, 'title' => true );
		return array(
				'a'        => $common + array( 'href' => true, 'target' => true, 'rel' => true ),
				'br'       => array(),
				'strong'   => $common,
				'span'     => $common,
				'p'        => $common,
				'div'      => $common,
				'details'  => $common + array( 'open' => true ),
				'summary'  => $common,
				'form'     => $common + array( 'method' => true, 'action' => true ),
				'fieldset' => $common,
				'legend'   => $common,
				'label'    => $common + array( 'for' => true ),
				'input'    => $common + array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'required' => true, 'min' => true, 'max' => true, 'step' => true, 'placeholder' => true, 'size' => true ),
				'select'   => $common + array( 'name' => true, 'required' => true ),
				'option'   => array( 'value' => true, 'selected' => true ),
				'textarea' => $common + array( 'name' => true, 'rows' => true, 'cols' => true, 'required' => true, 'placeholder' => true ),
				'button'   => $common + array( 'type' => true, 'name' => true, 'value' => true ),
		);
	}

	public static function url( int $session, array $args ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'session' => $session ), $args ), admin_url( 'admin.php' ) );
	}

	public static function author( int $id ): string {
		if ( 0 === $id ) {
			return 'Automatique';
		}
		$u = get_userdata( $id );
		return $u ? $u->display_name : '#' . $id;
	}

	public static function open_for( int $uid ): bool {
		return isset( $_GET['ouvert'] ) && absint( $_GET['ouvert'] ) === $uid; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function hs( int $sec ): string {
		return ( $sec < 0 ? '- ' : '+ ' ) . self::h( abs( $sec ) );
	}

	/** Noms affichés (écran d'administration uniquement). */
	public static function names( array $user_ids ): array {
		$out = array();
		foreach ( $user_ids as $id ) {
			$u          = get_userdata( $id );
			$out[ $id ] = $u ? trim( $u->last_name . ' ' . $u->first_name ) ?: $u->display_name : '#' . $id;
		}
		return $out;
	}

	private static function cell( ?array $c ): string {
		if ( ! $c || null === $c['percentage'] ) {
			return '–';
		}
		$v = rtrim( rtrim( number_format( $c['percentage'], 1, ',', '' ), '0' ), ',' ) . ' %';
		return esc_html( $v . ( $c['attempts'] > 1 ? ' (' . $c['attempts'] . ')' : '' ) );
	}

	public static function type( array $s ): string {
		$map = array(
			CourseStructure::PRE_TEST     => 'Pré-test',
			CourseStructure::MODULE_QUIZ  => 'Quiz de module',
			CourseStructure::POST_TEST    => 'Post-test',
			CourseStructure::SATISFACTION => 'Satisfaction',
		);
		if ( 'quiz' === $s['type'] ) {
			return $map[ $s['quiz_type'] ] ?? 'Quiz';
		}
		$labels = array( 'topic' => 'Chapitre', 'assignment' => 'Devoir', 'lesson' => 'Leçon' );
		return $labels[ $s['type'] ] ?? 'Leçon';
	}

	public static function status( string $s ): string {
		return array( SessionReport::STATUS_DONE => 'Terminé', SessionReport::STATUS_IN_PROGRESS => 'En cours', SessionReport::STATUS_NOT_STARTED => 'Non commencé' )[ $s ] ?? $s;
	}

	public static function h( int $sec ): string {
		return sprintf( '%d h %02d', intdiv( $sec, 3600 ), intdiv( $sec % 3600, 60 ) );
	}

	public static function signed( float $v ): string {
		return ( $v > 0 ? '+' : '' ) . rtrim( rtrim( number_format( $v, 1, ',', '' ), '0' ), ',' );
	}

	public static function pct( $v ): string {
		return null === $v ? '–' : rtrim( rtrim( number_format( (float) $v, 1, ',', '' ), '0' ), ',' ) . ' %';
	}

	public static function d( ?string $ymd ): string {
		return $ymd ? implode( '/', array_reverse( explode( '-', $ymd ) ) ) : '?';
	}

	/** Icône du menu : symbole Assidua monochrome (recoloré par WordPress selon le thème de l'administration). */
	public static function menu_icon(): string {
		$svg = (string) file_get_contents( ASSIDUA_DIR . '/assets/icone-menu.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fichier de l'extension.
		return '' === $svg ? 'dashicons-clipboard' : 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- icône de menu en URI de données, usage prévu par WordPress.
	}

	/** Feuille de style de l'écran (texte CSS), aux couleurs réglées dans « Identité ». */
	public static function css(): string {
		$p = '#' . Options::hex( 'color_primary' );
		$a = '#' . Options::hex( 'color_accent' );
		$r = '#' . Options::hex( 'color_alert' );
		$t = '#' . Options::tint( 'color_accent', 0.9 );
		$logo = esc_url( plugins_url( 'assets/assidua-symbole.svg', ASSIDUA_FILE ) );
		return '
		.assidua-pro-info{background:#EEF2F8;padding:8px 12px;border-radius:6px;max-width:900px}
		.wrap.assidua>h1{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.wrap.assidua>h1:before{content:"";width:30px;height:30px;flex:none;background:url(' . $logo . ') no-repeat center/contain}
		.assidua h1{color:' . $p . '}.assidua h2,.assidua h3{color:' . $p . ';margin-top:1.6em}.assidua h4{margin:1.4em 0 .4em}
		.assidua-choix{margin:1em 0;padding:12px;background:#fff;border-left:4px solid ' . $a . '}
		.assidua-synthese{max-width:720px}.assidua-synthese th{width:55%}
		.assidua .widefat thead th{background:' . $p . ';color:#fff}
		.assidua-scroll{overflow-x:auto}.assidua-stagiaire{margin:.5em 0;background:#fff;padding:8px;border:1px solid #CFD1D2}
		.assidua-stagiaire summary{cursor:pointer}.assidua-form{background:#fff;border-left:4px solid ' . $r . ';padding:4px 16px 8px;margin:1em 0}.assidua-total td{font-weight:600;background:' . $t . '}
		.assidua-actions{white-space:nowrap}.assidua-alerte,.widefat td.assidua-alerte{color:' . $r . ';font-weight:600}.assidua-actions-ligne{margin:.3em 0 .6em}.assidua-check{display:inline-block;min-width:240px;margin:2px 12px 2px 0}
		.assidua form{margin:1em 0}
		.assidua-etapes{display:flex;flex-wrap:wrap;gap:8px;margin:1em 0;padding:0;list-style:none}.assidua-etapes li{padding:6px 12px;border-radius:999px;background:#fff;border:1px solid #dcdcde}.assidua-etapes li.actif{background:' . $p . ';color:#fff;border-color:transparent}.assidua-carte{background:#fff;border:1px solid #dcdcde;padding:8px 20px 16px;max-width:900px}
		';
	}

	/** Jours actifs, connexions et dernière activité d'un stagiaire (indicateur 19). */
	public static function engagement_text( array $l ): string {
		$parts = array();
		if ( ! empty( $l['active_days'] ) ) {
			$parts[] = $l['active_days'] . ' jour' . ( $l['active_days'] > 1 ? 's' : '' ) . ' actif' . ( $l['active_days'] > 1 ? 's' : '' );
		}
		if ( ! empty( $l['logins'] ) ) {
			$parts[] = $l['logins'] . ' connexion' . ( $l['logins'] > 1 ? 's' : '' );
		}
		if ( ! empty( $l['last_activity'] ) ) {
			$parts[] = 'dernière activité le ' . wp_date( 'd/m/Y', $l['last_activity'] );
		}
		return $parts ? ' · ' . implode( ' · ', $parts ) : '';
	}
}
