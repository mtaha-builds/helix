<?php
/**
 * Pure invoice maths and status rules (no WordPress calls, unit-tested).
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * Money is stored in integer minor units (cents). Quantities have two decimals.
 * Order: line totals → subtotal → discount → tax on the discounted amount → total.
 */
final class Calc {

	/**
	 * Invoice statuses.
	 */
	const STATUSES = array( 'draft', 'sent', 'paid', 'overdue', 'void' );

	/**
	 * Currencies with no minor unit.
	 */
	const ZERO_DECIMAL = array( 'JPY', 'KRW', 'VND', 'CLP', 'ISK', 'HUF', 'UGX', 'XAF', 'XOF' );

	/**
	 * Minor units per major unit for a currency.
	 *
	 * @param string $currency ISO 4217 code.
	 * @return int
	 */
	public static function factor( $currency ) {
		return in_array( strtoupper( (string) $currency ), self::ZERO_DECIMAL, true ) ? 1 : 100;
	}

	/**
	 * Major (decimal string or number) to minor units.
	 *
	 * @param mixed  $value    Value like "12.50".
	 * @param string $currency Currency.
	 * @return int
	 */
	public static function to_minor( $value, $currency = 'USD' ) {
		$value = is_string( $value ) ? str_replace( array( ',', ' ' ), '', $value ) : $value;
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		return (int) round( (float) $value * self::factor( $currency ) );
	}

	/**
	 * Minor units to a major float.
	 *
	 * @param int    $minor    Minor.
	 * @param string $currency Currency.
	 * @return float
	 */
	public static function to_major( $minor, $currency = 'USD' ) {
		return (int) $minor / self::factor( $currency );
	}

	/**
	 * Plain formatted amount, e.g. "USD 1,250.00".
	 *
	 * @param int    $minor    Minor.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function format( $minor, $currency = 'USD' ) {
		$dec = 1 === self::factor( $currency ) ? 0 : 2;
		$neg = (int) $minor < 0 ? '-' : '';
		return $neg . strtoupper( (string) $currency ) . ' ' . number_format( abs( self::to_major( $minor, $currency ) ), $dec, '.', ',' );
	}

	/**
	 * Line total (quantity × unit), rounded half away from zero.
	 *
	 * @param float $quantity Quantity.
	 * @param int   $unit     Unit amount (minor).
	 * @return int
	 */
	public static function line_total( $quantity, $unit ) {
		return (int) round( round( (float) $quantity, 2 ) * (int) $unit );
	}

	/**
	 * Totals for an invoice.
	 *
	 * @param array  $items          [ [ quantity, unit_amount ] ].
	 * @param float  $tax_rate       Percent (0–100).
	 * @param string $discount_type  none | percent | amount.
	 * @param int    $discount_value Percent × 100 (basis points) for percent, minor units for amount.
	 * @param int    $paid           Paid so far (minor).
	 * @return array { subtotal, discount_total, tax_total, total, paid_total, balance }
	 */
	public static function totals( array $items, $tax_rate, $discount_type, $discount_value, $paid = 0 ) {
		$subtotal = 0;
		foreach ( $items as $item ) {
			$q         = isset( $item['quantity'] ) ? (float) $item['quantity'] : 1;
			$u         = isset( $item['unit_amount'] ) ? (int) $item['unit_amount'] : 0;
			$subtotal += self::line_total( $q, $u );
		}
		$discount = 0;
		if ( 'percent' === $discount_type ) {
			$bp       = max( 0, min( 10000, (int) $discount_value ) );
			$discount = (int) round( $subtotal * $bp / 10000 );
		} elseif ( 'amount' === $discount_type ) {
			$discount = max( 0, (int) $discount_value );
		}
		$discount = min( max( 0, $subtotal ), $discount );
		$taxable  = $subtotal - $discount;
		$rate     = max( 0.0, min( 100.0, (float) $tax_rate ) );
		$tax      = $taxable > 0 ? (int) round( $taxable * $rate / 100 ) : 0;
		$total    = $taxable + $tax;
		$paid     = max( 0, (int) $paid );
		return array(
			'subtotal'       => $subtotal,
			'discount_total' => $discount,
			'tax_total'      => $tax,
			'total'          => $total,
			'paid_total'     => $paid,
			'balance'        => $total - $paid,
		);
	}

	/**
	 * Effective status of an invoice from its stored state.
	 *
	 * @param string $stored Stored status.
	 * @param int    $total  Total (minor).
	 * @param int    $paid   Paid (minor).
	 * @param string $due    Due date Y-m-d ('' = none).
	 * @param string $today  Today Y-m-d (site timezone).
	 * @return string
	 */
	public static function status( $stored, $total, $paid, $due, $today ) {
		if ( 'void' === $stored || 'draft' === $stored ) {
			return $stored;
		}
		if ( (int) $total > 0 && (int) $paid >= (int) $total ) {
			return 'paid';
		}
		if ( (int) $total <= 0 ) {
			return 'paid'; // Nothing is owed on a zero invoice.
		}
		if ( '' !== (string) $due && strcmp( (string) $due, (string) $today ) < 0 ) {
			return 'overdue';
		}
		return 'sent';
	}

	/**
	 * Whether a status change by hand is allowed.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @return bool
	 */
	public static function can_transition( $from, $to ) {
		$map = array(
			'draft'   => array( 'sent', 'void' ),
			'sent'    => array( 'paid', 'void', 'draft' ),
			'overdue' => array( 'paid', 'void', 'sent' ),
			'paid'    => array(),
			'void'    => array(),
		);
		return isset( $map[ $from ] ) && in_array( $to, $map[ $from ], true );
	}

	/**
	 * Invoice number from prefix, sequence and padding.
	 *
	 * @param string $prefix  Prefix (tokens {Y} {m} allowed).
	 * @param int    $seq     Sequence.
	 * @param int    $padding Zero padding (1–8).
	 * @param int    $time    Timestamp for tokens.
	 * @return string
	 */
	public static function number( $prefix, $seq, $padding, $time ) {
		$prefix  = str_replace( array( '{Y}', '{m}' ), array( gmdate( 'Y', (int) $time ), gmdate( 'm', (int) $time ) ), (string) $prefix );
		$padding = max( 1, min( 8, (int) $padding ) );
		return $prefix . str_pad( (string) max( 1, (int) $seq ), $padding, '0', STR_PAD_LEFT );
	}

	/**
	 * Next date for a recurring plan.
	 *
	 * @param string $date     Y-m-d.
	 * @param string $interval month | year.
	 * @return string Y-m-d.
	 */
	public static function next_date( $date, $interval ) {
		$parts = array_map( 'intval', explode( '-', (string) $date ) );
		if ( 3 !== count( $parts ) || ! checkdate( $parts[1], $parts[2], $parts[0] ) ) {
			return (string) $date;
		}
		list( $y, $m, $d ) = $parts;
		if ( 'year' === $interval ) {
			++$y;
		} else {
			++$m;
			if ( $m > 12 ) {
				$m = 1;
				++$y;
			}
		}
		$last = (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) );
		return sprintf( '%04d-%02d-%02d', $y, $m, min( $d, $last ) );
	}

	/**
	 * Valid Y-m-d or ''.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	public static function date( $date ) {
		$date = substr( trim( (string) $date ), 0, 10 );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $date : '';
	}

	/**
	 * Valid ISO 4217-ish currency code (3 uppercase letters) or fallback.
	 *
	 * @param string $code     Code.
	 * @param string $fallback Fallback.
	 * @return string
	 */
	public static function currency( $code, $fallback = 'USD' ) {
		$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $code ) );
		return 3 === strlen( $code ) ? $code : $fallback;
	}
}
