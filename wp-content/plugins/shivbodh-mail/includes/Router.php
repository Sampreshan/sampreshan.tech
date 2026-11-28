<?php
/**
 * Smart routing: conditional rules that pick a connection for an email.
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Rules are evaluated in order; the first enabled matching rule decides the
 * connection. Without a match the default chain (primary + backups) is used.
 */
final class Router {

	/**
	 * Fields a condition can test.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'tag'             => __( 'Email type (e.g. woocommerce:new_order)', 'shivbodh-mail' ),
			'source'          => __( 'Sent by (plugin:slug, theme:slug, wordpress)', 'shivbodh-mail' ),
			'to'              => __( 'Any recipient address', 'shivbodh-mail' ),
			'to_domain'       => __( 'Any recipient domain', 'shivbodh-mail' ),
			'from'            => __( 'From address', 'shivbodh-mail' ),
			'subject'         => __( 'Subject', 'shivbodh-mail' ),
			'header'          => __( 'Header ("Name: value")', 'shivbodh-mail' ),
			'has_attachments' => __( 'Has attachments (yes / no)', 'shivbodh-mail' ),
			'recipients'      => __( 'Number of recipients', 'shivbodh-mail' ),
		);
	}

	/**
	 * Operators.
	 *
	 * @return array
	 */
	public static function operators() {
		return array(
			'equals'       => __( 'is', 'shivbodh-mail' ),
			'not_equals'   => __( 'is not', 'shivbodh-mail' ),
			'contains'     => __( 'contains', 'shivbodh-mail' ),
			'not_contains' => __( 'does not contain', 'shivbodh-mail' ),
			'starts_with'  => __( 'starts with', 'shivbodh-mail' ),
			'ends_with'    => __( 'ends with', 'shivbodh-mail' ),
			'in'           => __( 'is one of (comma separated)', 'shivbodh-mail' ),
			'not_in'       => __( 'is none of (comma separated)', 'shivbodh-mail' ),
			'regex'        => __( 'matches pattern (regular expression)', 'shivbodh-mail' ),
			'gt'           => __( 'greater than', 'shivbodh-mail' ),
			'lt'           => __( 'less than', 'shivbodh-mail' ),
		);
	}

	/**
	 * Delivery chain for a message.
	 *
	 * @param Message $message Message.
	 * @param array   $ctx     Context.
	 *
	 * @return array chain (Connection[]), rule (matched rule name or '')
	 */
	public static function chain( Message $message, array $ctx ) {
		// A forced connection (test email, resend through X) is used alone.
		if ( ! empty( $ctx['connection'] ) ) {
			$forced = Connections::get( (string) $ctx['connection'] );
			if ( $forced ) {
				return array(
					'chain' => array( $forced ),
					'rule'  => '',
				);
			}
		}

		$default = Connections::default_chain();

		foreach ( (array) Settings::get( 'routing', array() ) as $rule ) {
			if ( empty( $rule['enabled'] ) || empty( $rule['connection'] ) ) {
				continue;
			}

			$target = Connections::get( (string) $rule['connection'] );
			if ( ! $target || ! $target->enabled ) {
				continue;
			}

			if ( ! self::matches( $rule, $message, $ctx ) ) {
				continue;
			}

			$chain = array( $target );
			if ( ! isset( $rule['use_backups'] ) || $rule['use_backups'] ) {
				$chain = array_merge( $chain, $default );
			}

			return array(
				'chain' => Connections::unique( $chain ),
				'rule'  => isset( $rule['name'] ) ? (string) $rule['name'] : '',
			);
		}

		return array(
			'chain' => $default,
			'rule'  => '',
		);
	}

	/**
	 * Does a rule match?
	 *
	 * @param array   $rule    Rule.
	 * @param Message $message Message.
	 * @param array   $ctx     Context.
	 *
	 * @return bool
	 */
	public static function matches( array $rule, Message $message, array $ctx ) {
		$conditions = isset( $rule['conditions'] ) ? (array) $rule['conditions'] : array();

		if ( ! $conditions ) {
			return false;
		}

		$any = isset( $rule['match'] ) && 'any' === $rule['match'];

		foreach ( $conditions as $condition ) {
			$ok = self::condition( (array) $condition, $message, $ctx );

			if ( $any && $ok ) {
				return true;
			}
			if ( ! $any && ! $ok ) {
				return false;
			}
		}

		return ! $any;
	}

	/**
	 * Evaluate one condition.
	 *
	 * @param array   $condition field, op, value.
	 * @param Message $message   Message.
	 * @param array   $ctx       Context.
	 *
	 * @return bool
	 */
	private static function condition( array $condition, Message $message, array $ctx ) {
		$field = isset( $condition['field'] ) ? (string) $condition['field'] : '';
		$op    = isset( $condition['op'] ) ? (string) $condition['op'] : 'equals';
		$value = isset( $condition['value'] ) ? trim( (string) $condition['value'] ) : '';

		switch ( $field ) {
			case 'tag':
				$values = array( isset( $ctx['tag'] ) ? (string) $ctx['tag'] : '' );
				break;
			case 'source':
				$values = array( isset( $ctx['source'] ) ? (string) $ctx['source'] : '' );
				break;
			case 'to':
				$values = $message->recipients();
				break;
			case 'to_domain':
				$values = $message->recipient_domains();
				break;
			case 'from':
				$values = array( $message->from_email );
				break;
			case 'subject':
				$values = array( $message->subject );
				break;
			case 'header':
				$parts  = explode( ':', $value, 2 );
				$header = $message->header( trim( $parts[0] ) );
				if ( null === $header ) {
					return in_array( $op, array( 'not_equals', 'not_contains', 'not_in' ), true );
				}
				$values = array( $header );
				$value  = isset( $parts[1] ) ? trim( $parts[1] ) : '';
				break;
			case 'has_attachments':
				$has = (bool) $message->attachments;
				$yes = in_array( strtolower( $value ), array( 'yes', '1', 'true', 'haan' ), true );

				return 'not_equals' === $op ? $has !== $yes : $has === $yes;
			case 'recipients':
				$values = array( (string) count( $message->recipients() ) );
				break;
			default:
				return false;
		}

		$negative = in_array( $op, array( 'not_equals', 'not_contains', 'not_in' ), true );

		foreach ( $values as $subject ) {
			$hit = self::test( $op, (string) $subject, $value );

			// Positive operators: any value may match. Negative: every value must pass.
			if ( ! $negative && $hit ) {
				return true;
			}
			if ( $negative && ! $hit ) {
				return false;
			}
		}

		return $negative;
	}

	/**
	 * Apply an operator.
	 *
	 * @param string $op      Operator.
	 * @param string $subject Tested value.
	 * @param string $value   Rule value.
	 *
	 * @return bool
	 */
	private static function test( $op, $subject, $value ) {
		$s = strtolower( $subject );
		$v = strtolower( $value );

		switch ( $op ) {
			case 'equals':
				return $s === $v;
			case 'not_equals':
				return $s !== $v;
			case 'contains':
				return '' !== $v && false !== strpos( $s, $v );
			case 'not_contains':
				return '' === $v || false === strpos( $s, $v );
			case 'starts_with':
				return '' !== $v && 0 === strpos( $s, $v );
			case 'ends_with':
				return '' !== $v && substr( $s, -strlen( $v ) ) === $v;
			case 'in':
				return in_array( $s, self::list_values( $v ), true );
			case 'not_in':
				return ! in_array( $s, self::list_values( $v ), true );
			case 'regex':
				return self::valid_regex( $value ) && 1 === preg_match( self::regex( $value ), $subject );
			case 'gt':
				return is_numeric( $subject ) && is_numeric( $value ) && (float) $subject > (float) $value;
			case 'lt':
				return is_numeric( $subject ) && is_numeric( $value ) && (float) $subject < (float) $value;
		}

		return false;
	}

	/**
	 * Comma separated values.
	 *
	 * @param string $value Value.
	 *
	 * @return string[]
	 */
	private static function list_values( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
	}

	/**
	 * Delimited, case-insensitive pattern.
	 *
	 * @param string $pattern User pattern.
	 *
	 * @return string
	 */
	private static function regex( $pattern ) {
		return '~' . str_replace( '~', '\~', $pattern ) . '~iu';
	}

	/**
	 * Is a user pattern valid?
	 *
	 * @param string $pattern Pattern.
	 *
	 * @return bool
	 */
	public static function valid_regex( $pattern ) {
		if ( '' === $pattern || strlen( $pattern ) > 300 ) {
			return false;
		}

		return false !== @preg_match( self::regex( $pattern ), '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
