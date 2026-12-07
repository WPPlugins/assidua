<?php
namespace Assidua\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Plan;
use Assidua\CourseStructure;
use Assidua\Db;
use Assidua\Options;
use Assidua\QuizTyping;
use Assidua\SessionRepository;
use Assidua\Lms\Registry;

/**
 * Assistant de configuration, proposé au premier lancement : LMS, identité, sessions, type des quiz,
 * chronomètre et relances. Chaque étape enregistre ses réglages ; on peut le relancer depuis les réglages.
 */
class Setup {

	const SLUG     = 'assidua-assistant';
	const DONE     = 'assidua_setup_done';
	const REDIRECT = 'assidua_activation_redirect';

	const STEPS = array(
		1 => 'LMS',
		2 => 'Organisme',
		3 => 'Sessions',
		4 => 'Type des quiz',
		5 => 'Chronomètre et relances',
	);

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 13 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_assidua_assistant', array( __CLASS__, 'save' ) );
	}

	/** À l'activation : ouvrir l'assistant au prochain écran d'administration (si jamais terminé). */
	public static function on_activate(): void {
		if ( ! get_option( self::DONE ) ) {
			set_transient( self::REDIRECT, 1, 60 );
		}
	}

	public static function maybe_redirect(): void {
		if ( ! get_transient( self::REDIRECT ) ) {
			return;
		}
		delete_transient( self::REDIRECT );
		if ( function_exists( 'assidua_fs' ) ) {
			return; // Freemius ouvre l'assistant après l'écran d'accueil (réglage « first-path »).
		}
		if ( wp_doing_ajax() || isset( $_GET['activate-multi'] ) || ! current_user_can( Page::capability() ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		wp_safe_redirect( self::url( 1 ) );
		exit;
	}

	public static function notice(): void {
		if ( get_option( self::DONE ) || ! current_user_can( Page::capability() ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id = $screen ? (string) $screen->id : '';
		$ours = false !== strpos( $id, 'assidua' ) || false !== strpos( $id, SessionRepository::POST_TYPE ) || 'plugins' === $id;
		if ( ! $ours || false !== strpos( $id, self::SLUG ) ) {
			return;
		}
		echo '<div class="notice notice-info is-dismissible"><p><strong>Assidua</strong> : quelques réglages en 5 étapes pour démarrer. <a class="button button-primary" href="' . esc_url( self::url( 1 ) ) . '">Lancer l\'assistant de configuration</a></p></div>';
	}

	public static function menu(): void {
		add_submenu_page( Page::SLUG, 'Assistant de configuration', 'Assistant', Page::capability(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function url( int $step ): string {
		return add_query_arg( array( 'page' => self::SLUG, 'etape' => $step ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		$step = isset( $_GET['etape'] ) ? max( 1, min( 5, absint( $_GET['etape'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap assidua"><h1>Assistant de configuration</h1>';
		echo '<ol class="assidua-etapes">';
		foreach ( self::STEPS as $n => $label ) {
			echo '<li class="' . ( $n === $step ? 'actif' : '' ) . '">' . (int) $n . '. ' . esc_html( $label ) . '</li>';
		}
		echo '</ol><div class="assidua-carte"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_assistant' );
		echo '<input type="hidden" name="action" value="assidua_assistant"><input type="hidden" name="etape" value="' . (int) $step . '">';
		call_user_func( array( __CLASS__, 'step' . $step ) );
		echo '<p>';
		if ( $step > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $step - 1 ) ) . '">Précédent</a> ';
		}
		echo '<button class="button button-primary">' . ( 5 === $step ? 'Terminer' : 'Enregistrer et continuer' ) . '</button></p></form></div>';
		echo '<p><a href="' . esc_url( add_query_arg( array( 'action' => 'assidua_assistant', 'passer' => 1, '_wpnonce' => wp_create_nonce( 'assidua_assistant' ) ), admin_url( 'admin-post.php' ) ) ) . '">Passer l\'assistant</a> : les réglages restent modifiables dans « Réglages ».</p></div>';
	}

	private static function step1(): void {
		$active = Registry::active();
		echo '<h2>Votre LMS</h2>';
		if ( ! $active ) {
			echo '<div class="notice notice-warning inline"><p>Aucun LMS pris en charge n\'est actif sur ce site (LearnDash, Tutor LMS ou LearnPress). L\'extension lit les données du LMS : activez-le, puis revenez à cet assistant.</p></div>';
		} else {
			echo '<p>LMS détecté(s) : <strong>' . esc_html( implode( ', ', array_map( static function ( $a ) { return $a->label(); }, $active ) ) ) . '</strong>.</p>';
		}
		echo '<p><label for="assidua-lms"><strong>LMS utilisé par défaut</strong></label><br><select id="assidua-lms" name="o[lms]"><option value="auto">Automatique (premier LMS actif)</option>';
		foreach ( $active ? $active : Registry::all() as $id => $a ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( Options::get( 'lms' ), $id, false ) . '>' . esc_html( $a->label() ) . '</option>';
		}
		echo '</select></p><p class="description">Chaque session garde son LMS : vous pourrez suivre des sessions de plusieurs LMS.</p>';
	}

	private static function step2(): void {
		$o = Options::all();
		echo '<h2>Votre organisme</h2><p>Ces informations figurent sur les relevés PDF et le classeur Excel. Le logo et les couleurs se règlent ensuite dans « Réglages > Identité et LMS ».</p><table class="form-table"><tbody>';
		echo '<tr><th><label for="assidua-org">Nom de l\'organisme</label></th><td><input type="text" id="assidua-org" name="o[org_name]" value="' . esc_attr( $o['org_name'] ? $o['org_name'] : get_bloginfo( 'name' ) ) . '" class="regular-text"></td></tr>';
		echo '<tr><th><label for="assidua-nda">Numéro de déclaration d\'activité</label></th><td><input type="text" id="assidua-nda" name="o[org_nda]" value="' . esc_attr( $o['org_nda'] ) . '" class="regular-text"></td></tr>';
		echo '<tr><th><label for="assidua-adr">Adresse</label></th><td><textarea id="assidua-adr" name="o[org_address]" rows="3" class="large-text">' . esc_textarea( $o['org_address'] ) . '</textarea></td></tr>';
		echo '<tr><th><label for="assidua-col">Couleur principale</label></th><td><input type="color" id="assidua-col" name="o[color_primary]" value="#' . esc_attr( Options::hex( 'color_primary' ) ) . '"></td></tr>';
		echo '</tbody></table>';
	}

	private static function step3(): void {
		$repo     = new SessionRepository( new Db() );
		$sessions = $repo->list();
		echo '<h2>Vos sessions</h2><p>Une session réunit une ou plusieurs formations, des dates, une modalité et des stagiaires. Les relevés se font par session.</p>';
		echo '<p>' . ( $sessions ? count( $sessions ) . ' session(s) déjà créée(s).' : 'Aucune session pour l\'instant.' ) . '</p>';
		$groups = 0;
		foreach ( Registry::active() as $a ) {
			$groups += count( $a->native_groups() );
		}
		if ( $groups ) {
			echo '<p>' . (int) $groups . ' groupe(s) LearnDash trouvé(s) : chacun peut devenir une session en un clic.</p>';
			echo '<table class="form-table"><tbody><tr><th>Dates des groupes</th><td>Champs de date à reprendre (facultatif) : début <input type="text" name="o[group_start_meta]" value="' . esc_attr( (string) Options::get( 'group_start_meta' ) ) . '" class="regular-text" style="width:10em" placeholder="debut"> fin <input type="text" name="o[group_end_meta]" value="' . esc_attr( (string) Options::get( 'group_end_meta' ) ) . '" class="regular-text" style="width:10em" placeholder="fin"><p class="description">Nom du champ personnalisé (par exemple un champ ACF) qui porte les dates sur les groupes.</p></td></tr></tbody></table>';
			echo '<p><a class="button" href="' . esc_url( add_query_arg( 'page', Sessions::IMPORT_SLUG, admin_url( 'admin.php' ) ) ) . '" target="_blank" rel="noopener">Importer des groupes (nouvel onglet)</a></p>';
		}
		echo '<p><a class="button" href="' . esc_url( admin_url( 'post-new.php?post_type=' . SessionRepository::POST_TYPE ) ) . '" target="_blank" rel="noopener">Créer une session (nouvel onglet)</a></p>';
		echo '<p class="description">Vous pouvez aussi continuer et créer vos sessions plus tard, depuis le menu « Sessions ».</p>';
	}

	private static function step4(): void {
		$db  = new Db();
		$lms = Registry::current( $db );
		$kw  = (array) Options::get( 'quiz_keywords' );
		echo '<h2>Type des quiz</h2><p>Le type de chaque quiz (pré-test, quiz de module, post-test, satisfaction) est déduit de son titre et de celui de l\'étape ou de la section qui le contient. Vérifiez les mots-clés, puis l\'aperçu ci-dessous.</p><table class="form-table"><tbody>';
		foreach ( array( QuizTyping::IGNORED, QuizTyping::SATISFACTION, QuizTyping::PRE_TEST, QuizTyping::POST_TEST ) as $t ) {
			echo '<tr><th>' . esc_html( QuizTyping::LABELS[ $t ] ) . '</th><td><input type="text" name="kw[' . esc_attr( $t ) . ']" value="' . esc_attr( (string) ( $kw[ $t ] ?? '' ) ) . '" class="large-text"></td></tr>';
		}
		echo '</tbody></table>';
		$adapters = Registry::active();
		if ( ! $adapters ) {
			$adapters = array( $lms->id() => $lms );
		}
		$rows = '';
		foreach ( $adapters as $a ) {
			$cs = new CourseStructure( $db, $a );
			foreach ( array_slice( $a->courses(), 0, 15, true ) as $id => $title ) {
				$n     = array_count_values( array_filter( array_column( $cs->steps( (int) $id ), 'quiz_type' ) ) );
				$rows .= '<tr>' . ( count( $adapters ) > 1 ? '<td>' . esc_html( $a->label() ) . '</td>' : '' ) . '<td>' . esc_html( $title ) . '</td>';
				foreach ( array( QuizTyping::PRE_TEST, QuizTyping::MODULE_QUIZ, QuizTyping::POST_TEST, QuizTyping::SATISFACTION, QuizTyping::IGNORED ) as $t ) {
					$v     = (int) ( $n[ $t ] ?? 0 );
					$rows .= '<td' . ( ! $v && in_array( $t, array( QuizTyping::PRE_TEST, QuizTyping::POST_TEST ), true ) ? ' class="assidua-alerte"' : '' ) . '>' . $v . '</td>';
				}
				$rows .= '</tr>';
			}
		}
		if ( $rows ) {
			echo '<h3>Aperçu (15 premières formations par LMS)</h3><table class="widefat striped"><thead><tr>' . ( count( $adapters ) > 1 ? '<th>LMS</th>' : '' ) . '<th>Formation</th><th>Pré-test</th><th>Quiz de module</th><th>Post-test</th><th>Satisfaction</th><th>À ignorer</th></tr></thead><tbody>' . wp_kses_post( $rows ) . '</tbody></table>';
			echo '<p class="description">En rouge : aucun pré-test ou post-test trouvé. Corrigez les mots-clés, ou le type quiz par quiz dans « Réglages > Type des quiz ». L\'aperçu se met à jour après l\'enregistrement.</p>';
			echo '<p><button class="button" name="rester" value="1">Enregistrer et revoir l\'aperçu</button></p>';
		}
	}

	private static function step5(): void {
		echo '<h2>Chronomètre et relances</h2>';
		if ( has_action( 'assidua_setup_last_step' ) ) {
			echo '<table class="form-table"><tbody>';
			do_action( 'assidua_setup_last_step' );
			echo '</tbody></table>';
			return;
		}
		echo '<p>Les relevés utilisent le temps déjà mesuré sur ce site (par exemple par le chronomètre d\'Uncanny Toolkit) et les données de votre LMS. Rien n\'est ajouté aux pages de formation.</p>';
		echo wp_kses_post( Plan::notice( 'Chronomètre de temps actif intégré et relances automatiques' ) );
	}

	public static function save(): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( 'assidua_assistant' );
		if ( ! empty( $_REQUEST['passer'] ) ) {
			update_option( self::DONE, time(), false );
			wp_safe_redirect( add_query_arg( 'page', Settings::SLUG, admin_url( 'admin.php' ) ) );
			exit;
		}
		$step = max( 1, min( 5, absint( $_POST['etape'] ?? 1 ) ) );
		$in   = map_deep( wp_unslash( (array) ( $_POST['o'] ?? array() ) ), 'sanitize_text_field' );
		switch ( $step ) {
			case 1:
				$lms = sanitize_key( (string) ( $in['lms'] ?? 'auto' ) );
				Options::update( array( 'lms' => 'auto' === $lms || Registry::get( $lms ) ? $lms : 'auto' ) );
				break;
			case 2:
				$c = sanitize_hex_color( (string) ( $in['color_primary'] ?? '' ) );
				Options::update(
					array_filter(
						array(
							'org_name'      => sanitize_text_field( (string) ( $in['org_name'] ?? '' ) ),
							'org_nda'       => sanitize_text_field( (string) ( $in['org_nda'] ?? '' ) ),
							'org_address'   => Settings::posted_address(),
							'color_primary' => $c ? $c : null,
						),
						static function ( $v ) { return null !== $v; }
					)
				);
				break;
			case 3:
				if ( isset( $in['group_start_meta'] ) ) {
					Options::update( array( 'group_start_meta' => sanitize_text_field( (string) $in['group_start_meta'] ), 'group_end_meta' => sanitize_text_field( (string) ( $in['group_end_meta'] ?? '' ) ) ) );
				}
				break;
			case 4:
				$kw  = map_deep( wp_unslash( (array) ( $_POST['kw'] ?? array() ) ), 'sanitize_text_field' );
				$out = array();
				foreach ( array_keys( QuizTyping::DEFAULT_KEYWORDS ) as $t ) {
					$out[ $t ] = implode( ', ', array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $kw[ $t ] ?? '' ) ) ) ), 'strlen' ) );
				}
				Options::update( array( 'quiz_keywords' => $out ) );
				if ( ! empty( $_POST['rester'] ) ) {
					wp_safe_redirect( self::url( 4 ) );
					exit;
				}
				break;
			case 5:
				do_action( 'assidua_setup_last_step_save', $in );
				update_option( self::DONE, time(), false );
				wp_safe_redirect( add_query_arg( array( 'page' => Page::SLUG, 'assidua_msg' => rawurlencode( 'Configuration terminée. Choisissez une session pour voir ses relevés.' ), 'assidua_ok' => 1 ), admin_url( 'admin.php' ) ) );
				exit;
		}
		wp_safe_redirect( self::url( $step + 1 ) );
		exit;
	}
}
