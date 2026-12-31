<?php
/**
 * Nano (XNO) helpers: address checks, exact amounts and payment lookup.
 *
 * Amounts are kept as decimal strings of raw units (1 XNO = 10^30 raw) so
 * no float or big-integer extension is needed.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nano helper class.
 */
class GetPaid_Nano {

	/**
	 * Raw units in one micro-XNO (0.000001 XNO).
	 */
	const MICRO_EXPONENT = 24;

	/**
	 * Base32 alphabet used by Nano addresses.
	 */
	const ALPHABET = '13456789abcdefghijkmnopqrstuwxyz';

	/**
	 * Most history pages read while looking for a payment.
	 */
	const MAX_HISTORY_PAGES = 10;

	/**
	 * Checks that an address is well formed and that its checksum matches.
	 *
	 * @param string $address Address with the nano_ or xrb_ prefix.
	 * @return bool
	 */
	public static function is_valid_address( $address ) {
		$address = strtolower( trim( (string) $address ) );

		if ( ! preg_match( '/^(nano|xrb)_([13][13456789abcdefghijkmnopqrstuwxyz]{51})([13456789abcdefghijkmnopqrstuwxyz]{8})$/', $address, $parts ) ) {
			return false;
		}

		$key      = self::decode( '1111' . $parts[2], 3 );
		$checksum = self::decode( $parts[3], 0 );

		if ( null === $key || null === $checksum || 32 !== strlen( $key ) || 5 !== strlen( $checksum ) ) {
			return false;
		}

		// The checksum is the BLAKE2b-40 hash of the public key, byte-reversed.
		return hash_equals( strrev( self::blake2b( $key, 5 ) ), $checksum );
	}

	/**
	 * BLAKE2b (RFC 7693) with any output length from 1 to 64 bytes.
	 *
	 * libsodium only allows 16 bytes or more, and the Nano checksum is a
	 * 5-byte BLAKE2b, which is not a truncated longer hash. 64-bit words are
	 * kept as pairs of 32-bit halves, so PHP's signed integers never overflow.
	 *
	 * @param string $data Message.
	 * @param int    $length Output length in bytes.
	 * @return string
	 */
	public static function blake2b( $data, $length ) {
		$iv = array(
			array( 0x6a09e667, 0xf3bcc908 ),
			array( 0xbb67ae85, 0x84caa73b ),
			array( 0x3c6ef372, 0xfe94f82b ),
			array( 0xa54ff53a, 0x5f1d36f1 ),
			array( 0x510e527f, 0xade682d1 ),
			array( 0x9b05688c, 0x2b3e6c1f ),
			array( 0x1f83d9ab, 0xfb41bd6b ),
			array( 0x5be0cd19, 0x137e2179 ),
		);

		$h        = $iv;
		$h[0][1] ^= 0x01010000 ^ $length;

		$blocks = str_split( $data, 128 );
		$total  = strlen( $data );
		$count  = max( 1, count( $blocks ) );

		for ( $i = 0; $i < $count; $i++ ) {
			$block = isset( $blocks[ $i ] ) ? $blocks[ $i ] : '';
			$last  = $i === $count - 1;
			$bytes = $last ? $total : ( $i + 1 ) * 128;
			$h     = self::blake2b_compress( $h, $iv, str_pad( $block, 128, "\0" ), $bytes, $last );
		}

		$out = '';
		foreach ( $h as $word ) {
			$out .= strrev( pack( 'N2', $word[0], $word[1] ) );
		}

		return substr( $out, 0, $length );
	}

	/**
	 * BLAKE2b compression function.
	 *
	 * @param array  $h State.
	 * @param array  $iv Initialisation vector.
	 * @param string $block 128-byte block.
	 * @param int    $bytes Bytes hashed so far.
	 * @param bool   $last Whether this is the last block.
	 * @return array
	 */
	protected static function blake2b_compress( $h, $iv, $block, $bytes, $last ) {
		static $sigma = array(
			array( 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15 ),
			array( 14, 10, 4, 8, 9, 15, 13, 6, 1, 12, 0, 2, 11, 7, 5, 3 ),
			array( 11, 8, 12, 0, 5, 2, 15, 13, 10, 14, 3, 6, 7, 1, 9, 4 ),
			array( 7, 9, 3, 1, 13, 12, 11, 14, 2, 6, 5, 10, 4, 0, 15, 8 ),
			array( 9, 0, 5, 7, 2, 4, 10, 15, 14, 1, 11, 12, 6, 8, 3, 13 ),
			array( 2, 12, 6, 10, 0, 11, 8, 3, 4, 13, 7, 5, 15, 14, 1, 9 ),
			array( 12, 5, 1, 15, 14, 13, 4, 10, 0, 7, 6, 3, 9, 2, 8, 11 ),
			array( 13, 11, 7, 14, 12, 1, 3, 9, 5, 0, 15, 4, 8, 6, 2, 10 ),
			array( 6, 15, 14, 9, 11, 3, 0, 8, 12, 2, 13, 7, 1, 4, 10, 5 ),
			array( 10, 2, 8, 4, 7, 6, 1, 5, 15, 11, 9, 14, 3, 12, 13, 0 ),
		);

		$m = array();
		for ( $i = 0; $i < 16; $i++ ) {
			$word = unpack( 'N2', strrev( substr( $block, $i * 8, 8 ) ) );
			$m[]  = array( $word[1], $word[2] );
		}

		$v = array_merge( $h, $iv );

		$v[12] = array( $v[12][0], $v[12][1] ^ ( $bytes & 0xffffffff ) );
		$v[12] = array( $v[12][0] ^ ( ( $bytes >> 32 ) & 0xffffffff ), $v[12][1] );

		if ( $last ) {
			$v[14] = array( ~$v[14][0] & 0xffffffff, ~$v[14][1] & 0xffffffff );
		}

		$lanes = array(
			array( 0, 4, 8, 12 ),
			array( 1, 5, 9, 13 ),
			array( 2, 6, 10, 14 ),
			array( 3, 7, 11, 15 ),
			array( 0, 5, 10, 15 ),
			array( 1, 6, 11, 12 ),
			array( 2, 7, 8, 13 ),
			array( 3, 4, 9, 14 ),
		);

		for ( $round = 0; $round < 12; $round++ ) {
			$s = $sigma[ $round % 10 ];

			foreach ( $lanes as $j => $lane ) {
				list( $a, $b, $c, $d ) = $lane;

				$v[ $a ] = self::add64( self::add64( $v[ $a ], $v[ $b ] ), $m[ $s[ 2 * $j ] ] );
				$v[ $d ] = self::rotr64( self::xor64( $v[ $d ], $v[ $a ] ), 32 );
				$v[ $c ] = self::add64( $v[ $c ], $v[ $d ] );
				$v[ $b ] = self::rotr64( self::xor64( $v[ $b ], $v[ $c ] ), 24 );
				$v[ $a ] = self::add64( self::add64( $v[ $a ], $v[ $b ] ), $m[ $s[ 2 * $j + 1 ] ] );
				$v[ $d ] = self::rotr64( self::xor64( $v[ $d ], $v[ $a ] ), 16 );
				$v[ $c ] = self::add64( $v[ $c ], $v[ $d ] );
				$v[ $b ] = self::rotr64( self::xor64( $v[ $b ], $v[ $c ] ), 63 );
			}
		}

		for ( $i = 0; $i < 8; $i++ ) {
			$h[ $i ] = self::xor64( self::xor64( $h[ $i ], $v[ $i ] ), $v[ $i + 8 ] );
		}

		return $h;
	}

	/**
	 * Adds two 64-bit words modulo 2^64.
	 *
	 * @param int[] $x Word.
	 * @param int[] $y Word.
	 * @return int[]
	 */
	protected static function add64( $x, $y ) {
		$lo = $x[1] + $y[1];
		$hi = ( $x[0] + $y[0] + ( $lo >= 0x100000000 ? 1 : 0 ) ) & 0xffffffff;

		return array( $hi, $lo & 0xffffffff );
	}

	/**
	 * XORs two 64-bit words.
	 *
	 * @param int[] $x Word.
	 * @param int[] $y Word.
	 * @return int[]
	 */
	protected static function xor64( $x, $y ) {
		return array( $x[0] ^ $y[0], $x[1] ^ $y[1] );
	}

	/**
	 * Rotates a 64-bit word right by $n bits (0 < $n < 64).
	 *
	 * @param int[] $x Word.
	 * @param int   $n Bits.
	 * @return int[]
	 */
	protected static function rotr64( $x, $n ) {
		if ( $n >= 32 ) {
			$x  = array( $x[1], $x[0] );
			$n -= 32;
		}

		if ( 0 === $n ) {
			return $x;
		}

		return array(
			( ( $x[0] >> $n ) | ( $x[1] << ( 32 - $n ) ) ) & 0xffffffff,
			( ( $x[1] >> $n ) | ( $x[0] << ( 32 - $n ) ) ) & 0xffffffff,
		);
	}

	/**
	 * Returns the address with the nano_ prefix, or an empty string if it is invalid.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	public static function normalize_address( $address ) {
		$address = strtolower( trim( (string) $address ) );

		if ( ! self::is_valid_address( $address ) ) {
			return '';
		}

		return 'nano_' . substr( $address, strpos( $address, '_' ) + 1 );
	}

	/**
	 * Decodes Nano base32 characters into bytes.
	 *
	 * @param string $chars Characters.
	 * @param int    $skip_bytes Leading padding bytes to drop.
	 * @return string|null
	 */
	protected static function decode( $chars, $skip_bytes ) {
		$bits = '';

		foreach ( str_split( $chars ) as $char ) {
			$value = strpos( self::ALPHABET, $char );

			if ( false === $value ) {
				return null;
			}

			$bits .= str_pad( decbin( $value ), 5, '0', STR_PAD_LEFT );
		}

		$bytes = '';
		foreach ( str_split( $bits, 8 ) as $byte ) {
			if ( 8 === strlen( $byte ) ) {
				$bytes .= chr( bindec( $byte ) );
			}
		}

		return substr( $bytes, $skip_bytes );
	}

	/**
	 * Converts a whole number of micro-XNO into raw.
	 *
	 * @param int $micro Micro-XNO.
	 * @return string
	 */
	public static function micro_to_raw( $micro ) {
		$micro = (int) $micro;

		if ( $micro <= 0 ) {
			return '0';
		}

		return $micro . str_repeat( '0', self::MICRO_EXPONENT );
	}

	/**
	 * Formats micro-XNO as an XNO amount with six decimals.
	 *
	 * @param int $micro Micro-XNO.
	 * @return string
	 */
	public static function micro_to_xno( $micro ) {
		$micro = str_pad( (string) (int) $micro, 7, '0', STR_PAD_LEFT );

		return substr( $micro, 0, -6 ) . '.' . substr( $micro, -6 );
	}

	/**
	 * Works out the micro-XNO to ask for.
	 *
	 * The price is rounded up to the next micro-XNO and a small tag (1 to 999
	 * micro-XNO, under 0.001 XNO) is added, so that two open invoices for the
	 * same price never ask for the same amount.
	 *
	 * @param float $total Invoice total.
	 * @param float $rate Price of one XNO in the invoice currency (1 when the invoice is in XNO).
	 * @param int   $tag Tag, 1 to 999.
	 * @return int Micro-XNO, or 0 if the inputs are unusable.
	 */
	public static function quote_micro( $total, $rate, $tag ) {
		$total = (float) $total;
		$rate  = (float) $rate;
		$tag   = (int) $tag;

		if ( $total <= 0 || $rate <= 0 || $tag < 1 || $tag > 999 ) {
			return 0;
		}

		// Round away the float noise before rounding up, so 12.5 / 0.5 stays 25.
		$micro = (int) ceil( round( $total / $rate * 1000000, 4 ) );

		return max( 1, $micro ) + $tag;
	}

	/**
	 * Builds a nano: payment link for an exact raw amount.
	 *
	 * @param string $address Address.
	 * @param string $raw Amount in raw.
	 * @return string
	 */
	public static function payment_uri( $address, $raw ) {
		return 'nano:' . $address . '?amount=' . $raw;
	}

	/**
	 * Strips leading zeros so two raw strings can be compared.
	 *
	 * @param mixed $raw Raw amount.
	 * @return string
	 */
	protected static function clean_raw( $raw ) {
		$raw = (string) $raw;

		if ( ! preg_match( '/^\d+$/', $raw ) ) {
			return '';
		}

		$raw = ltrim( $raw, '0' );
		return '' === $raw ? '0' : $raw;
	}

	/**
	 * Looks for a confirmed transfer of exactly $raw to $address.
	 *
	 * Both transfers still waiting to be received and transfers the wallet has
	 * already received are found. The send block must be confirmed and must
	 * have reached the network between $not_before and $not_after.
	 *
	 * @param callable $rpc Callable that takes a request array and returns the decoded response array, or null on failure.
	 * @param string   $address Receiving address.
	 * @param string   $raw Exact amount in raw.
	 * @param int      $not_before Earliest accepted UNIX time.
	 * @param int      $not_after Latest accepted UNIX time.
	 * @param string[] $exclude Send block hashes already credited to other invoices.
	 * @return array|null|false The send block hash under 'hash', null if nothing matched, false if the node could not answer.
	 */
	public static function find_payment( $rpc, $address, $raw, $not_before, $not_after, $exclude = array() ) {
		$address = self::normalize_address( $address );
		$raw     = self::clean_raw( $raw );

		if ( '' === $address || '' === $raw || '0' === $raw ) {
			return null;
		}

		$candidates = array();

		// Transfers not received yet.
		$receivable = call_user_func(
			$rpc,
			array(
				'action'    => 'receivable',
				'account'   => $address,
				'count'     => '100',
				'threshold' => $raw,
				'source'    => 'true',
			)
		);

		if ( ! is_array( $receivable ) || isset( $receivable['error'] ) ) {
			return false;
		}

		if ( ! empty( $receivable['blocks'] ) && is_array( $receivable['blocks'] ) ) {
			foreach ( $receivable['blocks'] as $hash => $info ) {
				$amount = is_array( $info ) && isset( $info['amount'] ) ? $info['amount'] : $info;

				if ( self::clean_raw( $amount ) === $raw ) {
					$candidates[] = strtoupper( $hash );
				}
			}
		}

		// Transfers already received by the wallet.
		$head = null;
		for ( $page = 0; $page < self::MAX_HISTORY_PAGES; $page++ ) {
			$request = array(
				'action'  => 'account_history',
				'account' => $address,
				'count'   => '100',
				'raw'     => 'true',
			);

			if ( $head ) {
				$request['head'] = $head;
			}

			$history = call_user_func( $rpc, $request );

			if ( ! is_array( $history ) ) {
				return false;
			}

			// An account that was never opened has no history.
			if ( isset( $history['error'] ) || empty( $history['history'] ) || ! is_array( $history['history'] ) ) {
				break;
			}

			$older = false;
			foreach ( $history['history'] as $entry ) {
				$subtype = isset( $entry['subtype'] ) ? $entry['subtype'] : ( isset( $entry['type'] ) ? $entry['type'] : '' );

				if ( isset( $entry['local_timestamp'] ) && (int) $entry['local_timestamp'] > 0 && (int) $entry['local_timestamp'] < $not_before ) {
					$older = true;
				}

				if ( in_array( $subtype, array( 'receive', 'open' ), true ) && ! empty( $entry['link'] ) && self::clean_raw( isset( $entry['amount'] ) ? $entry['amount'] : '' ) === $raw ) {
					$candidates[] = strtoupper( $entry['link'] );
				}
			}

			if ( $older || empty( $history['previous'] ) ) {
				break;
			}

			$head = $history['previous'];
		}

		$exclude    = array_map( 'strtoupper', (array) $exclude );
		$candidates = array_values( array_diff( array_unique( $candidates ), $exclude ) );

		if ( empty( $candidates ) ) {
			return null;
		}

		$info = call_user_func(
			$rpc,
			array(
				'action'     => 'blocks_info',
				'hashes'     => $candidates,
				'json_block' => 'true',
			)
		);

		if ( ! is_array( $info ) || isset( $info['error'] ) || empty( $info['blocks'] ) || ! is_array( $info['blocks'] ) ) {
			return false;
		}

		foreach ( $info['blocks'] as $hash => $block ) {
			$hash = strtoupper( $hash );

			if ( ! in_array( $hash, $candidates, true ) ) {
				continue;
			}

			$to   = isset( $block['contents']['link_as_account'] ) ? self::normalize_address( $block['contents']['link_as_account'] ) : '';
			$time = isset( $block['local_timestamp'] ) ? (int) $block['local_timestamp'] : 0;

			if (
				isset( $block['subtype'] ) && 'send' === $block['subtype']
				&& isset( $block['confirmed'] ) && in_array( $block['confirmed'], array( true, 'true' ), true )
				&& self::clean_raw( isset( $block['amount'] ) ? $block['amount'] : '' ) === $raw
				&& $to === $address
				&& $time >= $not_before && $time <= $not_after
			) {
				return array( 'hash' => $hash );
			}
		}

		return null;
	}
}
