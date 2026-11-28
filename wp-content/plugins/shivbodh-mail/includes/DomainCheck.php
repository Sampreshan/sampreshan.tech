<?php
/**
 * Domain checker: SPF, DKIM, DMARC, MX and reverse DNS for a sending domain.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

use ShivBodh\Mail\Mailers\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Informational DNS checks. Results are "pass", "warn" or "fail" with advice; they
 * describe what DNS shows, not whether a provider has verified the domain.
 */
final class DomainCheck {

	/**
	 * Run all checks.
	 *
	 * @param string          $domain     Domain.
	 * @param Connection|null $connection Connection to check against.
	 * @param string          $selector   Extra DKIM selector.
	 *
	 * @return array list of [check, status, details]
	 */
	public static function run( $domain, $connection = null, $selector = '' ) {
		$domain = strtolower( trim( (string) $domain ) );
		$out    = array();

		if ( ! preg_match( '/^(?=.{3,253}$)([a-z0-9-]+\.)+[a-z]{2,}$/', $domain ) ) {
			return array( array( 'domain', 'fail', __( 'Enter a valid domain name.', 'shivbodh-mail' ) ) );
		}

		$class = $connection ? Registry::get( $connection->mailer ) : null;
		$hints = $class ? $class::dns_hints() : array(
			'spf'  => array(),
			'dkim' => array(),
		);

		$local = self::sends_from_server( $connection );

		$out[] = self::spf( $domain, $hints, $local );
		$out[] = self::dkim( $domain, $hints, $selector );
		$out[] = self::dmarc( $domain );
		$out[] = self::mx( $domain );

		if ( $local ) {
			foreach ( array_filter( self::server_ips() ) as $ip ) {
				$out[] = self::reverse_dns( $ip );
			}
		}

		return $out;
	}

	/**
	 * Does mail leave from this server (local mail server or PHP mail) rather than
	 * from a provider's servers?
	 *
	 * @param Connection|null $connection Connection.
	 *
	 * @return bool
	 */
	private static function sends_from_server( $connection ) {
		if ( ! $connection ) {
			return false;
		}

		if ( 'phpmail' === $connection->mailer ) {
			return true;
		}

		if ( 'smtp' !== $connection->mailer ) {
			return false;
		}

		$host  = strtolower( trim( (string) $connection->get( 'host' ), " []\t" ) );
		$local = array_merge( array( '', 'localhost', '127.0.0.1', '::1' ), array_values( self::server_ips() ) );

		if ( function_exists( 'gethostname' ) ) {
			$local[] = strtolower( (string) gethostname() );
		}

		return in_array( $host, array_filter( $local, 'strlen' ), true ) || '' === $host;
	}

	/**
	 * DNS lookup. Filter "sbm_pre_dns" can answer instead (tests, special resolvers).
	 *
	 * @param string $name Name.
	 * @param int    $type DNS_* constant.
	 *
	 * @return array
	 */
	private static function dns( $name, $type ) {
		$pre = apply_filters( 'sbm_pre_dns', null, $name, $type );
		if ( is_array( $pre ) ) {
			return $pre;
		}

		$records = @dns_get_record( $name, $type ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return is_array( $records ) ? $records : array();
	}

	/**
	 * TXT records.
	 *
	 * @param string $name Name.
	 *
	 * @return string[]
	 */
	private static function txt( $name ) {
		$records = self::dns( $name, DNS_TXT );
		$out     = array();

		foreach ( $records as $record ) {
			if ( isset( $record['txt'] ) ) {
				$out[] = isset( $record['entries'] ) ? implode( '', (array) $record['entries'] ) : (string) $record['txt'];
			}
		}

		return $out;
	}

	/**
	 * SPF.
	 *
	 * @param string $domain Domain.
	 * @param array  $hints  Mailer hints.
	 * @param bool   $local  Mail leaves from this server.
	 *
	 * @return array
	 */
	private static function spf( $domain, array $hints, $local ) {
		$spf = array();
		foreach ( self::txt( $domain ) as $txt ) {
			if ( 0 === stripos( trim( $txt ), 'v=spf1' ) ) {
				$spf[] = $txt;
			}
		}

		if ( ! $spf ) {
			return array( 'SPF', 'fail', __( 'No SPF record. Add a TXT record starting with "v=spf1" that lists your sending service.', 'shivbodh-mail' ) );
		}

		if ( count( $spf ) > 1 ) {
			return array( 'SPF', 'fail', __( 'More than one SPF record found; receivers treat this as an error. Merge them into one.', 'shivbodh-mail' ) . ' ' . implode( ' | ', $spf ) );
		}

		$record = $spf[0];
		$notes  = array( $record );
		$status = 'pass';

		if ( ! empty( $hints['spf'] ) ) {
			$found = false;
			foreach ( $hints['spf'] as $include ) {
				if ( false !== stripos( $record, 'include:' . $include ) ) {
					$found = true;
				}
			}
			if ( ! $found ) {
				$status  = 'warn';
				$notes[] = sprintf(
					/* translators: %s: include domains */
					__( 'The record does not include your provider (expected one of: %s). Some providers use their own bounce domain instead; check their setup guide.', 'shivbodh-mail' ),
					'include:' . implode( ', include:', $hints['spf'] )
				);
			}
		} elseif ( $local ) {
			$hard = (bool) preg_match( '/\s-all\b/i', $record );
			foreach ( array_filter( self::server_ips() ) as $ip ) {
				$lookups = 0;
				$match   = self::spf_allows( $domain, $ip, $lookups );

				if ( null === $match ) {
					$status  = 'warn';
					/* translators: %s: IP */
					$notes[] = sprintf( __( 'Could not fully evaluate the record for %s (more than 10 DNS lookups or a missing include).', 'shivbodh-mail' ), $ip );
				} elseif ( ! $match ) {
					$status  = $hard ? 'fail' : ( 'fail' === $status ? 'fail' : 'warn' );
					$notes[] = false !== strpos( $ip, ':' )
						/* translators: %s: IPv6 address */
						? sprintf( __( 'This server also has the public IPv6 address %1$s, which the record does not allow. Any email the mail server sends over IPv6 fails SPF (DKIM can still pass DMARC). Add "ip6:%1$s" to the record, or make the mail server use IPv4 only.', 'shivbodh-mail' ), $ip )
						/* translators: %s: IPv4 address */
						: sprintf( __( 'This server\'s IP %1$s is not allowed by the record. Add "ip4:%1$s".', 'shivbodh-mail' ), $ip );
				} else {
					/* translators: %s: IP */
					$notes[] = sprintf( __( 'This server\'s IP %s is allowed.', 'shivbodh-mail' ), $ip );
				}
			}
		}

		if ( preg_match( '/\s\+all\b/', $record ) ) {
			$status  = 'fail';
			$notes[] = __( '"+all" allows anyone to send as your domain. Use "~all" or "-all".', 'shivbodh-mail' );
		}

		return array( 'SPF', $status, implode( ' ', $notes ) );
	}

	/**
	 * Does the SPF record of $domain allow $ip? Supports ip4, ip6, a, mx, include and
	 * redirect (no macros, "exists" or "ptr"), with the RFC 7208 limit of 10 lookups.
	 *
	 * @param string $domain   Domain.
	 * @param string $ip       IP address.
	 * @param int    $lookups  DNS lookups used so far (by reference).
	 *
	 * @return bool|null True/false, or null when it could not be evaluated.
	 */
	public static function spf_allows( $domain, $ip, &$lookups ) {
		$record = '';
		foreach ( self::txt( $domain ) as $txt ) {
			if ( 0 === stripos( trim( $txt ), 'v=spf1' ) ) {
				$record = $txt;
				break;
			}
		}

		if ( '' === $record ) {
			return null;
		}

		$redirect = '';

		foreach ( preg_split( '/\s+/', trim( $record ) ) as $term ) {
			if ( ! preg_match( '/^([+?~-]?)(ip4|ip6|a|mx|include|all|exists|ptr)(?::([^\/\s]+))?(?:\/(\d+))?(?:\/\/(\d+))?$/i', $term, $m ) ) {
				if ( preg_match( '/^redirect=(.+)$/i', $term, $r ) ) {
					$redirect = $r[1];
				}
				continue;
			}

			$qualifier = '' === $m[1] ? '+' : $m[1];
			$mech      = strtolower( $m[2] );
			$target    = isset( $m[3] ) && '' !== $m[3] ? strtolower( $m[3] ) : $domain;
			$v4_prefix = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : null;
			$v6_prefix = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : null;
			$hit       = false;

			switch ( $mech ) {
				case 'ip4':
				case 'ip6':
					$hit = self::in_cidr( $ip, $m[3], 'ip4' === $mech ? $v4_prefix : ( null !== $v4_prefix ? $v4_prefix : $v6_prefix ) );
					break;

				case 'a':
				case 'mx':
					if ( ++$lookups > 10 ) {
						return null;
					}
					$hosts = 'a' === $mech ? array( $target ) : array();
					if ( 'mx' === $mech ) {
						foreach ( self::dns( $target, DNS_MX ) as $mx ) {
							if ( ! empty( $mx['target'] ) ) {
								$hosts[] = $mx['target'];
							}
						}
					}
					foreach ( $hosts as $host ) {
						foreach ( self::addresses( $host ) as $address ) {
							$prefix = false !== strpos( $address, ':' ) ? $v6_prefix : $v4_prefix;
							if ( self::in_cidr( $ip, $address, $prefix ) ) {
								$hit = true;
							}
						}
					}
					break;

				case 'include':
					if ( ++$lookups > 10 ) {
						return null;
					}
					$inner = self::spf_allows( $target, $ip, $lookups );
					if ( null === $inner ) {
						return null;
					}
					$hit = $inner;
					break;

				case 'all':
					return '+' === $qualifier;

				default:
					// "exists" and "ptr" are rare and not evaluated.
					continue 2;
			}

			if ( $hit ) {
				return '+' === $qualifier;
			}
		}

		if ( '' !== $redirect ) {
			if ( ++$lookups > 10 ) {
				return null;
			}

			return self::spf_allows( strtolower( $redirect ), $ip, $lookups );
		}

		return false;
	}

	/**
	 * A and AAAA addresses of a host.
	 *
	 * @param string $host Host.
	 *
	 * @return string[]
	 */
	private static function addresses( $host ) {
		$out = array();

		foreach ( self::dns( $host, DNS_A ) as $record ) {
			if ( ! empty( $record['ip'] ) ) {
				$out[] = $record['ip'];
			}
		}
		foreach ( self::dns( $host, DNS_AAAA ) as $record ) {
			if ( ! empty( $record['ipv6'] ) ) {
				$out[] = $record['ipv6'];
			}
		}

		return $out;
	}

	/**
	 * Is $ip inside $network/$prefix (same address family only)?
	 *
	 * @param string   $ip      IP address.
	 * @param string   $network Network address.
	 * @param int|null $prefix  Prefix length (null = single address).
	 *
	 * @return bool
	 */
	public static function in_cidr( $ip, $network, $prefix = null ) {
		$a = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$b = @inet_pton( (string) $network ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}

		$bits   = strlen( $a ) * 8;
		$prefix = null === $prefix ? $bits : max( 0, min( $bits, (int) $prefix ) );
		$bytes  = intdiv( $prefix, 8 );

		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}

		$rest = $prefix % 8;
		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
	}

	/**
	 * DKIM.
	 *
	 * @param string $domain   Domain.
	 * @param array  $hints    Hints.
	 * @param string $selector Extra selector.
	 *
	 * @return array
	 */
	private static function dkim( $domain, array $hints, $selector ) {
		$selectors = array_unique( array_filter( array_merge( array( sanitize_key( $selector ) ), (array) $hints['dkim'], array( 'default', 'google', 'selector1', 's1', 'k1', 'mail' ) ) ) );
		$found     = array();

		foreach ( $selectors as $sel ) {
			$name    = $sel . '._domainkey.' . $domain;
			$records = self::txt( $name );
			$cname   = self::dns( $name, DNS_CNAME );

			foreach ( $records as $txt ) {
				if ( false !== stripos( $txt, 'p=' ) ) {
					$found[] = $sel . ( false !== stripos( $txt, 'k=rsa' ) && strlen( $txt ) < 300 ? ' (1024-bit key)' : '' );
				}
			}
			if ( $cname ) {
				$found[] = $sel . ' (CNAME)';
			}
		}

		if ( ! $found ) {
			return array( 'DKIM', 'warn', __( 'No DKIM key found for the usual selectors. Your provider gives you the exact DKIM records to add; enter their selector above to check it.', 'shivbodh-mail' ) );
		}

		/* translators: %s: selectors */
		return array( 'DKIM', 'pass', sprintf( __( 'DKIM key found for selector(s): %s.', 'shivbodh-mail' ), implode( ', ', array_unique( $found ) ) ) );
	}

	/**
	 * DMARC.
	 *
	 * @param string $domain Domain.
	 *
	 * @return array
	 */
	private static function dmarc( $domain ) {
		$records = array();
		foreach ( self::txt( '_dmarc.' . $domain ) as $txt ) {
			if ( 0 === stripos( trim( $txt ), 'v=DMARC1' ) ) {
				$records[] = $txt;
			}
		}

		if ( ! $records ) {
			return array( 'DMARC', 'warn', __( 'No DMARC record. Gmail and Yahoo expect one for bulk senders, e.g. "v=DMARC1; p=none; rua=mailto:you@yourdomain".', 'shivbodh-mail' ) );
		}

		$record = $records[0];
		$notes  = array( $record );

		if ( preg_match( '/adkim\s*=\s*s/i', $record ) || preg_match( '/aspf\s*=\s*s/i', $record ) ) {
			$notes[] = __( 'Strict alignment is on: the From domain must exactly match the DKIM/SPF domain of your provider (no subdomains).', 'shivbodh-mail' );
		}

		return array( 'DMARC', 'pass', implode( ' ', $notes ) );
	}

	/**
	 * MX.
	 *
	 * @param string $domain Domain.
	 *
	 * @return array
	 */
	private static function mx( $domain ) {
		$records = self::dns( $domain, DNS_MX );
		$hosts   = array();

		foreach ( $records as $record ) {
			if ( isset( $record['target'] ) ) {
				$hosts[] = $record['pri'] . ' ' . $record['target'];
			}
		}

		if ( ! $hosts ) {
			return array( 'MX', 'warn', __( 'No MX record: replies and bounces to this domain cannot be received.', 'shivbodh-mail' ) );
		}

		return array( 'MX', 'pass', implode( ', ', $hosts ) );
	}

	/**
	 * Reverse DNS of one of this server's sending addresses. Gmail and Outlook expect
	 * a name that resolves back to the same address (forward-confirmed).
	 *
	 * @param string $ip IP address.
	 *
	 * @return array
	 */
	private static function reverse_dns( $ip ) {
		$ptr = self::ptr( $ip );

		if ( '' === $ptr ) {
			/* translators: %s: IP */
			return array( 'PTR', 'fail', sprintf( __( 'No reverse DNS for %s. Mail sent directly from this server is often rejected. Ask the hosting provider to set one.', 'shivbodh-mail' ), $ip ) );
		}

		$back = self::addresses( $ptr );
		$ok   = false;
		foreach ( $back as $address ) {
			if ( self::in_cidr( $ip, $address ) ) {
				$ok = true;
			}
		}

		if ( ! $ok ) {
			/* translators: 1: IP, 2: host name */
			return array( 'PTR', 'warn', sprintf( __( '%1$s resolves to %2$s, but that name does not point back to the same address.', 'shivbodh-mail' ), $ip, $ptr ) );
		}

		/* translators: 1: IP, 2: host name */
		$text = sprintf( __( '%1$s resolves to %2$s and back.', 'shivbodh-mail' ), $ip, $ptr );

		if ( preg_match( '/(^|[.-])(srv|vps|server|host|static|ip|dynamic|pool|cust|customer)[-.]?\d|\d+[-.]\d+[-.]\d+|(hstgr|contabo|linode|vultr|amazonaws|googleusercontent|your-server|ovh|hetzner)\./i', $ptr ) ) {
			$text .= ' ' . __( 'It is a generic hosting name; a name on your own domain (for example mail.yourdomain) set by the hosting provider looks more trustworthy. An email service (API) avoids this.', 'shivbodh-mail' );
		}

		return array( 'PTR', 'pass', $text );
	}

	/**
	 * PTR record from DNS. gethostbyaddr() is not used: it reads /etc/hosts first,
	 * which often maps the server's address to a local site name.
	 *
	 * @param string $ip IP address.
	 *
	 * @return string Host name or ''.
	 */
	private static function ptr( $ip ) {
		$packed = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $packed ) {
			return '';
		}

		if ( 4 === strlen( $packed ) ) {
			$name = implode( '.', array_reverse( array_map( 'ord', str_split( $packed ) ) ) ) . '.in-addr.arpa';
		} else {
			$name = implode( '.', array_reverse( str_split( bin2hex( $packed ) ) ) ) . '.ip6.arpa';
		}

		foreach ( self::dns( $name, DNS_PTR ) as $record ) {
			if ( ! empty( $record['target'] ) ) {
				return rtrim( strtolower( (string) $record['target'] ), '.' );
			}
		}

		return '';
	}

	/**
	 * Public addresses this server uses for outgoing connections (best effort, cached
	 * for a day). A UDP "connect" lets the kernel pick the source address without
	 * sending a packet, so no outside service is asked. Behind a CDN the site's own
	 * DNS points elsewhere, so it is never used for this.
	 *
	 * @return array{v4: string, v6: string}
	 */
	public static function server_ips() {
		$cached = get_transient( 'sbm_server_ips' );

		if ( is_array( $cached ) && isset( $cached['v4'], $cached['v6'] ) ) {
			return $cached;
		}

		delete_transient( 'sbm_server_ip' ); // Older cache (1.0.0 could hold a CDN address).

		$ips = array(
			'v4' => self::egress( 'udp://198.41.0.4:53' ),
			'v6' => self::egress( 'udp://[2001:503:ba3e::2:30]:53' ),
		);

		if ( '' === $ips['v4'] && ! empty( $_SERVER['SERVER_ADDR'] ) ) {
			$addr = (string) wp_unslash( $_SERVER['SERVER_ADDR'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( filter_var( $addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				$ips['v4'] = $addr;
			}
		}

		$ips = (array) apply_filters( 'sbm_server_ips', $ips );
		$ips = array(
			'v4' => isset( $ips['v4'] ) ? (string) $ips['v4'] : '',
			'v6' => isset( $ips['v6'] ) ? (string) $ips['v6'] : '',
		);

		set_transient( 'sbm_server_ips', $ips, DAY_IN_SECONDS );

		return $ips;
	}

	/**
	 * Local source address the kernel picks for a destination (public addresses only).
	 *
	 * @param string $target "udp://host:port".
	 *
	 * @return string
	 */
	private static function egress( $target ) {
		if ( ! function_exists( 'stream_socket_client' ) ) {
			return '';
		}

		$socket = @stream_socket_client( $target, $errno, $errstr, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $socket ) {
			return '';
		}

		$name = (string) stream_socket_get_name( $socket, false );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$address = trim( substr( $name, 0, (int) strrpos( $name, ':' ) ), '[]' );

		return filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? $address : '';
	}
}
