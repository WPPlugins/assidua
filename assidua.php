<?php

/**
 * Plugin Name: Assidua
 * Description: Les preuves de réalisation de vos formations à distance. Relevés d'assiduité, de résultats et de relances par session, à partir des données réelles de votre LMS (LearnDash, Tutor LMS, LearnPress). Aide à produire les preuves attendues par le référentiel Qualiopi.
 * Version: 1.0.3
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Text Domain: assidua
 * License: GPL-2.0-or-later
 *
 *
 * Version gratuite : lecture seule des données du LMS.
 * Assidua Pro : validation manuelle d'étape (motif obligatoire, tracée au journal) ; corrections de temps ajoutées
 * au journal (table dédiée), le temps mesuré n'est jamais réécrit.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
define( 'ASSIDUA_VERSION', '1.0.3' );
define( 'ASSIDUA_DIR', __DIR__ );
define( 'ASSIDUA_FILE', __FILE__ );
require_once ASSIDUA_DIR . '/src/autoload.php';
// Licences, mises à jour Pro et page des formules : SDK Freemius (vendor/freemius).
if ( !function_exists( 'assidua_fs' ) ) {
    /**
     * Accès au SDK Freemius.
     *
     * @return Freemius
     */
    function assidua_fs() {
        global $assidua_fs;
        if ( !isset( $assidua_fs ) ) {
            require_once ASSIDUA_DIR . '/vendor/freemius/start.php';
            $assidua_fs = fs_dynamic_init( array(
                'id'               => '46998',
                'slug'             => 'assidua',
                'premium_slug'     => 'assidua-pro',
                'type'             => 'plugin',
                'public_key'       => 'pk_e1b557aede150196bd96840d3be75',
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'       => 'assidua',
                    'first-path' => 'admin.php?page=assidua-assistant',
                    'support'    => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $assidua_fs;
    }

    assidua_fs();
    // Icône d'Assidua sur les écrans Freemius (accueil, activation de licence, formules).
    assidua_fs()->add_filter( 'plugin_icon', static function () {
        return ASSIDUA_DIR . '/assets/assidua-icone.png';
    } );
    // Suppression de l'extension : nettoyage après le signalement à Freemius (remplace uninstall.php).
    assidua_fs()->add_action( 'after_uninstall', array('Assidua\\Uninstall', 'run') );
    do_action( 'assidua_fs_loaded' );
}
register_activation_hook( __FILE__, static function () {
    Assidua\Corrections::install();
    Assidua\Timer\Store::install();
    Assidua\Admin\Setup::on_activate();
} );
// Sessions de formation (type de contenu propre à l'extension).
Assidua\Admin\Sessions::register();
// Version Pro : licence, chronomètre intégré, traçage des actions faites dans le LMS, relances automatiques,
// exports, actions tracées sur l'écran des relevés. Absente de la version gratuite (dossier « pro » retiré).
if ( Assidua\Plan::has_pro_code() ) {
    require_once ASSIDUA_DIR . '/pro/license.php';
}
if ( Assidua\Plan::pro() ) {
    require_once ASSIDUA_DIR . '/pro/bootstrap.php';
} else {
    // Retour à la version gratuite (licence échue, paquet gratuit installé) : plus de relance planifiée.
    add_action( 'init', static function () {
        if ( wp_next_scheduled( 'assidua_relance_auto' ) ) {
            wp_clear_scheduled_hook( 'assidua_relance_auto' );
        }
    } );
}
// Désactivation : plus aucune tâche planifiée de l'extension.
register_deactivation_hook( __FILE__, static function () {
    wp_clear_scheduled_hook( 'assidua_relance_auto' );
} );
if ( is_admin() ) {
    Assidua\Admin\Page::register();
    Assidua\Admin\Settings::register();
    Assidua\Admin\Setup::register();
    add_action( 'admin_init', 'assidua_privacy_policy_content' );
}
/** Texte proposé pour la politique de confidentialité du site (Réglages > Confidentialité). */
function assidua_privacy_policy_content() : void {
    if ( !function_exists( 'wp_add_privacy_policy_content' ) ) {
        return;
    }
    if ( !Assidua\Plan::pro() ) {
        wp_add_privacy_policy_content( 'Assidua', '<p>Pour établir les relevés de vos formations, ce site utilise les données de progression déjà enregistrées par la plateforme de formation (étapes validées, résultats des quiz, temps passé lorsqu\'il est mesuré). Ces données restent sur ce site, ne sont transmises à aucun service extérieur et servent uniquement au suivi pédagogique et aux preuves de réalisation des formations.</p>' );
        return;
    }
    wp_add_privacy_policy_content( 'Assidua', '<p>Pour établir les relevés d\'assiduité de vos formations, ce site enregistre, pour chaque stagiaire connecté : le temps actif passé sur chaque page de formation (le décompte s\'arrête après une période sans activité), les jours de connexion et la date de la dernière activité. Ces données restent sur ce site, ne sont transmises à aucun service extérieur et servent uniquement au suivi pédagogique et aux preuves de réalisation des formations. Elles sont conservées le temps nécessaire à ces preuves.</p>' );
}
