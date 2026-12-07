<?php
namespace Assidua;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formule de l'extension : gratuite (wordpress.org) ou Pro.
 *
 * La version gratuite ne contient ni le code Pro ni aucune vérification de licence : dossiers « pro » et « lib »
 * retirés à la construction. Quand le code Pro est présent, pro/license.php décide (filtre « assidua_pro_active »)
 * et fournit les liens d'activation de la licence.
 */
class Plan {

	const UPGRADE_URL = 'https://www.getassidua.com/tarifs/';

	/** Le code Pro est-il présent dans cette copie de l'extension ? */
	public static function has_pro_code(): bool {
		return is_file( ASSIDUA_DIR . '/pro/bootstrap.php' );
	}

	/** Les fonctions Pro sont-elles actives ? Toujours faux sans le code Pro. */
	public static function pro(): bool {
		return self::has_pro_code() && (bool) apply_filters( 'assidua_pro_active', false );
	}

	/** Adresse de la page des formules. */
	public static function upgrade_url(): string {
		return self::UPGRADE_URL;
	}

	/** Mention discrète de ce que propose Assidua Pro, extension distincte. */
	public static function notice( string $what ): string {
		$html = '<p class="assidua-pro-info">' . esc_html( $what ) . ' : <a href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">Assidua Pro</a>.</p>';
		return (string) apply_filters( 'assidua_pro_notice', $html, $what );
	}
}
