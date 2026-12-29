<?php
/**
 * EKC module: auto-updates
 * Version: 1.2.0
 * Requires: common
 * Replaces: stops-core-theme-and-plugin-updates
 * Summary: Automatické aktualizace WordPressu, pluginů a šablon; vlastní plugin a šablona webu podle volby (výchozí ručně).
 */

defined( 'ABSPATH' ) || exit;

/*
 * Vlastní plugin (EKC_BASENAME) a vlastní šablony webu řídí volba own_updates:
 *   manual  – jen kliknutím v Nástěnka → Aktualizace (výchozí),
 *   delayed – automaticky, když je vydání na GitHubu aspoň EKC_OWN_UPDATE_DELAY staré,
 *   auto    – automaticky při nejbližší kontrole.
 * Těsně před instalací se vydání znovu načte z GitHubu (ekc_own_update_ready). Stažené vydání
 * (smazané, nebo označené jako pre-release) se proto nenainstaluje. Když GitHub neodpoví,
 * aktualizace počká na další kontrolu. Potřebuje modul updater 1.2.0, bez něj zůstává ručně.
 * Vlastní šablona = EKC_THEME a každá šablona, jejíž hlavička Update URI míří na stejné repo
 * jako plugin (EKC_REPO), např. nová šablona vydávaná vedle staré (ekc_is_own_theme()).
 * Na lokálním vývoji (WP_ENVIRONMENT_TYPE local) jsou automatické aktualizace vypnuté.
 */

ekc_settings_register(
	'core_updates',
	array(
		'type'    => 'select',
		'default' => 'all',
		'label'   => 'WordPress',
		'help'    => 'Automatické aktualizace jádra WordPressu.',
		'section' => 'Aktualizace',
		'options' => array(
			'all'   => 'Všechny verze automaticky',
			'minor' => 'Jen opravné verze (výchozí WordPress)',
			'off'   => 'Vypnuto',
		),
	)
);
ekc_settings_register(
	'plugin_updates',
	array(
		'type'    => 'select',
		'default' => 'all',
		'label'   => 'Pluginy a šablony',
		'help'    => 'Pluginy a šablony třetích stran. Plugin ' . EKC_NAME . ' Core a vlastní šablona webu mají vlastní volbu níže.',
		'section' => 'Aktualizace',
		'options' => array(
			'all'    => 'Všechny automaticky',
			'manual' => 'Podle nastavení u jednotlivých pluginů a šablon',
		),
	)
);

ekc_settings_register(
	'own_updates',
	array(
		'type'    => 'select',
		'default' => 'manual',
		'label'   => 'Vlastní plugin a šablona',
		'help'    => 'Plugin ' . EKC_NAME . ' Core a šablony vydávané ze stejného repozitáře. Ručně aktualizovat jde vždy a hned v Nástěnka → Aktualizace. O automatické aktualizaci pošle WordPress e-mail správci webu.',
		'section' => 'Aktualizace',
		'options' => array(
			'manual'  => 'Ručně',
			'delayed' => 'Automaticky den po vydání',
			'auto'    => 'Automaticky hned po vydání',
		),
	)
);

const EKC_OWN_UPDATE_DELAY = DAY_IN_SECONDS; // odklad pro volbu „den po vydání“

/**
 * Smí se nabízená verze vlastního pluginu nebo šablony teď automaticky nainstalovat?
 *
 * @param object $item Nabídka aktualizace (new_version, package).
 * @return bool
 */
function ekc_own_update_ready( $item ): bool {
	$mode    = ekc_opt( 'own_updates' );
	$version = (string) ( $item->new_version ?? '' );
	$package = (string) ( $item->package ?? '' );
	if ( ! in_array( $mode, array( 'delayed', 'auto' ), true ) || '' === $version || '' === EKC_REPO || ! function_exists( 'ekc_release_fresh' ) ) {
		return false;
	}
	// Balíček jen z vydání repa pluginu, nikdy např. stejnojmenná šablona z wordpress.org.
	$own = false;
	foreach ( array( 'https://github.com/' . EKC_REPO . '/releases/download/', 'https://api.github.com/repos/' . EKC_REPO . '/releases/assets/' ) as $base ) {
		$own = $own || 0 === stripos( $package, $base );
	}
	// Verze, po které web skončil fatální chybou a WordPress vrátil předchozí, se znovu nezkouší.
	if ( ! $own || get_site_option( 'ekc_own_update_failed' ) === $version ) {
		return false;
	}
	$release = ekc_release_fresh();
	if ( ( $release['version'] ?? '' ) !== $version ) {
		return false;
	}
	if ( 'auto' === $mode ) {
		return true;
	}
	$released = (int) ( $release['released'] ?? 0 );
	return $released > 0 && time() - $released >= EKC_OWN_UPDATE_DELAY;
}

/**
 * Rozhodnutí pro vlastní plugin a šablony. Administrace volá filtry s $update = null, když jen
 * zjišťuje, jestli jsou automatické aktualizace zapnuté; aktualizátor posílá vždy true/false.
 *
 * @param bool|null $update Hodnota z filtru.
 * @param object    $item   Nabídka aktualizace.
 * @return bool
 */
function ekc_own_update( $update, $item ): bool {
	return null === $update ? 'manual' !== ekc_opt( 'own_updates' ) : ekc_own_update_ready( $item );
}

/**
 * Zapamatovat verzi vlastního pluginu, kterou WordPress po fatální chybě vrátil zpět.
 * Jinak by ji zkoušel instalovat při každé kontrole (dvakrát denně).
 *
 * @param array $results Výsledky automatických aktualizací.
 */
function ekc_own_update_remember( $results ): void {
	foreach ( (array) ( $results['plugin'] ?? array() ) as $result ) {
		if ( EKC_BASENAME !== ( $result->item->plugin ?? '' ) || ! is_wp_error( $result->result ?? null ) ) {
			continue;
		}
		foreach ( $result->result->get_error_codes() as $code ) {
			if ( str_starts_with( (string) $code, 'plugin_update_fatal_error' ) ) {
				update_site_option( 'ekc_own_update_failed', (string) $result->item->new_version );
			}
		}
	}
}
add_action( 'automatic_updates_complete', 'ekc_own_update_remember' );

/**
 * Pluginy: vlastní plugin podle volby own_updates, ostatní podle plugin_updates.
 *
 * @param bool|null $update Aktualizovat?
 * @param object    $item   Plugin.
 * @return bool|null
 */
function ekc_auto_update_plugin( $update, $item ) {
	if ( isset( $item->plugin ) && EKC_BASENAME === $item->plugin ) {
		return ekc_own_update( $update, $item );
	}
	return 'all' === ekc_opt( 'plugin_updates' ) ? true : $update;
}
add_filter( 'auto_update_plugin', 'ekc_auto_update_plugin', 10, 2 );

/**
 * Je šablona vlastní šablonou webu? EKC_THEME, nebo hlavička Update URI na repo pluginu (EKC_REPO).
 *
 * @param string $stylesheet Slug (složka) šablony.
 * @return bool
 */
function ekc_is_own_theme( string $stylesheet ): bool {
	if ( '' === $stylesheet ) {
		return false;
	}
	if ( '' !== EKC_THEME && EKC_THEME === $stylesheet ) {
		return true;
	}
	if ( '' === EKC_REPO ) {
		return false;
	}
	$theme = wp_get_theme( $stylesheet );
	if ( ! $theme->exists() ) {
		return false;
	}
	$repo = trim( (string) preg_replace( '#^https?://github\.com/#i', '', (string) $theme->get( 'UpdateURI' ) ), '/' );
	return '' !== $repo && 0 === strcasecmp( $repo, EKC_REPO );
}

/**
 * Šablony: vlastní šablony webu (ekc_is_own_theme) podle volby own_updates, ostatní podle
 * plugin_updates. WordPress aktualizuje nejdřív pluginy: když se vlastní plugin nepovedl
 * (na disku je starší verze než ve vydání), šablona počká, aby se verze nerozešly.
 *
 * @param bool|null $update Aktualizovat?
 * @param object    $item   Šablona.
 * @return bool|null
 */
function ekc_auto_update_theme( $update, $item ) {
	if ( isset( $item->theme ) && is_string( $item->theme ) && ekc_is_own_theme( $item->theme ) ) {
		$allow = ekc_own_update( $update, $item );
		if ( $allow && null !== $update ) {
			$disk  = get_file_data( EKC_FILE, array( 'version' => 'Version' ) );
			$allow = version_compare( (string) $disk['version'], (string) $item->new_version, '>=' );
		}
		return $allow;
	}
	return 'all' === ekc_opt( 'plugin_updates' ) ? true : $update;
}
add_filter( 'auto_update_theme', 'ekc_auto_update_theme', 10, 2 );

/**
 * Hlavní verze WordPressu automaticky jen při volbě „všechny“.
 *
 * @param bool $allow Povolit?
 * @return bool
 */
function ekc_auto_update_core_major( $allow ) {
	return 'all' === ekc_opt( 'core_updates' ) ? true : $allow;
}
add_filter( 'allow_major_auto_core_updates', 'ekc_auto_update_core_major' );

/**
 * Opravné verze WordPressu (výchozí chování, při „všechny“ výslovně zapnuté).
 *
 * @param bool $allow Povolit?
 * @return bool
 */
function ekc_auto_update_core_minor( $allow ) {
	return 'all' === ekc_opt( 'core_updates' ) ? true : $allow;
}
add_filter( 'allow_minor_auto_core_updates', 'ekc_auto_update_core_minor' );

/**
 * Volba „vypnuto“: jádro se automaticky neaktualizuje vůbec.
 *
 * @param bool|null $update Aktualizovat?
 * @return bool|null
 */
function ekc_auto_update_core( $update ) {
	return 'off' === ekc_opt( 'core_updates' ) ? false : $update;
}
add_filter( 'auto_update_core', 'ekc_auto_update_core' );

// Lokální vývoj: žádné automatické aktualizace.
if ( 'local' === wp_get_environment_type() ) {
	add_filter( 'automatic_updater_disabled', '__return_true' );
}
