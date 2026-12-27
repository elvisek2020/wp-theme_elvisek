<?php
/**
 * EKC module: login-guard
 * Version: 1.3.1
 * Requires: common
 * Replaces: limit-login-attempts-reloaded, loginizer, advanced-nocaptcha-recaptcha, all-in-one-wp-security-and-firewall
 * Summary: Limit pokusů o přihlášení s eskalací blokace, zbývajícími pokusy a zrušením blokací.
 */

defined( 'ABSPATH' ) || exit;

/*
 * Po nastaveném počtu chybných pokusů během nastaveného okna (výchozí 15 minut) se IP adresa
 * zablokuje na nastavenou dobu, každá další blokace během 24 hodin je dvakrát delší (nejvýš 24 h).
 * Volitelně se pokusy počítají a blokují za celou síť (/24 u IPv4, /64 u IPv6) – proti útokům,
 * které střídají adresy v jednom rozsahu a z jedné adresy zkusí jen jednou dvakrát.
 * Adresy a rozsahy na whitelistu (login_whitelist) se nepočítají ani neblokují.
 * Platí pro wp-login.php i další místa, kde se ověřuje heslo přes filtr authenticate (XML-RPC),
 * pro aplikační hesla v REST (jádro je ověřuje zvlášť, viz níže) a pro chybné kódy dvoufázového
 * ověření (modul two-factor). Během blokace se pokusy nepočítají ani neprodlužují blokaci.
 * Pokus se počítá předem a pod zámkem MySQL (GET_LOCK), takže limit neobejdou ani souběžné
 * požadavky. Zapomenuté heslo má vlastní limit žádostí z IP a e-mailů na uživatele.
 *
 * Počítadla i blokace jsou v jedné option ekc_lockouts (bez autoloadu), ne v transientech:
 * s perzistentní object cache se transienty nedají vypsat ani hromadně smazat.
 * Formát: [ klíč => { f: chybné pokusy v okně, s: začátek okna, l: blokace do, n: počet blokací
 * za 24 h, w: čas poslední blokace, u: poslední zadané jméno, i: poslední IP } ]. Klíč je IP adresa,
 * při blokaci sítí rozsah (203.0.113.0/24, 2001:db8:1:2::/64).
 *
 * Chybové hlášky přepisuje jen pro chybné jméno, e-mail nebo heslo (vlastní kód ekc_failed)
 * a blokaci (ekc_locked); ostatní chyby (prázdné heslo, 2FA, jiné pluginy) nechává být.
 */

const EKC_LOGIN_WINDOW      = 15 * MINUTE_IN_SECONDS; // výchozí okno pro počítání chybných pokusů
const EKC_LOGIN_LOCKOUT_MAX = DAY_IN_SECONDS;         // nejdelší blokace
const EKC_LOCKOUTS_MAX      = 500;                    // nejvýš sledovaných IP adres

ekc_settings_register(
	'login_protection',
	array(
		'type'    => 'bool',
		'default' => true,
		'label'   => 'Omezovat pokusy',
		'help'    => 'Po opakovaných chybných pokusech z jedné IP adresy (nebo sítě, viz níže) se přihlášení dočasně zablokuje. Chybové hlášky neprozradí, jestli uživatel existuje.',
		'section' => 'Přihlášení',
		'group'   => 'Omezení pokusů',
	)
);
ekc_settings_register(
	'login_attempts',
	array(
		'type'    => 'int',
		'default' => 5,
		'label'   => 'Počet pokusů',
		'help'    => 'Kolik chybných pokusů během okna pro počítání je povoleno.',
		'section' => 'Přihlášení',
		'group'   => 'Omezení pokusů',
		'parent'  => 'login_protection',
		'min'     => 3,
		'max'     => 20,
		'unit'    => 'pokusů',
	)
);
ekc_settings_register(
	'login_window',
	array(
		'type'    => 'int',
		'default' => 15,
		'label'   => 'Okno pro počítání pokusů',
		'help'    => 'Za jak dlouhou dobu se chybné pokusy sčítají. Delší okno zachytí i pomalé útoky (pokus každých 10 minut), např. 60–240 minut.',
		'section' => 'Přihlášení',
		'group'   => 'Omezení pokusů',
		'parent'  => 'login_protection',
		'min'     => 5,
		'max'     => 1440,
		'unit'    => 'minut',
	)
);
ekc_settings_register(
	'login_lockout',
	array(
		'type'    => 'int',
		'default' => 30,
		'label'   => 'Délka blokace',
		'help'    => 'Každá další blokace během 24 hodin je dvakrát delší (nejvýš 24 h). Zrušit ji jde v Nástroje → Log přihlášení.',
		'section' => 'Přihlášení',
		'group'   => 'Omezení pokusů',
		'parent'  => 'login_protection',
		'min'     => 5,
		'max'     => 1440,
		'unit'    => 'minut',
	)
);
ekc_settings_register(
	'login_subnet',
	array(
		'type'    => 'bool',
		'default' => false,
		'label'   => 'Blokovat celou síť',
		'help'    => 'Pokusy se počítají a blokují za celý rozsah /24 (IPv4) nebo /64 (IPv6), ne za jednu adresu. Proti útokům, které střídají adresy v jedné síti. Může zablokovat i sousedy ve stejné síti (mobilní operátor, firma).',
		'section' => 'Přihlášení',
		'group'   => 'Omezení pokusů',
		'parent'  => 'login_protection',
	)
);
ekc_settings_register(
	'login_whitelist',
	array(
		'type'     => 'list',
		'default'  => array(),
		'label'    => 'Whitelist',
		'help'     => 'IP adresy nebo rozsahy (203.0.113.7, 203.0.113.0/24, 2001:db8::/48), které se nikdy automaticky nezablokují. Pokusy z nich se jen zapíšou do logu. Vaše aktuální adresa: ' . ekc_client_ip() . '.',
		'section'  => 'Přihlášení',
		'group'    => 'Omezení pokusů',
		'parent'   => 'login_protection',
		'sanitize' => 'ekc_login_whitelist_sanitize',
	)
);

/* -------------------------------------------------------------------------
 * Data blokací
 * ---------------------------------------------------------------------- */

/**
 * Okno pro počítání chybných pokusů v sekundách.
 *
 * @return int
 */
function ekc_login_window(): int {
	$minutes = (int) ekc_opt( 'login_window' );
	return $minutes > 0 ? $minutes * MINUTE_IN_SECONDS : EKC_LOGIN_WINDOW;
}

/**
 * Síť, do které IP adresa patří: /24 u IPv4, /64 u IPv6.
 *
 * @param string $ip IP adresa.
 * @return string Např. 203.0.113.0/24, při neplatné adrese ''.
 */
function ekc_ip_subnet( string $ip ): string {
	if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return (string) preg_replace( '/\.\d+$/', '.0', $ip ) . '/24';
	}
	$bin = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
	if ( false === $bin || 16 !== strlen( $bin ) ) {
		return '';
	}
	return (string) inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
}

/**
 * Klíč, pod kterým se počítají pokusy a blokace: IP adresa, nebo její síť (nastavení login_subnet).
 *
 * @param string $ip IP adresa, '' = aktuální návštěvník.
 * @return string
 */
function ekc_login_guard_key( string $ip = '' ): string {
	$ip = '' !== $ip ? $ip : ekc_client_ip();
	if ( ekc_opt( 'login_subnet' ) ) {
		$net = ekc_ip_subnet( $ip );
		if ( '' !== $net ) {
			return $net;
		}
	}
	return $ip;
}

/**
 * Je IP adresa v rozsahu? Rozsah je adresa, nebo adresa/prefix (IPv4 i IPv6).
 *
 * @param string $ip    IP adresa.
 * @param string $range Rozsah.
 * @return bool
 */
function ekc_ip_in_range( string $ip, string $range ): bool {
	$parts = explode( '/', trim( $range ), 2 );
	$ip_b  = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
	$net_b = filter_var( $parts[0], FILTER_VALIDATE_IP ) ? inet_pton( $parts[0] ) : false;
	if ( false === $ip_b || false === $net_b || strlen( $ip_b ) !== strlen( $net_b ) ) {
		return false;
	}
	$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $ip_b ) * 8;
	if ( $bits < 0 || $bits > strlen( $ip_b ) * 8 || ( isset( $parts[1] ) && ! ctype_digit( $parts[1] ) ) ) {
		return false;
	}
	$bytes = intdiv( $bits, 8 );
	if ( substr( $ip_b, 0, $bytes ) !== substr( $net_b, 0, $bytes ) ) {
		return false;
	}
	$rest = $bits % 8;
	if ( ! $rest ) {
		return true;
	}
	$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
	return ( ord( $ip_b[ $bytes ] ) & $mask ) === ( ord( $net_b[ $bytes ] ) & $mask );
}

/**
 * Očištění whitelistu: jen platné adresy a rozsahy, bez duplicit.
 *
 * @param mixed $value Hodnota z formuláře.
 * @return string[]
 */
function ekc_login_whitelist_sanitize( $value ): array {
	$items = is_array( $value ) ? $value : preg_split( '/[\s,;]+/', (string) $value );
	$clean = array();
	foreach ( (array) $items as $item ) {
		$item = strtolower( trim( sanitize_text_field( (string) $item ) ) );
		$addr = explode( '/', $item, 2 )[0];
		if ( '' !== $item && filter_var( $addr, FILTER_VALIDATE_IP ) && ekc_ip_in_range( $addr, $item ) ) {
			$clean[] = $item;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * Je IP adresa na whitelistu (nikdy se automaticky nezablokuje)?
 *
 * @param string $ip IP adresa, '' = aktuální návštěvník.
 * @return bool
 */
function ekc_login_whitelisted( string $ip = '' ): bool {
	$ip = '' !== $ip ? $ip : ekc_client_ip();
	foreach ( (array) ekc_opt( 'login_whitelist' ) as $range ) {
		if ( ekc_ip_in_range( $ip, (string) $range ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Platný klíč blokace (IP adresa nebo síť ve tvaru adresa/prefix)?
 *
 * @param string $key Klíč.
 * @return bool
 */
function ekc_login_guard_valid_key( string $key ): bool {
	if ( filter_var( $key, FILTER_VALIDATE_IP ) ) {
		return true;
	}
	return (bool) preg_match( '#^([0-9a-f:.]+)/(24|64)$#i', $key, $m ) && filter_var( $m[1], FILTER_VALIDATE_IP );
}

/**
 * Sledované IP adresy (bez prošlých záznamů).
 *
 * @return array<string,array>
 */
function ekc_lockouts(): array {
	$data = get_option( 'ekc_lockouts', array() );
	$data   = is_array( $data ) ? $data : array();
	$now    = time();
	$window = max( ekc_login_window(), EKC_LOGIN_WINDOW );
	foreach ( $data as $ip => $row ) {
		if ( ! is_array( $row ) ) {
			unset( $data[ $ip ] );
			continue;
		}
		$fails_alive = (int) ( $row['s'] ?? 0 ) + $window > $now && (int) ( $row['f'] ?? 0 ) > 0;
		$lock_alive  = (int) ( $row['l'] ?? 0 ) > $now;
		$count_alive = (int) ( $row['w'] ?? 0 ) + DAY_IN_SECONDS > $now;
		if ( ! $fails_alive && ! $lock_alive && ! $count_alive ) {
			unset( $data[ $ip ] );
		}
	}
	return $data;
}

/**
 * Název zámku. GET_LOCK platí pro celý databázový server (na sdíleném hostingu i pro cizí
 * databáze), proto je název jedinečný pro web a bez znalosti solí se nedá uhodnout.
 *
 * @return string Nejvýš 64 znaků (limit MySQL).
 */
function ekc_lockouts_lock_name(): string {
	global $wpdb;
	return 'ekc_lockouts_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . wp_salt( 'nonce' ) );
}

/**
 * Zámek nad option ekc_lockouts (MySQL GET_LOCK), aby souběžné požadavky nepřepisovaly
 * počítadla jeden druhému. Po získání zámku zahodí option z cache požadavku, ať se čte čerstvá.
 * Bez podpory GET_LOCK nebo po vypršení čekání pokračuje bez zámku (chování jako dřív).
 *
 * @return bool Zámek získán (pak ho uvolni ekc_lockouts_release()).
 */
function ekc_lockouts_lock(): bool {
	global $wpdb;
	$got = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', ekc_lockouts_lock_name(), 3 ) );
	wp_cache_delete( 'ekc_lockouts', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return $got;
}

/**
 * Uvolní zámek z ekc_lockouts_lock().
 *
 * @param bool $got Zámek byl získán.
 */
function ekc_lockouts_release( bool $got ): void {
	global $wpdb;
	if ( $got ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', ekc_lockouts_lock_name() ) );
	}
}

/**
 * Záznam klíče s výchozími hodnotami.
 *
 * @param array  $data Data.
 * @param string $key  Klíč (IP nebo síť).
 * @return array{f:int,s:int,l:int,n:int,w:int,u:string,i:string}
 */
function ekc_lockouts_row( array $data, string $key ): array {
	return array_merge(
		array(
			'f' => 0,
			's' => 0,
			'l' => 0,
			'n' => 0,
			'w' => 0,
			'u' => '',
			'i' => '',
		),
		(array) ( $data[ $key ] ?? array() )
	);
}

/**
 * Uloží sledované IP adresy (bez autoloadu; prázdné = smazat option).
 *
 * @param array $data Data.
 */
function ekc_lockouts_save( array $data ): void {
	if ( ! $data ) {
		delete_option( 'ekc_lockouts' );
		return;
	}
	if ( count( $data ) > EKC_LOCKOUTS_MAX ) {
		// Při útoku z mnoha adres nechat ty s nejnovější aktivitou.
		uasort( $data, static fn( $a, $b ) => max( (int) ( $b['s'] ?? 0 ), (int) ( $b['w'] ?? 0 ) ) <=> max( (int) ( $a['s'] ?? 0 ), (int) ( $a['w'] ?? 0 ) ) );
		$data = array_slice( $data, 0, EKC_LOCKOUTS_MAX, true );
	}
	update_option( 'ekc_lockouts', $data, false );
}

/**
 * Do kdy je IP zablokovaná (unix čas), 0 = není. Kontroluje adresu i její síť.
 *
 * @param string $ip IP adresa.
 * @return int
 */
function ekc_login_locked_until( string $ip ): int {
	if ( ekc_login_whitelisted( $ip ) ) {
		return 0;
	}
	$data  = ekc_lockouts();
	$net   = ekc_ip_subnet( $ip );
	$until = max( (int) ( $data[ $ip ]['l'] ?? 0 ), '' !== $net ? (int) ( $data[ $net ]['l'] ?? 0 ) : 0 );
	return $until > time() ? $until : 0;
}

/**
 * Počet aktuálně zablokovaných IP adres (čte ho widget Zdraví webu).
 *
 * @return int
 */
function ekc_lockouts_active(): int {
	$now = time();
	return count( array_filter( ekc_lockouts(), static fn( $row ) => (int) ( $row['l'] ?? 0 ) > $now ) );
}

/**
 * Zruší blokaci jedné IP adresy nebo sítě, nebo všech (i s počítadly).
 *
 * @param string $ip IP adresa nebo síť (klíč), '' = všechny.
 * @return int Počet zrušených blokací.
 */
function ekc_lockouts_clear( string $ip = '' ): int {
	$lock = ekc_lockouts_lock();
	$data = ekc_lockouts();
	$now  = time();
	if ( '' === $ip ) {
		$count = count( array_filter( $data, static fn( $row ) => (int) ( $row['l'] ?? 0 ) > $now ) );
		ekc_lockouts_save( array() );
	} elseif ( isset( $data[ $ip ] ) ) {
		$count = (int) ( $data[ $ip ]['l'] ?? 0 ) > $now ? 1 : 0;
		unset( $data[ $ip ] );
		ekc_lockouts_save( $data );
	} else {
		$count = 0;
	}
	ekc_lockouts_release( $lock );
	return $count;
}

/**
 * Délka blokace v sekundách pro n-tou blokaci za 24 h.
 *
 * @param int $n Pořadí blokace (1 = první).
 * @return int
 */
function ekc_login_lockout_duration( int $n ): int {
	$base = max( 5, (int) ekc_opt( 'login_lockout' ) ) * MINUTE_IN_SECONDS;
	return (int) min( $base * ( 2 ** max( 0, $n - 1 ) ), EKC_LOGIN_LOCKOUT_MAX );
}

/**
 * Délka čitelně (min nebo h).
 *
 * @param int $seconds Sekundy.
 * @return string
 */
function ekc_login_duration_label( int $seconds ): string {
	$minutes = max( 1, (int) ceil( $seconds / MINUTE_IN_SECONDS ) );
	if ( $minutes < 120 ) {
		return $minutes . ' min';
	}
	return number_format_i18n( $minutes / 60, 0 === $minutes % 60 ? 0 : 1 ) . ' h';
}

/* -------------------------------------------------------------------------
 * Přihlášení
 * Pokus se započítá ještě před ověřením hesla, atomicky pod zámkem (ekc_lockouts_lock()).
 * Souběžné požadavky tak limit neobejdou: ověří se jich nejvýš login_attempts, další se odmítnou
 * bez ohledu na výsledek hesla. Správné heslo pokus vrátí (u účtu s 2FA pak počítá kód),
 * úspěšné přihlášení počítadlo vynuluje a chybný pokus po dosažení limitu nastaví blokaci.
 * ---------------------------------------------------------------------- */

/**
 * Stav aktuálního požadavku: pre = pokus započítaný předem a zatím nevyřízený (chybou,
 * vrácením, nebo úspěchem), rejected = poslední pokus odmítnutý bez ověření.
 *
 * @param array|null $set Nové hodnoty (sloučí se).
 * @return array{pre:bool,rejected:bool}
 */
function ekc_login_guard_request( ?array $set = null ): array {
	static $state = array(
		'pre'      => false,
		'rejected' => false,
	);
	if ( null !== $set ) {
		$state = array_merge( $state, $set );
	}
	return $state;
}

/**
 * Započítá pokus o přihlášení (heslo, kód 2FA) ještě před jeho ověřením.
 *
 * @param string $username Zadané jméno.
 * @return bool false = IP je zablokovaná nebo vyčerpala pokusy v okně, pokus se nemá ověřovat.
 */
function ekc_login_guard_attempt( string $username = '' ): bool {
	if ( ekc_login_guard_request()['pre'] ) {
		return true; // už započítaný a nevyřízený (např. opakované volání v jednom ověření)
	}
	ekc_login_guard_request( array( 'rejected' => false ) );
	if ( ! ekc_opt( 'login_protection' ) ) {
		return true;
	}
	$ip = ekc_client_ip();
	if ( ekc_login_whitelisted( $ip ) ) {
		return true;
	}
	$key  = ekc_login_guard_key( $ip );
	$lock = ekc_lockouts_lock();
	$data = ekc_lockouts();
	if ( ekc_login_locked_until( $ip ) ) {
		ekc_lockouts_release( $lock );
		ekc_login_guard_request( array( 'rejected' => true ) );
		return false;
	}
	$row = ekc_lockouts_row( $data, $key );
	$now = time();
	if ( (int) $row['s'] + ekc_login_window() <= $now ) {
		$row['f'] = 0;
		$row['s'] = $now;
	}
	$row['f'] = (int) $row['f'] + 1;
	if ( '' !== $username ) {
		$row['u'] = mb_substr( sanitize_user( $username, false ), 0, 60 );
	}
	$row['i']     = $ip;
	$data[ $key ] = $row;
	ekc_lockouts_save( $data );
	ekc_lockouts_release( $lock );

	if ( $row['f'] > (int) ekc_opt( 'login_attempts' ) ) {
		ekc_login_guard_request( array( 'rejected' => true ) );
		return false;
	}
	ekc_login_guard_request( array( 'pre' => true ) );
	return true;
}

/**
 * Vrátí pokus započítaný předem (heslo bylo správné).
 */
function ekc_login_guard_refund(): void {
	if ( ! ekc_login_guard_request()['pre'] ) {
		return;
	}
	ekc_login_guard_request( array( 'pre' => false ) );
	$key  = ekc_login_guard_key();
	$lock = ekc_lockouts_lock();
	$data = ekc_lockouts();
	if ( ! empty( $data[ $key ]['f'] ) ) {
		$data[ $key ]['f'] = (int) $data[ $key ]['f'] - 1;
		ekc_lockouts_save( ekc_lockouts_prune_row( $data, $key ) );
	}
	ekc_lockouts_release( $lock );
}

/**
 * Ověření hesla v jádru (filtr authenticate, priorita 20) pro tento pokus vypne, nebo zase zapne.
 * Odmítnutý pokus tak heslo vůbec neověřuje: nestojí výkon a doba odpovědi neprozradí, jestli
 * účet existuje (jádro počítá hash jen u existujícího).
 *
 * @param bool $on Zapnout zpět (jen to, co modul sám vypnul).
 */
function ekc_login_guard_core_check( bool $on ): void {
	static $removed = array();
	if ( $on ) {
		foreach ( $removed as $callback ) {
			add_filter( 'authenticate', $callback, 20, 3 );
		}
		$removed = array();
		return;
	}
	foreach ( array( 'wp_authenticate_username_password', 'wp_authenticate_email_password' ) as $callback ) {
		if ( remove_filter( 'authenticate', $callback, 20 ) ) {
			$removed[] = $callback;
		}
	}
}

/**
 * Filtr authenticate (priorita 1): pokus s vyplněným jménem i heslem započítat před ověřením.
 *
 * @param WP_User|WP_Error|null $user     Výsledek ověření.
 * @param string                $username Uživatelské jméno.
 * @param string                $password Heslo.
 * @return WP_User|WP_Error|null
 */
function ekc_login_guard_precount( $user, $username = '', $password = '' ) {
	if ( $user instanceof WP_User || '' === (string) $username || '' === (string) $password ) {
		ekc_login_guard_request( array( 'rejected' => false ) );
		return $user;
	}
	if ( ! ekc_login_guard_attempt( (string) $username ) ) {
		ekc_login_guard_core_check( false ); // zpět zapne ekc_login_guard_authenticate()
	}
	return $user;
}
add_filter( 'authenticate', 'ekc_login_guard_precount', 1, 3 );

/**
 * Zablokovaná IP (nebo pokus nad limit) se nepřihlásí ani správným heslem. Chybné jméno, e-mail
 * i heslo mají stejnou hlášku (neprozradí, jestli uživatel existuje), u posledních dvou pokusů
 * se zbývajícím počtem.
 *
 * @param WP_User|WP_Error|null $user     Výsledek ověření.
 * @param string                $username Uživatelské jméno.
 * @param string                $password Heslo.
 * @return WP_User|WP_Error|null
 */
function ekc_login_guard_authenticate( $user, $username, $password = '' ) {
	ekc_login_guard_core_check( true );
	if ( ! ekc_opt( 'login_protection' ) ) {
		return $user;
	}
	$state = ekc_login_guard_request();
	$key   = ekc_login_guard_key();
	$row   = ekc_lockouts_row( ekc_lockouts(), $key );
	$white = ekc_login_whitelisted();
	$until = $white ? 0 : max( (int) $row['l'], ekc_login_locked_until( ekc_client_ip() ) );

	if ( $until > time() || ( $state['rejected'] && ! $white ) ) {
		return new WP_Error(
			'ekc_locked',
			'<strong>Chyba:</strong> Příliš mnoho neúspěšných pokusů o přihlášení. Zkuste to znovu '
			. ( $until > time() ? 'za ' . esc_html( ekc_login_duration_label( $until - time() ) ) : 'později' ) . '.'
		);
	}

	if ( $user instanceof WP_User ) {
		ekc_login_guard_refund();
		return $user;
	}

	if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
		// Neexistující účet: stejně drahý výpočet jako ověření hesla, ať ho neprozradí doba odpovědi.
		if ( array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email' ) ) ) {
			wp_hash_password( (string) $password );
		}
		$in_window = (int) $row['s'] + ekc_login_window() > time() ? (int) $row['f'] : 0;
		$fails     = $state['pre'] ? $in_window : $in_window + 1;
		$left      = (int) ekc_opt( 'login_attempts' ) - $fails;
		$text      = '<strong>Chyba:</strong> Nesprávné uživatelské jméno, e-mail nebo heslo.';
		if ( $white ) {
			$left = PHP_INT_MAX; // whitelist: bez počítání a bez hlášky o zbývajících pokusech
		}
		if ( $left <= 0 ) {
			$recent = (int) $row['w'] + DAY_IN_SECONDS > time() ? (int) $row['n'] : 0;
			$text   = '<strong>Chyba:</strong> Příliš mnoho neúspěšných pokusů o přihlášení. Přihlášení je zablokované na ' . esc_html( ekc_login_duration_label( ekc_login_lockout_duration( $recent + 1 ) ) ) . '.';
		} elseif ( $left <= 2 ) {
			$text .= ' ' . ekc_plural( $left, 'Zbývá %d pokus.', 'Zbývají %d pokusy.', 'Zbývá %d pokusů.' );
		}
		return new WP_Error( 'ekc_failed', $text );
	}

	return $user;
}
add_filter( 'authenticate', 'ekc_login_guard_authenticate', 99, 3 );

/**
 * Neúspěšný pokus: započítat (pokud už není započítaný předem) a po limitu zablokovat.
 * Během blokace se nic nepočítá ani neprodlužuje.
 *
 * @param string        $username Zadané jméno.
 * @param WP_Error|null $error    Chyba (WP 5.4+).
 */
function ekc_login_guard_failed( $username, $error = null ): void {
	if ( ! ekc_opt( 'login_protection' ) ) {
		return;
	}
	if ( $error instanceof WP_Error && in_array( 'ekc_locked', $error->get_error_codes(), true ) ) {
		return;
	}
	$ip = ekc_client_ip();
	if ( ekc_login_whitelisted( $ip ) ) {
		return;
	}
	$pre = ekc_login_guard_request()['pre'];
	ekc_login_guard_request( array( 'pre' => false ) );

	$key  = ekc_login_guard_key( $ip );
	$now  = time();
	$lock = ekc_lockouts_lock();
	$data = ekc_lockouts();
	$row  = ekc_lockouts_row( $data, $key );
	if ( (int) $row['l'] > $now || ekc_login_locked_until( $ip ) ) {
		ekc_lockouts_release( $lock );
		return; // blokace běží – nepočítat ani neprodlužovat
	}
	if ( ! $pre ) {
		if ( (int) $row['s'] + ekc_login_window() <= $now ) {
			$row['f'] = 0;
			$row['s'] = $now;
		}
		$row['f'] = (int) $row['f'] + 1;
	}
	$row['u'] = mb_substr( sanitize_user( (string) $username, false ), 0, 60 );
	$row['i'] = $ip;

	$duration = 0;
	if ( $row['f'] >= (int) ekc_opt( 'login_attempts' ) ) {
		$row['n'] = (int) $row['w'] + DAY_IN_SECONDS > $now ? (int) $row['n'] + 1 : 1;
		$duration = ekc_login_lockout_duration( (int) $row['n'] );
		$row['l'] = $now + $duration;
		$row['w'] = $now;
		$row['f'] = 0;
		$row['s'] = 0;
	}
	$data[ $key ] = $row;
	ekc_lockouts_save( $data );
	ekc_lockouts_release( $lock );

	if ( $duration && function_exists( 'ekc_login_log_add' ) ) {
		ekc_login_log_add( 'lockout', (string) $username, $duration );
	}
}
add_action( 'wp_login_failed', 'ekc_login_guard_failed', 10, 2 );

/**
 * Úspěšné přihlášení vynuluje chybné pokusy (počet blokací za 24 h zůstává).
 */
function ekc_login_guard_success(): void {
	ekc_login_guard_request(
		array(
			'pre'      => false,
			'rejected' => false,
		)
	);
	$key  = ekc_login_guard_key();
	$lock = ekc_lockouts_lock();
	$data = ekc_lockouts();
	if ( ! empty( $data[ $key ]['f'] ) ) {
		$data[ $key ]['f'] = 0;
		$data[ $key ]['s'] = 0;
		ekc_lockouts_save( ekc_lockouts_prune_row( $data, $key ) );
	}
	ekc_lockouts_release( $lock );
}
add_action( 'wp_login', 'ekc_login_guard_success' );

/**
 * Odebere záznam IP, když už nenese žádnou informaci.
 *
 * @param array  $data Data.
 * @param string $ip   IP adresa.
 * @return array
 */
function ekc_lockouts_prune_row( array $data, string $ip ): array {
	$row = $data[ $ip ] ?? array();
	if ( (int) ( $row['l'] ?? 0 ) <= time() && (int) ( $row['w'] ?? 0 ) + DAY_IN_SECONDS <= time() && empty( $row['f'] ) ) {
		unset( $data[ $ip ] );
	}
	return $data;
}

/* -------------------------------------------------------------------------
 * Aplikační hesla (REST)
 * Jádro je ověřuje mimo filtr authenticate a wp_login_failed nevolá. Chybné jméno, e-mail nebo
 * heslo se tu ohlásí jako wp_login_failed (počítá se do blokace i do logu přihlášení) a ze
 * zablokované IP se aplikační heslo vůbec neověřuje (požadavek pokračuje jako nepřihlášený).
 * ---------------------------------------------------------------------- */

/**
 * Chybné aplikační heslo jako neúspěšný pokus o přihlášení.
 *
 * @param WP_Error $error Chyba z wp_authenticate_application_password().
 */
function ekc_login_guard_app_password_failed( $error ): void {
	if ( ! $error instanceof WP_Error || ! array_intersect( $error->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password', 'application_passwords_disabled_for_user' ) ) ) {
		return;
	}
	$user = isset( $_SERVER['PHP_AUTH_USER'] ) ? sanitize_user( wp_unslash( (string) $_SERVER['PHP_AUTH_USER'] ), false ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- čistí sanitize_user
	do_action( 'wp_login_failed', $user, $error );
}
add_action( 'application_password_failed_authentication', 'ekc_login_guard_app_password_failed' );

/**
 * Zablokovaná IP: aplikační heslo neověřovat (ani správné, a bez rozdílu v odpovědi).
 *
 * @param bool $is_api Požadavek na API.
 * @return bool
 */
function ekc_login_guard_app_password_gate( $is_api ) {
	if ( $is_api && ekc_opt( 'login_protection' ) && ekc_login_locked_until( ekc_client_ip() ) ) {
		return false;
	}
	return $is_api;
}
add_filter( 'application_password_is_api_request', 'ekc_login_guard_app_password_gate', 99 );

/* -------------------------------------------------------------------------
 * Zapomenuté heslo: limit žádostí z jedné IP a e-mailů jednomu uživateli (proti zahlcení
 * schránky). Nad limitem uživatele se formulář tváří jako odeslaný, aby limit neprozradil,
 * že účet existuje.
 * ---------------------------------------------------------------------- */

const EKC_LOSTPASS_IP   = 5; // žádostí o nové heslo z jedné IP (sítě) za 15 minut
const EKC_LOSTPASS_USER = 3; // e-mailů s odkazem jednomu uživateli za hodinu

/**
 * Odpověď jako po odeslání e-mailu (stejné přesměrování jako wp-login.php).
 */
function ekc_login_guard_lostpassword_sent(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- stejně jako wp-login.php
	$to = ! empty( $_REQUEST['redirect_to'] ) ? wp_unslash( (string) $_REQUEST['redirect_to'] ) : 'wp-login.php?checkemail=confirm'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- čistí wp_safe_redirect
	wp_safe_redirect( $to );
	exit;
}

/**
 * Limity zapomenutého hesla (akce lostpassword_post, jen na wp-login.php).
 *
 * @param WP_Error      $errors    Chyby.
 * @param WP_User|false $user_data Uživatel, nebo false.
 */
function ekc_login_guard_lostpassword( $errors, $user_data = false ): void {
	if ( ! ekc_opt( 'login_protection' ) || ! $errors instanceof WP_Error || 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' ) || in_array( 'empty_username', $errors->get_error_codes(), true ) ) {
		return;
	}
	$ip = ekc_client_ip();
	if ( ekc_login_whitelisted( $ip ) ) {
		return;
	}
	$ip_key = 'ekc_lp_' . md5( ekc_login_guard_key( $ip ) . '|' . wp_salt( 'nonce' ) );
	$count  = (int) get_transient( $ip_key );
	if ( $count >= EKC_LOSTPASS_IP ) {
		$errors->add( 'ekc_locked', '<strong>Chyba:</strong> Příliš mnoho žádostí o nové heslo. Zkuste to znovu později.' );
		return;
	}
	set_transient( $ip_key, $count + 1, 15 * MINUTE_IN_SECONDS );
	if ( ! $user_data instanceof WP_User ) {
		return;
	}
	$user_key = 'ekc_lp_u' . $user_data->ID;
	$sent     = (int) get_transient( $user_key );
	if ( $sent >= EKC_LOSTPASS_USER ) {
		ekc_login_guard_lostpassword_sent(); // nad limitem nic neposílat, ale odpovědět stejně
	}
	set_transient( $user_key, $sent + 1, HOUR_IN_SECONDS );
}
add_action( 'lostpassword_post', 'ekc_login_guard_lostpassword', 5, 2 );

/* -------------------------------------------------------------------------
 * Zablokované adresy a jejich zrušení nad tabulkou logu přihlášení
 * (úloha běží přes Údržbu webu, sekce se tam ale nezobrazuje)
 * ---------------------------------------------------------------------- */

/**
 * Úloha: zrušit blokaci jedné IP nebo sítě ($item), nebo všech.
 *
 * @param string $item IP adresa, nebo ''.
 * @return array
 */
function ekc_login_guard_unlock( string $item = '' ): array {
	$ip    = ekc_login_guard_valid_key( $item ) ? $item : '';
	$count = ekc_lockouts_clear( $ip );
	return array(
		'message' => '' !== $ip
			? ( $count ? 'Blokace ' . $ip . ' byla zrušena.' : $ip . ' už zablokovaná nebyla.' )
			: ( $count ? 'Zrušeno blokací přihlášení: ' . $count . '.' : 'Žádná IP adresa nebyla zablokovaná, počítadla jsou vynulovaná.' ),
		'mark'    => false,
	);
}

ekc_maintenance_section(
	'login',
	array(
		'title'  => 'Přihlášení',
		'hidden' => true,
		'tasks'  => array(
			'unlock' => 'ekc_login_guard_unlock',
		),
	)
);

/**
 * Popis pravidla: „Po 5 neúspěšných pokusech během 60 minut se zablokuje celá síť (/24)“.
 *
 * @return string
 */
function ekc_login_guard_summary(): string {
	$minutes = (int) ( ekc_login_window() / MINUTE_IN_SECONDS );
	$window  = $minutes < 120 ? $minutes . ' minut' : ekc_login_duration_label( $minutes * MINUTE_IN_SECONDS );
	return sprintf(
		'Po %1$d neúspěšných pokusech během %2$s se zablokuje %3$s',
		(int) ekc_opt( 'login_attempts' ),
		$window,
		ekc_opt( 'login_subnet' ) ? 'celá síť (/24, u IPv6 /64)' : 'IP adresa'
	);
}

/**
 * Pravidlo blokace, whitelist a zablokované adresy nad tabulkou logu přihlášení (akce modulu login-log).
 */
function ekc_login_guard_log_status(): void {
	$now    = time();
	$locked = array_filter( ekc_lockouts(), static fn( $row ) => (int) ( $row['l'] ?? 0 ) > $now );
	uasort( $locked, static fn( $a, $b ) => (int) $b['l'] <=> (int) $a['l'] );
	$white = (array) ekc_opt( 'login_whitelist' );

	echo '<div class="card" id="ekc-login" style="max-width:none"><h2 class="title">Blokace</h2><p>';
	if ( ekc_opt( 'login_protection' ) ) {
		echo esc_html( ekc_login_guard_summary() . sprintf( ' na %d min, každá další blokace během 24 h je dvakrát delší.', (int) ekc_opt( 'login_lockout' ) ) );
	} else {
		echo ekc_status_dot( 'warn' ) . ' Omezení pokusů o přihlášení je vypnuté.'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo ' <a href="' . esc_url( ekc_page_url( 'ekc-nastaveni' ) . '#ekc-sec-prihlaseni' ) . '">Nastavení</a></p>';
	echo '<p>Whitelist: ' . ( $white ? '<code>' . implode( '</code>, <code>', array_map( 'esc_html', $white ) ) . '</code>' : 'prázdný' ) . '. ' . esc_html( 'Vaše adresa: ' . ekc_client_ip() . ( ekc_login_whitelisted() ? ' (na whitelistu).' : '.' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

	if ( ! $locked ) {
		echo '<p>' . ekc_status_dot( 'ok' ) . ' Žádná IP adresa ani síť není zablokovaná.</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		return;
	}
	echo '<table class="widefat striped"><thead><tr><th>IP adresa / síť</th><th>Zablokováno do</th><th>Blokací za 24 h</th><th>Poslední jméno</th><th>Poslední IP</th><th></th></tr></thead><tbody>';
	foreach ( $locked as $key => $row ) {
		echo '<tr><td><code>' . esc_html( (string) $key ) . '</code></td><td>' . esc_html( ekc_datetime( (int) $row['l'] ) ) . '</td><td>' . (int) ( $row['n'] ?? 0 ) . '</td><td>' . esc_html( (string) ( $row['u'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $row['i'] ?? '' ) ) . '</td><td>';
		ekc_maintenance_button( 'login', 'unlock', 'Zrušit', '', false, (string) $key );
		echo '</td></tr>';
	}
	echo '</tbody></table><p>';
	ekc_maintenance_button( 'login', 'unlock', 'Zrušit všechny blokace', 'Zrušit všechny blokace přihlášení?' );
	echo '</p></div>';
}
add_action( 'ekc_login_log_before', 'ekc_login_guard_log_status' );
