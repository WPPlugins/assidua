<?php
namespace Assidua\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Db;
use Assidua\CourseStructure;
use Assidua\Options;
use Assidua\QuizTyping;
use Assidua\Plan;
use Assidua\Lms\Registry;
use Assidua\Timer\Sources;
use Assidua\Timer\Store;
use Assidua\Timer\UncannySource;

/**
 * Écran « Réglages » : identité de l'organisme et LMS, typage des quiz, relances automatiques.
 * Écrit l'option de l'extension et, pour le typage manuel, la méta « _assidua_quiz_type » sur le quiz.
 * Aucune donnée de suivi des stagiaires n'est modifiée.
 */
class Settings {

	const SLUG = 'assidua-reglages';

	const TABS = array(
		'general' => 'Identité et LMS',
		'quiz'    => 'Type des quiz',
		'chrono'  => 'Chronomètre',
		'relance' => 'Relances automatiques',
	);

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_assidua_reglages_general', array( __CLASS__, 'save_general' ) );
		add_action( 'admin_post_assidua_reglages_motscles', array( __CLASS__, 'save_keywords' ) );
		add_action( 'admin_post_assidua_reglages_quiz', array( __CLASS__, 'save_quiz' ) );
		add_action( 'admin_post_assidua_reglages_chrono', array( __CLASS__, 'save_chrono' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu(): void {
		add_submenu_page( Page::SLUG, 'Relevés', 'Relevés', Page::capability(), Page::SLUG, array( Page::class, 'render' ) );
		add_submenu_page( Page::SLUG, 'Réglages des relevés', 'Réglages', Page::capability(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function assets( string $hook ): void {
		if ( false !== strpos( $hook, self::SLUG ) ) {
			wp_enqueue_media();
		}
	}

	public static function render(): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		$tab = isset( $_GET['onglet'] ) && isset( self::TABS[ $_GET['onglet'] ] ) ? sanitize_key( $_GET['onglet'] ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap assidua"><h1>Réglages des relevés <a class="page-title-action" href="' . esc_url( Setup::url( 1 ) ) . '">Assistant de configuration</a>'
			. wp_kses_post( (string) apply_filters( 'assidua_settings_title_actions', '' ) ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::TABS as $k => $v ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $k ) ) . '">' . esc_html( $v ) . '</a>';
		}
		echo '</nav>';
		if ( isset( $_GET['assidua_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$cls = ! empty( $_GET['assidua_ok'] ) ? 'notice-success' : 'notice-error'; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['assidua_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( 'quiz' === $tab ) {
			self::quiz_tab();
		} elseif ( 'chrono' === $tab ) {
			self::chrono_tab();
		} elseif ( 'relance' === $tab ) {
			if ( has_action( 'assidua_settings_relance' ) ) {
				do_action( 'assidua_settings_relance' );
			} else {
				echo '<p>Les relances automatiques envoient aux stagiaires des e-mails à date fixe et en cas d\'inactivité, et notent chaque envoi dans leurs relances.</p>';
				echo wp_kses_post( Plan::notice( 'Relances automatiques' ) );
			}
		} else {
			self::general_tab();
		}
		echo '</div>';
	}

	public static function url( string $tab, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'onglet' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function back( string $tab, string $msg, bool $ok, array $args = array() ): void {
		wp_safe_redirect( add_query_arg( array( 'assidua_msg' => rawurlencode( $msg ), 'assidua_ok' => $ok ? 1 : 0 ), self::url( $tab, $args ) ) );
		exit;
	}

	private static function guard( string $nonce ): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( $nonce );
	}

	/* ---------------------------------------------------------- Identité et LMS */

	private static function general_tab(): void {
		$o      = Options::all();
		$active = Registry::active();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_reglages_general' );
		echo '<input type="hidden" name="action" value="assidua_reglages_general"><h2>Organisme</h2><p>Ces informations apparaissent dans l\'en-tête et le pied des relevés PDF et du classeur Excel.</p><table class="form-table"><tbody>';
		self::text_row( 'Nom de l\'organisme', 'org_name', $o['org_name'], 'Par défaut : le nom du site (' . get_bloginfo( 'name' ) . ').' );
		self::text_row( 'Numéro de déclaration d\'activité', 'org_nda', $o['org_nda'] );
		echo '<tr><th><label for="assidua-org_address">Adresse</label></th><td><textarea id="assidua-org_address" name="o[org_address]" rows="3" class="large-text">' . esc_textarea( $o['org_address'] ) . '</textarea></td></tr>';
		$logo = $o['logo_id'] ? wp_get_attachment_image_url( (int) $o['logo_id'], 'medium' ) : '';
		echo '<tr><th>Logo</th><td><input type="hidden" id="assidua-logo" name="o[logo_id]" value="' . (int) $o['logo_id'] . '">'
			. '<img id="assidua-logo-apercu" src="' . esc_url( (string) $logo ) . '" alt="" style="max-height:60px;display:' . ( $logo ? 'block' : 'none' ) . ';margin-bottom:8px">'
			. '<button type="button" class="button" id="assidua-logo-choisir">Choisir un logo</button> <button type="button" class="button-link" id="assidua-logo-retirer">Retirer</button>'
			. '<p class="description">Image PNG ou JPEG, de préférence large et sur fond blanc.</p></td></tr>';
		foreach ( array( 'color_primary' => 'Couleur principale (titres, en-têtes de tableaux)', 'color_accent' => 'Couleur secondaire (repères, fonds légers)', 'color_alert' => 'Couleur d\'alerte' ) as $k => $label ) {
			echo '<tr><th><label for="assidua-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input type="color" id="assidua-' . esc_attr( $k ) . '" name="o[' . esc_attr( $k ) . ']" value="' . esc_attr( '#' . Options::hex( $k ) ) . '"></td></tr>';
		}
		echo '<tr><th><label for="assidua-signature_text">Mention de signature</label></th><td><input type="text" id="assidua-signature_text" name="o[signature_text]" value="' . esc_attr( $o['signature_text'] ) . '" class="large-text"><p class="description">Imprimée au bas des relevés individuels d\'assiduité.</p></td></tr>';
		echo '<tr><th><label for="assidua-data_note">Mention sur l\'origine des données</label></th><td><input type="text" id="assidua-data_note" name="o[data_note]" value="' . esc_attr( $o['data_note'] ) . '" class="large-text"></td></tr>';
		echo '</tbody></table><h2>LMS</h2><table class="form-table"><tbody><tr><th><label for="assidua-lms">LMS utilisé par défaut</label></th><td><select id="assidua-lms" name="o[lms]"><option value="auto">Automatique (premier LMS actif)</option>';
		foreach ( Registry::all() as $id => $a ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $o['lms'], $id, false ) . '>' . esc_html( $a->label() . ( $a->is_active() ? '' : ' (non actif sur ce site)' ) ) . '</option>';
		}
		echo '</select><p class="description">LMS actif(s) détecté(s) : ' . esc_html( $active ? implode( ', ', array_map( static function ( $a ) { return $a->label(); }, $active ) ) : 'aucun' ) . '. Chaque session garde son LMS.</p></td></tr>';
		self::text_row( 'Champ de date de début des groupes', 'group_start_meta', $o['group_start_meta'], 'Facultatif. Pour reprendre les dates des groupes LearnDash lors de l\'import (par exemple le champ ACF « debut »).' );
		self::text_row( 'Champ de date de fin des groupes', 'group_end_meta', $o['group_end_meta'], 'Facultatif (par exemple « fin »).' );
		echo '</tbody></table><h2>Désinstallation</h2><table class="form-table"><tbody><tr><th>Données de l\'extension</th><td><label><input type="checkbox" name="o[delete_on_uninstall]" value="1"' . checked( ! empty( $o['delete_on_uninstall'] ), true, false ) . '> Supprimer les données de l\'extension quand elle est supprimée</label>'
			. '<p class="description">Décoché (conseillé) : le journal des corrections, les temps mesurés, les sessions et les réglages restent en base après la suppression de l\'extension. Ce sont des preuves à conserver. Les données du LMS ne sont jamais supprimées.</p></td></tr>';
		echo '</tbody></table><p><button class="button button-primary">Enregistrer</button></p></form>';
	}

	private static function text_row( string $label, string $key, string $value, string $help = '' ): void {
		echo '<tr><th><label for="assidua-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" id="assidua-' . esc_attr( $key ) . '" name="o[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" class="regular-text">'
			. ( $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
	}

	/** Adresse de l'organisme postée (o[org_address]), retours à la ligne conservés. Nonce vérifié par l'appelant. */
	public static function posted_address(): string {
		if ( ! isset( $_POST['o']['org_address'] ) || ! is_string( $_POST['o']['org_address'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié par l'appelant (check_admin_referer).
			return '';
		}
		return sanitize_textarea_field( wp_unslash( $_POST['o']['org_address'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié par l'appelant (check_admin_referer).
	}

	public static function save_general(): void {
		self::guard( 'assidua_reglages_general' );
		$in  = map_deep( wp_unslash( (array) ( $_POST['o'] ?? array() ) ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
		$out = array();
		foreach ( array( 'org_name', 'org_nda', 'signature_text', 'data_note', 'group_start_meta', 'group_end_meta' ) as $k ) {
			$out[ $k ] = sanitize_text_field( (string) ( $in[ $k ] ?? '' ) );
		}
		$out['org_address'] = self::posted_address();
		$out['logo_id']     = absint( $in['logo_id'] ?? 0 );
		foreach ( array( 'color_primary', 'color_accent', 'color_alert' ) as $k ) {
			$c = sanitize_hex_color( (string) ( $in[ $k ] ?? '' ) );
			if ( $c ) {
				$out[ $k ] = $c;
			}
		}
		$lms        = sanitize_key( (string) ( $in['lms'] ?? 'auto' ) );
		$out['lms'] = 'auto' === $lms || Registry::get( $lms ) ? $lms : 'auto';
		$out['delete_on_uninstall'] = ! empty( $in['delete_on_uninstall'] );
		Options::update( $out );
		self::back( 'general', 'Réglages enregistrés.', true );
	}

	/* -------------------------------------------------------------- Chronomètre */

	private static function chrono_tab(): void {
		$o       = Options::all();
		$db      = new Db();
		$since   = (int) get_option( Store::SINCE_OPTION );
		$uncanny = ( new UncannySource( $db ) )->has_data();
		if ( Plan::pro() ) {
			echo '<p>Le chronomètre de l\'extension mesure le temps actif des stagiaires sur les pages de formation : il ne compte que si l\'onglet est visible et s\'il y a eu une activité (souris, clavier, défilement, toucher, lecture d\'une vidéo) depuis moins que le délai d\'inactivité. Il enregistre aussi les jours actifs et les connexions (indicateur 19).</p>';
		} else {
			echo '<p>Les relevés utilisent le temps déjà mesuré sur ce site, par exemple par le chronomètre d\'Uncanny Toolkit.</p>';
			echo wp_kses_post( Plan::notice( 'Chronomètre de temps actif intégré, jours actifs et connexions' ) );
		}
		echo '<p>' . ( $since ? 'Mis en service le ' . esc_html( wp_date( 'd/m/Y', $since ) ) . '. ' : '' ) . ( $uncanny ? 'Un historique du chronomètre Uncanny Toolkit existe sur ce site.' : 'Aucun historique Uncanny Toolkit sur ce site.' ) . ' Source retenue actuellement : <strong>' . esc_html( Sources::LABELS[ ( new Sources( $db ) )->mode() ] ) . '</strong>.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_reglages_chrono' );
		echo '<input type="hidden" name="action" value="assidua_reglages_chrono"><table class="form-table"><tbody>';
		do_action( 'assidua_settings_chrono_fields', $o );
		echo '<tr><th>Temps affiché dans les relevés</th><td>';
		foreach ( Sources::LABELS as $k => $v ) {
			echo '<label style="display:block"><input type="radio" name="o[timer_source]" value="' . esc_attr( $k ) . '"' . checked( $o['timer_source'], $k, false ) . '> ' . esc_html( $v ) . '</label>';
		}
		echo '</td></tr></tbody></table><p><button class="button button-primary">Enregistrer</button></p></form>';
	}

	public static function save_chrono(): void {
		self::guard( 'assidua_reglages_chrono' );
		$in  = map_deep( wp_unslash( (array) ( $_POST['o'] ?? array() ) ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
		$src = sanitize_key( (string) ( $in['timer_source'] ?? 'auto' ) );
		Options::update( array( 'timer_source' => isset( Sources::LABELS[ $src ] ) ? $src : 'auto' ) );
		do_action( 'assidua_settings_chrono_save', $in );
		self::back( 'chrono', 'Réglages du chronomètre enregistrés.', true );
	}

	/* -------------------------------------------------------------------- Quiz */

	private static function quiz_tab(): void {
		$db       = new Db();
		$lms      = Registry::current( $db, isset( $_GET['lms'] ) ? sanitize_key( $_GET['lms'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$courses  = $lms->courses();
		$sel      = isset( $_GET['formation'] ) ? absint( $_GET['formation'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$keywords = (array) Options::get( 'quiz_keywords' );

		echo '<p>Le type de chaque quiz décide de la colonne où son résultat apparaît dans les relevés. Par défaut, il est déduit du titre du quiz (et de l\'étape qui le contient) grâce aux mots-clés ci-dessous. Un réglage quiz par quiz reste possible, plus bas.</p>';
		echo '<h2>Mots-clés</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_reglages_motscles' );
		echo '<input type="hidden" name="action" value="assidua_reglages_motscles"><table class="form-table"><tbody>';
		foreach ( array( QuizTyping::IGNORED, QuizTyping::SATISFACTION, QuizTyping::PRE_TEST, QuizTyping::POST_TEST ) as $type ) {
			echo '<tr><th><label for="assidua-kw-' . esc_attr( $type ) . '">' . esc_html( QuizTyping::LABELS[ $type ] ) . '</label></th><td><input type="text" id="assidua-kw-' . esc_attr( $type ) . '" name="kw[' . esc_attr( $type ) . ']" value="' . esc_attr( (string) ( $keywords[ $type ] ?? '' ) ) . '" class="large-text"></td></tr>';
		}
		echo '<tr><th>' . esc_html( QuizTyping::LABELS[ QuizTyping::MODULE_QUIZ ] ) . '</th><td>Tous les autres quiz.</td></tr>';
		echo '</tbody></table><p class="description">Mots séparés par des virgules, sans souci des accents ni des majuscules. « initial » trouve aussi « initiale » ; « satisf* » trouve tout mot qui commence par « satisf » ; « pre-test » trouve aussi « pretest » et « pre test ». Ordre d\'examen : à ignorer, satisfaction, pré-test, post-test.</p>';
		echo '<p><button class="button button-primary">Enregistrer les mots-clés</button> <button class="button" name="defaut" value="1">Revenir aux mots-clés par défaut</button></p></form>';

		echo '<h2>Quiz par quiz</h2><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="onglet" value="quiz">';
		if ( count( Registry::active() ) > 1 ) {
			echo '<label><strong>LMS</strong> <select name="lms">';
			foreach ( Registry::active() as $id => $a ) {
				echo '<option value="' . esc_attr( $id ) . '"' . selected( $lms->id(), $id, false ) . '>' . esc_html( $a->label() ) . '</option>';
			}
			echo '</select></label> ';
		}
		echo '<label><strong>Formation</strong> <select name="formation"><option value="">Choisir une formation</option>';
		foreach ( $courses as $id => $title ) {
			echo '<option value="' . (int) $id . '"' . selected( $sel, $id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></label> <button class="button">Afficher</button></form>';
		if ( ! $sel ) {
			return;
		}
		$cs      = new CourseStructure( $db, $lms );
		$quizzes = array_values( array_filter( $cs->steps( $sel ), static function ( $s ) { return 'quiz' === $s['type']; } ) );
		if ( ! $quizzes ) {
			echo '<p>Aucun quiz dans le parcours de cette formation.</p>';
			return;
		}
		$sources = array( 'manuel' => 'réglage manuel', 'regle' => 'mots-clés' );
		$auto    = $cs->auto_types( $sel );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_reglages_quiz' );
		echo '<input type="hidden" name="action" value="assidua_reglages_quiz"><input type="hidden" name="formation" value="' . (int) $sel . '"><input type="hidden" name="lms" value="' . esc_attr( $lms->id() ) . '">';
		echo '<table class="widefat striped"><thead><tr><th>Ordre</th><th>Quiz</th><th>Type retenu</th><th>D\'où vient ce type</th><th>Changer</th></tr></thead><tbody>';
		foreach ( $quizzes as $i => $q ) {
			$a = $auto[ $q['id'] ] ?? QuizTyping::MODULE_QUIZ;
			echo '<tr><td>' . (int) ( $i + 1 ) . '</td><td>' . esc_html( $q['title'] ) . '</td><td>' . esc_html( QuizTyping::LABELS[ $q['quiz_type'] ] ?? $q['quiz_type'] ) . '</td><td>' . esc_html( $sources[ $q['quiz_type_source'] ] ?? '' ) . '</td><td>';
			echo '<select name="type[' . (int) $q['id'] . ']"><option value="">Par défaut (' . esc_html( QuizTyping::LABELS[ $a ] ?? $a ) . ')</option>';
			foreach ( QuizTyping::LABELS as $k => $v ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( 'manuel' === $q['quiz_type_source'] ? $q['quiz_type'] : '', $k, false ) . '>' . esc_html( $v ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">Enregistrer</button></p></form>';
	}

	public static function save_keywords(): void {
		self::guard( 'assidua_reglages_motscles' );
		if ( ! empty( $_POST['defaut'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
			Options::update( array( 'quiz_keywords' => QuizTyping::DEFAULT_KEYWORDS ) );
			self::back( 'quiz', 'Mots-clés par défaut rétablis.', true );
		}
		$in  = map_deep( wp_unslash( (array) ( $_POST['kw'] ?? array() ) ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
		$out = array();
		foreach ( array_keys( QuizTyping::DEFAULT_KEYWORDS ) as $type ) {
			$out[ $type ] = implode( ', ', array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $in[ $type ] ?? '' ) ) ) ), 'strlen' ) );
		}
		Options::update( array( 'quiz_keywords' => $out ) );
		self::back( 'quiz', 'Mots-clés enregistrés.', true );
	}

	public static function save_quiz(): void {
		self::guard( 'assidua_reglages_quiz' );
		$course = absint( $_POST['formation'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
		$db     = new Db();
		$lms    = Registry::current( $db, sanitize_key( (string) ( $_POST['lms'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
		$steps  = ( new CourseStructure( $db, $lms ) )->steps( $course );
		$by_id  = array();
		foreach ( $steps as $s ) {
			if ( 'quiz' === $s['type'] ) {
				$by_id[ $s['id'] ] = $s;
			}
		}
		$n = 0;
		foreach ( map_deep( wp_unslash( (array) ( $_POST['type'] ?? array() ) ), 'sanitize_key' ) as $qid => $type ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce vérifié en amont (check_admin_referer).
			$qid  = absint( $qid );
			$type = sanitize_key( $type );
			if ( ! isset( $by_id[ $qid ] ) || ( '' !== $type && ! isset( QuizTyping::LABELS[ $type ] ) ) ) {
				continue; // quiz hors de cette formation ou valeur invalide
			}
			$current = 'manuel' === $by_id[ $qid ]['quiz_type_source'] ? $by_id[ $qid ]['quiz_type'] : '';
			if ( $current === $type ) {
				continue;
			}
			if ( '' === $type ) {
				delete_post_meta( $qid, CourseStructure::QUIZ_TYPE_META );
			} else {
				update_post_meta( $qid, CourseStructure::QUIZ_TYPE_META, $type );
			}
			$n++;
		}
		self::back( 'quiz', $n ? $n . ' quiz mis à jour.' : 'Aucun changement.', true, array( 'formation' => $course, 'lms' => $lms->id() ) );
	}
}
