<?php
/**
 * Converts raw detector input into a safe, bounded Event.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Normalizer
 */
class Event_Normalizer {

	const MAX_VALUE      = 1000;
	const MAX_META_VALUE = 200;
	const MAX_META_KEYS  = 20;

	const SENSITIVE_KEY_PATTERN = '/pass(word|wd|phrase)?|secret|token|api[_-]?key|auth|cookie|nonce|salt|hash|private|credential|session/i';

	/**
	 * @param array  $raw      Detector input.
	 * @param string $detector Detector id (kept for Phase 0 observation counts).
	 * @return Event|null Null when input is unusable (never throws).
	 */
	public function normalize( array $raw, $detector = '' ) {
		$event_type  = isset( $raw['event_type'] ) ? strtolower( trim( (string) $raw['event_type'] ) ) : '';
		$object_type = isset( $raw['object_type'] ) ? sanitize_key( (string) $raw['object_type'] ) : '';
		$action      = isset( $raw['action'] ) ? sanitize_key( (string) $raw['action'] ) : '';

		if ( strlen( $event_type ) > 64 || ! preg_match( '/^[a-z][a-z0-9_]*\.[a-z0-9_]+\z/', $event_type ) ) {
			return null;
		}
		if ( '' === $object_type || '' === $action ) {
			return null;
		}

		$object_id = '';
		if ( isset( $raw['object_id'] ) && is_scalar( $raw['object_id'] ) ) {
			$object_id = $this->clean_string( (string) $raw['object_id'], 150 );
		}

		$confidence = isset( $raw['confidence'] ) ? strtolower( (string) $raw['confidence'] ) : 'high';
		if ( ! in_array( $confidence, array( 'high', 'medium', 'low' ), true ) ) {
			$confidence = 'high';
		}

		$source_confidence = isset( $raw['source_confidence'] ) ? strtolower( (string) $raw['source_confidence'] ) : 'medium';
		if ( ! in_array( $source_confidence, array( 'high', 'medium', 'low' ), true ) ) {
			$source_confidence = 'medium';
		}

		$user_id = null;
		if ( array_key_exists( 'user_id', $raw ) && null !== $raw['user_id'] && (int) $raw['user_id'] > 0 ) {
			$user_id = (int) $raw['user_id'];
		}

		if ( 'user.password_changed' === $event_type ) {
			$raw['before_value'] = null;
			$raw['after_value']  = null;
		} elseif ( 'user.email_changed' === $event_type ) {
			if ( isset( $raw['before_value'] ) && is_string( $raw['before_value'] ) && strpos( $raw['before_value'], '@' ) !== false ) {
				$raw['before_value'] = Settings_Catalog::mask_email( $raw['before_value'] );
			}
			if ( isset( $raw['after_value'] ) && is_string( $raw['after_value'] ) && strpos( $raw['after_value'], '@' ) !== false ) {
				$raw['after_value'] = Settings_Catalog::mask_email( $raw['after_value'] );
			}
		}

		return new Event(
			array(
				'event_uuid'        => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '',
				'blog_id'           => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
				'event_type'        => $event_type,
				'object_type'       => substr( $object_type, 0, 32 ),
				'object_id'         => $object_id,
				'object_name'       => $this->object_name( isset( $raw['object_name'] ) ? (string) $raw['object_name'] : '' ),
				'action'            => substr( $action, 0, 32 ),
				'user_id'           => $user_id,
				'source'            => isset( $raw['source'] ) ? (string) $raw['source'] : null,
				'source_confidence' => $source_confidence,
				'confidence'        => $confidence,
				'before_value'      => $this->normalize_value( isset( $raw['before_value'] ) ? $raw['before_value'] : null ),
				'after_value'       => $this->normalize_value( isset( $raw['after_value'] ) ? $raw['after_value'] : null ),
				'metadata'          => $this->normalize_metadata( isset( $raw['metadata'] ) ? $raw['metadata'] : array() ),
				'observed_by'       => '' === $detector ? array() : array( (string) $detector ),
				'timestamp'         => isset( $raw['timestamp'] ) ? (int) $raw['timestamp'] : time(),
			)
		);
	}

	/**
	 * Turns any value into bounded, readable, redacted text (never raw serialized data).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Internal recursion depth.
	 * @return string|null
	 */
	public function normalize_value( $value, $depth = 0 ) {
		if ( null === $value ) {
			return null;
		}
		if ( is_array( $value ) ) {
			return $this->clean_string( $this->flatten( $value, $depth ), self::MAX_VALUE );
		}
		return $this->clean_string( $this->scalar_to_string( $value ), self::MAX_VALUE );
	}

	/**
	 * Small, flat metadata map; sensitive keys redacted, sizes bounded.
	 *
	 * @param mixed $meta Metadata.
	 * @return array
	 */
	public function normalize_metadata( $meta ) {
		if ( ! is_array( $meta ) ) {
			return array();
		}
		$out = array();
		foreach ( $meta as $key => $value ) {
			if ( count( $out ) >= self::MAX_META_KEYS ) {
				$out['truncated'] = 'true';
				break;
			}
			$key = $this->clean_string( (string) $key, 64 );
			if ( '' === $key ) {
				continue;
			}
			if ( preg_match( self::SENSITIVE_KEY_PATTERN, $key ) ) {
				$out[ $key ] = '[redacted]';
				continue;
			}
			$out[ $key ] = is_array( $value )
				? $this->clean_string( $this->flatten( $value, 1 ), self::MAX_META_VALUE )
				: $this->clean_string( $this->scalar_to_string( $value ), self::MAX_META_VALUE );
		}
		return $out;
	}

	/**
	 * @param array $arr   Array.
	 * @param int   $depth Depth.
	 * @return string
	 */
	private function flatten( array $arr, $depth ) {
		if ( $depth >= 2 ) {
			return '[nested data]';
		}
		if ( ! $arr ) {
			return '';
		}
		$is_list = array_keys( $arr ) === range( 0, count( $arr ) - 1 );
		$parts   = array();
		foreach ( $arr as $key => $value ) {
			$label = $this->clean_string( (string) $key, 64 );
			if ( ! $is_list && preg_match( self::SENSITIVE_KEY_PATTERN, $label ) ) {
				$parts[] = $label . ': [redacted]';
				continue;
			}
			$text    = is_array( $value ) ? $this->flatten( $value, $depth + 1 ) : $this->scalar_to_string( $value );
			$parts[] = $is_list ? $text : $label . ': ' . $text;
		}
		return implode( $is_list ? ', ' : '; ', $parts );
	}

	/**
	 * @param mixed $value Scalar, object or null.
	 * @return string
	 */
	private function scalar_to_string( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		if ( is_object( $value ) ) {
			return method_exists( $value, '__toString' ) ? (string) $value : '[' . get_class( $value ) . ']';
		}
		return '';
	}

	/**
	 * Sanitizes and truncates safely (multibyte aware).
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	/**
	 * A name that was only markup/whitespace (e.g. a post titled "<script></script>") is stripped to nothing;
	 * show a placeholder instead of a blank row so the change is still visible.
	 *
	 * @param string $raw Raw name.
	 * @return string
	 */
	private function object_name( $raw ) {
		$name = $this->clean_string( $raw, 255 );
		return '' === $name && '' !== $raw ? '(unnamed)' : $name;
	}

	private function clean_string( $text, $max ) {
		$text = sanitize_text_field( $text );
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
		}
		return strlen( $text ) > $max ? substr( $text, 0, $max - 3 ) . '...' : $text;
	}
}
