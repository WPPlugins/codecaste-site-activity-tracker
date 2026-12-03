<?php
/**
 * Maps what a person says is wrong ("customers can't check out", "emails stopped") to the
 * kinds of change most likely to be involved, so Incident Investigation can rank those first.
 *
 * Deterministic keyword rules, no guessing: a match only changes the ORDER of results and
 * the stated reason; it never hides an event.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Symptom_Matcher
 */
class Symptom_Matcher {

	/**
	 * id => label, words (problem description), types (event-type prefixes that directly
	 * relate), hints (substrings of the event name / object id that relate).
	 *
	 * @return array[]
	 */
	public static function definitions() {
		return array(
			'store'      => array(
				'label' => 'checkout and store',
				'words' => array( 'checkout', 'cart', 'payment', 'pay', 'order', 'shop', 'store', 'product', 'price', 'woocommerce', 'stripe', 'paypal' ),
				'types' => array( 'woocommerce.' ),
				'hints' => array( 'woocommerce', 'stripe', 'paypal', 'payment', 'checkout', 'shipping' ),
			),
			'access'     => array(
				'label' => 'login and permissions',
				'words' => array( 'login', 'log in', 'logout', 'password', 'locked out', 'access', 'permission', 'role', 'admin', '2fa', 'two factor' ),
				'types' => array( 'user.', 'security.' ),
				'hints' => array( 'login', 'security', 'two factor', '2fa', 'captcha', 'limit login' ),
			),
			'speed'      => array(
				'label' => 'speed and performance',
				'words' => array( 'slow', 'speed', 'performance', 'loading', 'timeout', 'lag', 'heavy', 'pagespeed' ),
				'types' => array( 'core.', 'plugin.', 'theme.', 'environment.' ),
				'hints' => array( 'cache', 'optimi', 'speed', 'cdn', 'image' ),
			),
			'layout'     => array(
				'label' => 'layout and design',
				'words' => array( 'layout', 'design', 'looks', 'style', 'css', 'display', 'mobile', 'responsive', 'font', 'colour', 'color', 'header', 'footer', 'sidebar' ),
				'types' => array( 'theme.', 'widget.', 'customizer.', 'site_editor.', 'elementor.' ),
				'hints' => array( 'elementor', 'builder', 'theme', 'template', 'divi', 'beaver' ),
			),
			'navigation' => array(
				'label' => 'menus and links',
				'words' => array( 'menu', 'navigation', 'nav', 'link', '404', 'redirect', 'url', 'page not found' ),
				'types' => array( 'menu.' ),
				'hints' => array( 'permalink', 'siteurl', 'home', 'redirect', 'menu' ),
			),
			'forms'      => array(
				'label' => 'forms and email',
				'words' => array( 'email', 'mail', 'form', 'contact', 'enquiry', 'inquiry', 'submission', 'smtp', 'newsletter', 'notification' ),
				'types' => array( 'form.', 'gravityforms.' ),
				'hints' => array( 'smtp', 'mail', 'form', 'admin_email', 'contact' ),
			),
			'seo'        => array(
				'label' => 'search visibility (SEO)',
				'words' => array( 'seo', 'google', 'search', 'index', 'indexed', 'ranking', 'sitemap', 'traffic', 'noindex' ),
				'types' => array( 'seo.', 'yoast.' ),
				'hints' => array( 'search engine', 'blog_public', 'seo', 'yoast', 'rank math', 'permalink', 'robots' ),
			),
			'errors'     => array(
				'label' => 'errors and crashes',
				'words' => array( 'error', 'fatal', 'white screen', 'blank', '500', 'critical', 'crash', 'broken', 'php', 'down' ),
				'types' => array( 'environment.', 'plugin.', 'core.', 'theme.', 'file.' ),
				'hints' => array( 'php' ),
			),
		);
	}

	/**
	 * @param string $description Problem description.
	 * @return array[] Matching definitions, keyed by id (empty when nothing is recognised).
	 */
	public static function detect( $description ) {
		$text = strtolower( trim( (string) $description ) );
		if ( '' === $text ) {
			return array();
		}
		$found = array();
		foreach ( self::definitions() as $id => $def ) {
			foreach ( $def['words'] as $word ) {
				if ( 1 === preg_match( '/\b' . preg_quote( $word, '/' ) . '(?:s|es|ed|ing)?\b/', $text ) ) {
					$found[ $id ] = $def;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * @param array[] $symptoms Result of detect().
	 * @param array   $event    Event row (event_type, object_name, object_id).
	 * @return array|null array( 'label' => string, 'direct' => bool ) for the best match, or null.
	 */
	public static function match_event( array $symptoms, array $event ) {
		$type = isset( $event['event_type'] ) ? strtolower( (string) $event['event_type'] ) : '';
		$text = strtolower( ( isset( $event['object_name'] ) ? (string) $event['object_name'] : '' ) . ' ' . ( isset( $event['object_id'] ) ? (string) $event['object_id'] : '' ) );

		$hint_match = null;
		foreach ( $symptoms as $def ) {
			foreach ( $def['types'] as $prefix ) {
				if ( 0 === strpos( $type, $prefix ) ) {
					return array( 'label' => $def['label'], 'direct' => true );
				}
			}
			if ( null === $hint_match ) {
				foreach ( $def['hints'] as $hint ) {
					if ( '' !== $text && false !== strpos( $text, $hint ) ) {
						$hint_match = array( 'label' => $def['label'], 'direct' => false );
						break;
					}
				}
			}
		}
		return $hint_match;
	}
}
