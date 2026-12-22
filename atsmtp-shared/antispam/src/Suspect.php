<?php
/**
 * Signs of a suspicious (but not blocked) submission: hosting IP, the same IP or phone on another site,
 * the same IP on several days. Such submissions are delivered with a marked email subject.
 */

namespace AtSmtp\Antispam;

defined( 'ABSPATH' ) || exit;

class Suspect {

	const NETWORK_URL = 'https://stat.ripe.net/data/network-info/data.json';
	const HOLDER_URL  = 'https://stat.ripe.net/data/as-overview/data.json';

	/** Lead forms only: comments and registrations are not marked. */
	const CONTEXTS = array( 'elementor', 'cf7', 'wpforms', 'qsm', 'other' );

	const HOSTING_WORDS = '/\b(hosting|hoster|vps|vds|dedicated|datacenter|data[\s-]?cent(er|re)|colocation|cloud|servers?)\b/i';

	/** @var array<string, mixed> */
	private $s;

	/** @var Storage */
	private $storage;

	/**
	 * @param array<string, mixed> $settings Normalized "suspect" settings.
	 * @param Storage              $storage  Storage.
	 */
	public function __construct( array $settings, Storage $storage ) {
		$this->s       = $settings;
		$this->storage = $storage;
	}

	/**
	 * @param string $context Form context code.
	 * @return bool
	 */
	public function applies( $context ) {
		return $this->s['enabled'] && in_array( $context, self::CONTEXTS, true );
	}

	/**
	 * Register the submission and return the reasons to mark it.
	 *
	 * @param string   $ip      Visitor IP.
	 * @param string[] $phones  Normalized phone numbers from the form.
	 * @param string[] $hosting Lines of hosting-asn.txt.
	 * @return string[]
	 */
	public function evaluate( $ip, array $phones, array $hosting ) {
		$reasons = array();
		$now     = time();
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		if ( $this->s['hosting'] && '' !== $ip ) {
			$net = $this->network( $ip );
			if ( $net && self::is_hosting( $net, $hosting ) ) {
				$reasons[] = 'IP хостинга: ' . ( '' !== $net['holder'] ? $net['holder'] . ' ' : '' ) . '(AS' . $net['asn'] . ')';
			}
		}

		$ip_key     = '' !== $ip ? sha1( 'ip:' . $ip ) : '';
		$phone_keys = array();
		foreach ( $phones as $phone ) {
			$phone_keys[] = sha1( 'tel:' . $phone );
		}
		$keep    = max( $this->s['cross_site_hours'] * HOUR_IN_SECONDS, $this->s['repeat_days'] * DAY_IN_SECONDS );
		$history = $this->storage->submissions(
			array(
				't' => $now,
				'h' => $host,
				'i' => $ip_key,
				'p' => $phone_keys,
			),
			$keep
		);

		if ( $this->s['cross_site_hours'] > 0 ) {
			$from  = $now - $this->s['cross_site_hours'] * HOUR_IN_SECONDS;
			$sites = array();
			foreach ( $history as $entry ) {
				if ( (int) $entry['t'] < $from || (string) $entry['h'] === $host ) {
					continue;
				}
				$same_ip    = '' !== $ip_key && $entry['i'] === $ip_key;
				$same_phone = (bool) array_intersect( $phone_keys, (array) $entry['p'] );
				if ( $same_ip || $same_phone ) {
					$site           = (string) $entry['h'];
					$sites[ $site ] = array(
						'ip'    => $same_ip || ! empty( $sites[ $site ]['ip'] ),
						'phone' => $same_phone || ! empty( $sites[ $site ]['phone'] ),
					);
				}
			}
			foreach ( $sites as $site => $same ) {
				$what      = $same['ip'] && $same['phone'] ? 'тот же IP и телефон' : ( $same['ip'] ? 'тот же IP' : 'тот же телефон' );
				$reasons[] = $what . ' на ' . $site;
			}
		}

		if ( $this->s['repeat_days'] > 0 && '' !== $ip_key ) {
			$from  = $now - $this->s['repeat_days'] * DAY_IN_SECONDS;
			$today = wp_date( 'd.m', $now );
			$days  = array();
			foreach ( $history as $entry ) {
				if ( (int) $entry['t'] >= $from && $entry['i'] === $ip_key ) {
					$days[ wp_date( 'd.m', (int) $entry['t'] ) ] = true;
				}
			}
			unset( $days[ $today ] );
			if ( $days ) {
				$reasons[] = 'IP уже отправлял заявки ' . implode( ', ', array_keys( $days ) );
			}
		}

		return $reasons;
	}

	/**
	 * Addresses that get the reasons in the subject; everyone else gets the mark only.
	 *
	 * @return string[] Lowercase emails.
	 */
	public function details_to() {
		return $this->s['details_to'];
	}

	/**
	 * Email subject with the mark (and, for details_to recipients, the reasons) in front.
	 *
	 * @param string[] $reasons Reasons.
	 * @param string   $subject Original subject.
	 * @param bool     $details Include the reasons.
	 * @return string
	 */
	public function subject( array $reasons, $subject, $details ) {
		if ( ! $details ) {
			return '' !== trim( $subject ) ? $this->s['subject'] . ' ' . $subject : $this->s['subject'];
		}
		$mark = $this->s['subject'] . ' ' . implode( '; ', $reasons );
		return '' !== trim( $subject ) ? $mark . ' — ' . $subject : $mark;
	}

	/**
	 * Announcing network of the IP from RIPEstat, cached for a week. Null on lookup failure or private IP.
	 *
	 * @param string $ip IP.
	 * @return array{asn: int, holder: string}|null
	 */
	private function network( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return null;
		}
		$name   = 'atsmtp_net_' . md5( $ip );
		$cached = get_transient( $name );
		if ( is_array( $cached ) ) {
			return isset( $cached['asn'] ) ? $cached : null;
		}

		$data = self::ripestat( self::NETWORK_URL, $ip, 3 );
		if ( null === $data ) {
			return null;
		}
		$net = array();
		if ( ! empty( $data['asns'][0] ) ) {
			$asn = (int) $data['asns'][0];
			$net = array(
				'asn'    => $asn,
				'holder' => self::holder( $asn ),
			);
		}
		set_transient( $name, $net, WEEK_IN_SECONDS );
		return $net ? $net : null;
	}

	/**
	 * Network name, cached for a month. Empty string when unknown.
	 *
	 * @param int $asn ASN.
	 * @return string
	 */
	private static function holder( $asn ) {
		$name   = 'atsmtp_asn_' . $asn;
		$cached = get_transient( $name );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$data = self::ripestat( self::HOLDER_URL, 'AS' . $asn, 2 );
		if ( null === $data ) {
			return '';
		}
		$holder = isset( $data['holder'] ) ? trim( (string) $data['holder'] ) : '';
		set_transient( $name, $holder, MONTH_IN_SECONDS );
		return $holder;
	}

	/**
	 * @param string $url      RIPEstat data call URL.
	 * @param string $resource IP or ASN.
	 * @param int    $timeout  Seconds.
	 * @return array<string, mixed>|null The "data" part, null on failure.
	 */
	private static function ripestat( $url, $resource, $timeout ) {
		$response = wp_remote_get(
			add_query_arg(
				array(
					'resource'  => $resource,
					'sourceapp' => 'at-smtp',
				),
				$url
			),
			array( 'timeout' => $timeout )
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : null;
	}

	/**
	 * @param array{asn: int, holder: string} $net     Network.
	 * @param string[]                        $hosting Lines of hosting-asn.txt: "43317 VEESP" or "AS43317".
	 * @return bool
	 */
	private static function is_hosting( array $net, array $hosting ) {
		foreach ( $hosting as $line ) {
			if ( preg_match( '/^(?:AS)?(\d+)/i', $line, $m ) && (int) $m[1] === $net['asn'] ) {
				return true;
			}
		}
		return (bool) preg_match( self::HOSTING_WORDS, $net['holder'] );
	}
}
