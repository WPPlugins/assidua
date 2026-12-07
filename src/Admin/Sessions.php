<?php
namespace Assidua\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Assidua\Corrections;
use Assidua\Db;
use Assidua\SessionRepository;
use Assidua\Lms\Registry;

/**
 * Sessions de formation : type de contenu « assidua_session », fiche de saisie et import des groupes LearnDash.
 */
class Sessions {

	const IMPORT_SLUG = 'assidua-import';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'post_type' ) );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes_' . SessionRepository::POST_TYPE, array( __CLASS__, 'boxes' ) );
			add_action( 'save_post_' . SessionRepository::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
			add_filter( 'manage_' . SessionRepository::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
			add_action( 'manage_' . SessionRepository::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
			add_action( 'admin_post_assidua_import_groupes', array( __CLASS__, 'handle_import' ) );
		}
	}

	public static function post_type(): void {
		$cap = Corrections::CAP;
		register_post_type(
			SessionRepository::POST_TYPE,
			array(
				'labels'          => array(
					'name'               => 'Sessions',
					'singular_name'      => 'Session',
					'add_new'            => 'Ajouter une session',
					'add_new_item'       => 'Ajouter une session',
					'edit_item'          => 'Modifier la session',
					'new_item'           => 'Nouvelle session',
					'search_items'       => 'Rechercher une session',
					'not_found'          => 'Aucune session.',
					'not_found_in_trash' => 'Aucune session dans la corbeille.',
					'all_items'          => 'Sessions',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => Page::SLUG,
				'supports'        => array( 'title' ),
				'map_meta_cap'    => false,
				'capabilities'    => array(
					'edit_post'          => $cap,
					'read_post'          => $cap,
					'delete_post'        => $cap,
					'edit_posts'         => $cap,
					'edit_others_posts'  => $cap,
					'publish_posts'      => $cap,
					'read_private_posts' => $cap,
					'delete_posts'       => $cap,
					'create_posts'       => $cap,
				),
			)
		);
	}

	public static function menu(): void {
		$groups = false;
		foreach ( Registry::active() as $a ) {
			$groups = $groups || (bool) $a->native_groups();
		}
		if ( $groups ) {
			add_submenu_page( Page::SLUG, 'Importer des groupes', 'Importer des groupes', Page::capability(), self::IMPORT_SLUG, array( __CLASS__, 'import_page' ) );
		}
	}

	/* ------------------------------------------------------------ Fiche session */

	public static function boxes(): void {
		add_meta_box( 'assidua-session', 'Session de formation', array( __CLASS__, 'box' ), SessionRepository::POST_TYPE, 'normal', 'high' );
	}

	public static function box( \WP_Post $post ): void {
		$db   = new Db();
		$repo = new SessionRepository( $db );
		$s    = $repo->get( $post->ID ) ?? array( 'debut' => null, 'fin' => null, 'type' => SessionRepository::TYPE_ELEARN, 'lms' => '', 'group' => 0, 'hours' => null, 'courses' => array(), 'users' => array() );
		$lms  = Registry::current( $db, (string) $s['lms'] );
		wp_nonce_field( 'assidua_session_' . $post->ID, 'assidua_session_nonce' );
		echo '<table class="form-table assidua"><tbody>';

		$active = Registry::active();
		echo '<tr><th><label for="assidua-lms">LMS</label></th><td><select id="assidua-lms" name="assidua[lms]">';
		foreach ( $active ? $active : Registry::all() as $id => $a ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $lms->id(), $id, false ) . '>' . esc_html( $a->label() ) . '</option>';
		}
		echo '</select>';
		if ( count( $active ) > 1 ) {
			echo '<p class="description">Les formations du LMS choisi s\'affichent ci-dessous ; enregistrez pour voir leurs stagiaires.</p>';
		}
		echo '</td></tr>';

		if ( $s['group'] ) {
			echo '<tr><th>Groupe d\'origine</th><td>' . esc_html( get_the_title( $s['group'] ) ) . ' <button class="button" name="assidua_resync" value="1">Resynchroniser formations et stagiaires depuis le groupe</button></td></tr>';
		}

		echo '<tr><th>Dates</th><td><label>Du <input type="date" name="assidua[debut]" value="' . esc_attr( (string) $s['debut'] ) . '"></label> <label>au <input type="date" name="assidua[fin]" value="' . esc_attr( (string) $s['fin'] ) . '"></label></td></tr>';

		echo '<tr><th>Modalité</th><td>';
		foreach ( SessionRepository::TYPE_LABELS as $k => $v ) {
			echo '<label style="display:block"><input type="radio" name="assidua[type]" value="' . esc_attr( $k ) . '"' . checked( $s['type'], $k, false ) . '> ' . esc_html( $v ) . '</label>';
		}
		echo '<p class="description">Une session « Présentiel, LMS en support » n\'a ni liste de stagiaires à relancer ni relances automatiques.</p></td></tr>';

		echo '<tr><th><label for="assidua-hours">Durée prévue</label></th><td><input type="number" id="assidua-hours" name="assidua[hours]" min="0" step="0.5" value="' . esc_attr( null === $s['hours'] ? '' : (string) $s['hours'] ) . '" class="small-text"> heures <span class="description">(facultatif ; sert à comparer heures prévues et heures réalisées)</span></td></tr>';

		// Formations de chaque LMS actif ; seules celles du LMS choisi sont affichées (et enregistrées).
		$lists = $active ? $active : array( $lms->id() => $lms );
		echo '<tr><th>Formations</th><td>';
		foreach ( $lists as $lid => $a ) {
			$courses = $a->courses();
			echo '<div class="assidua-formations" data-lms="' . esc_attr( $lid ) . '"' . ( $lid === $lms->id() ? '' : ' style="display:none"' ) . '>';
			if ( ! $courses ) {
				echo '<p>Aucune formation publiée dans ' . esc_html( $a->label() ) . '.</p>';
			}
			foreach ( $courses as $id => $title ) {
				$on = $lid === $lms->id() && in_array( (int) $id, $s['courses'], true );
				echo '<label class="assidua-check"><input type="checkbox" name="assidua[courses][]" value="' . (int) $id . '"' . checked( $on, true, false ) . '> ' . esc_html( $title ) . '</label>';
			}
			echo '</div>';
		}
		echo '</td></tr>';

		echo '<tr><th>Stagiaires</th><td>';
		$candidates = $s['users'];
		foreach ( $s['courses'] as $c ) {
			$candidates = array_merge( $candidates, $lms->enrolled_users( $c ) );
		}
		$candidates = array_values( array_unique( array_map( 'intval', $candidates ) ) );
		if ( ! $candidates ) {
			echo '<p>Choisissez les formations puis enregistrez : les stagiaires inscrits apparaîtront ici.</p>';
		} else {
			$users = get_users( array( 'include' => $candidates, 'orderby' => 'display_name', 'fields' => array( 'ID', 'display_name', 'user_email' ) ) );
			echo '<p><input type="search" id="assidua-filtre" placeholder="Filtrer par nom ou e-mail" class="regular-text"> <button type="button" class="button" id="assidua-tous">Tout cocher</button> <button type="button" class="button" id="assidua-aucun">Tout décocher</button> <span id="assidua-compte"></span></p><div id="assidua-stagiaires" style="max-height:320px;overflow:auto;border:1px solid #dcdcde;padding:8px;background:#fff">';
			foreach ( $users as $u ) {
				echo '<label class="assidua-check" data-q="' . esc_attr( strtolower( $u->display_name . ' ' . $u->user_email ) ) . '"><input type="checkbox" name="assidua[users][]" value="' . (int) $u->ID . '"' . checked( in_array( (int) $u->ID, $s['users'], true ), true, false ) . '> ' . esc_html( $u->display_name ) . ' <span class="description">' . esc_html( $u->user_email ) . '</span></label>';
			}
			echo '</div><p class="description">Stagiaires inscrits aux formations choisies. Cochez ceux de cette session.</p>';
		}
		echo '</td></tr></tbody></table>';
		if ( $s['courses'] ) {
			echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( array( 'page' => Page::SLUG, 'session' => $post->ID ), admin_url( 'admin.php' ) ) ) . '">Voir les relevés de la session</a></p>';
		}
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['assidua_session_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['assidua_session_nonce'] ) ), 'assidua_session_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( Corrections::CAP ) ) {
			return;
		}
		$in   = map_deep( wp_unslash( (array) ( $_POST['assidua'] ?? array() ) ), 'sanitize_text_field' );
		$db   = new Db();
		$repo = new SessionRepository( $db );
		$lms  = Registry::get( sanitize_key( (string) ( $in['lms'] ?? '' ) ) ) ?? Registry::current( $db );
		$old  = $repo->get( $post_id );
		$type = sanitize_key( (string) ( $in['type'] ?? '' ) );
		$data = array(
			'lms'   => $lms->id(),
			'debut' => sanitize_text_field( (string) ( $in['debut'] ?? '' ) ),
			'fin'   => sanitize_text_field( (string) ( $in['fin'] ?? '' ) ),
			'type'  => isset( SessionRepository::TYPE_LABELS[ $type ] ) ? $type : SessionRepository::TYPE_ELEARN,
			'hours' => '' === trim( (string) ( $in['hours'] ?? '' ) ) ? null : max( 0, (float) str_replace( ',', '.', (string) $in['hours'] ) ),
		);
		$known           = array_map( 'intval', array_keys( $lms->courses() ) );
		$data['courses'] = array_values( array_intersect( array_map( 'absint', (array) ( $in['courses'] ?? array() ) ), $known ) );
		// Changement de LMS : les stagiaires de l'ancien LMS ne sont pas repris.
		if ( ! $old || $old['lms'] === $lms->id() || '' === $old['lms'] ) {
			$data['users'] = array_map( 'absint', (array) ( $in['users'] ?? array() ) );
		} else {
			$data['users'] = array();
		}
		remove_action( 'save_post_' . SessionRepository::POST_TYPE, array( __CLASS__, 'save' ), 10 );
		$repo->save( $post_id, $data );
		if ( ! empty( $_POST['assidua_resync'] ) && $old && $old['group'] ) {
			$repo->import_group( $lms, $old['group'] );
		}
		add_action( 'save_post_' . SessionRepository::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
	}

	/* ------------------------------------------------------------ Liste */

	public static function columns( array $cols ): array {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['assidua_dates']    = 'Dates';
				$out['assidua_type']     = 'Modalité';
				$out['assidua_courses']  = 'Formations';
				$out['assidua_learners'] = 'Stagiaires';
			}
		}
		unset( $out['date'] );
		return $out;
	}

	public static function column( string $col, int $post_id ): void {
		static $cache = array();
		if ( ! isset( $cache[ $post_id ] ) ) {
			$cache[ $post_id ] = ( new SessionRepository( new Db() ) )->get( $post_id );
		}
		$s = $cache[ $post_id ];
		if ( ! $s ) {
			return;
		}
		switch ( $col ) {
			case 'assidua_dates':
				echo esc_html( Page::d( $s['debut'] ) . ' au ' . Page::d( $s['fin'] ) );
				break;
			case 'assidua_type':
				echo esc_html( SessionRepository::TYPE_LABELS[ $s['type'] ] ?? '' );
				break;
			case 'assidua_courses':
				echo esc_html( implode( ', ', array_map( 'get_the_title', $s['courses'] ) ) );
				break;
			case 'assidua_learners':
				echo (int) count( $s['users'] ) . ' · <a href="' . esc_url( add_query_arg( array( 'page' => Page::SLUG, 'session' => $post_id ), admin_url( 'admin.php' ) ) ) . '">relevés</a>';
				break;
		}
	}

	/* ------------------------------------------------------------ Import des groupes */

	public static function import_page(): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		$db   = new Db();
		$repo = new SessionRepository( $db );
		echo '<div class="wrap assidua"><h1>Importer des groupes</h1>';
		if ( isset( $_GET['assidua_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['assidua_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		echo '<p>Chaque groupe choisi devient une session (formations et stagiaires du groupe). Un groupe déjà importé est resynchronisé : ses formations et ses stagiaires sont mis à jour, les dates et la modalité saisies sur la session sont gardées.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assidua_import_groupes' );
		echo '<input type="hidden" name="action" value="assidua_import_groupes">';
		foreach ( Registry::active() as $lms ) {
			$groups = $lms->native_groups();
			if ( ! $groups ) {
				continue;
			}
			echo '<h2>' . esc_html( $lms->label() ) . '</h2><table class="widefat striped"><thead><tr><th style="width:2em"></th><th>Groupe</th><th>Formations</th><th>Membres</th><th>Session</th></tr></thead><tbody>';
			foreach ( $groups as $g ) {
				$sid = $repo->by_group( $lms->id(), (int) $g['id'] );
				echo '<tr><td><input type="checkbox" name="g[' . esc_attr( $lms->id() ) . '][]" value="' . (int) $g['id'] . '"></td><td>' . esc_html( $g['title'] ) . '</td><td>' . esc_html( implode( ', ', array_map( 'get_the_title', $g['courses'] ) ) ) . '</td><td>' . (int) count( $g['users'] ) . '</td><td>'
					. ( $sid ? '<a href="' . esc_url( (string) get_edit_post_link( $sid ) ) . '">déjà importé</a>' : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p><button class="button button-primary">Créer ou resynchroniser les sessions</button></p></form></div>';
	}

	public static function handle_import(): void {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( 'assidua_import_groupes' );
		$db   = new Db();
		$repo = new SessionRepository( $db );
		$n    = 0;
		foreach ( map_deep( wp_unslash( (array) ( $_POST['g'] ?? array() ) ), 'sanitize_text_field' ) as $lms_id => $ids ) {
			$lms = Registry::get( sanitize_key( (string) $lms_id ) );
			if ( ! $lms ) {
				continue;
			}
			foreach ( (array) $ids as $gid ) {
				$n += $repo->import_group( $lms, absint( $gid ) ) ? 1 : 0;
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::IMPORT_SLUG, 'assidua_msg' => rawurlencode( $n . ' session(s) créée(s) ou resynchronisée(s).' ) ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
