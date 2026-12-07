<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suppression de l'extension (appelée par Freemius, crochet « after_uninstall »).
 *
 * Par défaut rien n'est effacé : le journal des corrections, les temps mesurés et les sessions sont des preuves
 * à conserver. Les données ne sont supprimées que si l'option « Supprimer les données de l'extension quand elle
 * est supprimée » a été cochée dans les réglages. Les données du LMS ne sont jamais touchées.
 */
class Uninstall {

	public static function run(): void {
		wp_clear_scheduled_hook( 'assidua_relance_auto' );

		$settings = get_option( 'assidua_settings', array() );
		if ( empty( $settings['delete_on_uninstall'] ) ) {
			return;
		}

		global $wpdb;

		// Sessions de l'extension (type de contenu propre) et leurs métadonnées.
		if ( ! post_type_exists( 'assidua_session' ) ) {
			register_post_type( 'assidua_session', array( 'public' => false ) );
		}
		$sessions = get_posts(
			array(
				'post_type'   => 'assidua_session',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $sessions as $id ) {
			wp_delete_post( $id, true );
		}

		// Type de quiz réglé à la main (métadonnée posée sur les quiz du LMS) et dernier signal du chronomètre.
		delete_post_meta_by_key( '_assidua_quiz_type' );
		delete_metadata( 'user', 0, '_assidua_last_beat', '', true );

		// Tables propres à l'extension.
		foreach ( array( 'assidua_corrections', 'assidua_time', 'assidua_events' ) as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . $table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tables internes, nom fixe.
		}

		// Réglages.
		foreach ( array( 'assidua_settings', 'assidua_db_version', 'assidua_timer_db_version', 'assidua_timer_since', 'assidua_relance_auto', 'assidua_setup_done' ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'assidua_activation_redirect' );

		// Droit et rôle.
		remove_role( 'assidua_responsable_pedagogique' );
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( 'assidua_manage' );
		}
	}
}
