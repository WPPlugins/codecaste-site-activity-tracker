<?php
/**
 * Form lifecycle events for Contact Form 7, WPForms and Fluent Forms
 * (Gravity Forms has its own integration).
 *
 * Contact Form 7 and WPForms store forms as custom post types, so created / updated /
 * trashed / restored / deleted are read from the post lifecycle. Contact Form 7 keeps its
 * settings in post meta, so its own save hooks are used as well to catch meta-only edits.
 * Fluent Forms uses its own tables and hooks (best effort, see docs/EVENTS.md).
 *
 * Form CONTENT and submissions are never read or stored: only that a form changed.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\Forms;

use SiteActivityTracker\Context;
use SiteActivityTracker\Detectors\Detector;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class Form_Plugins_Integration
 */
class Form_Plugins_Integration {

	/** Post type => form plugin name. */
	const POST_TYPES = array(
		'wpcf7_contact_form' => 'Contact Form 7',
		'wpforms'            => 'WPForms',
	);

	/** Two hooks report the same Contact Form 7 save; reports this close together are one change. */
	const PAIR_WINDOW_SECONDS = 2;

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;
	/** @var array post id => timestamp of the last "updated" report */
	private $recent_updates = array();

	/**
	 * @param Event_Manager $events  Event manager.
	 * @param Context       $context Request context.
	 * @param Environment   $env     Environment.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * @return bool
	 */
	public static function is_active() {
		return defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' )
			|| defined( 'WPFORMS_VERSION' ) || function_exists( 'wpforms' )
			|| defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'wp_after_insert_post', array( $this, 'on_post_saved' ), 10, 4 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_before_delete' ), 10, 2 );
		add_action( 'wpcf7_after_update', array( $this, 'on_cf7_updated' ), 10, 1 );

		foreach ( array( 'fluentform/inserted_new_form', 'fluentform_inserted_new_form' ) as $hook ) {
			add_action( $hook, array( $this, 'on_fluent_created' ), 10, 1 );
		}
		foreach ( array( 'fluentform/after_save_form_settings', 'fluentform_after_save_form_settings' ) as $hook ) {
			add_action( $hook, array( $this, 'on_fluent_updated' ), 10, 1 );
		}
		foreach ( array( 'fluentform/before_form_delete', 'fluentform_before_form_delete' ) as $hook ) {
			add_action( $hook, array( $this, 'on_fluent_deleted' ), 10, 1 );
		}
	}

	/**
	 * wp_after_insert_post( $post_id, $post, $update, $post_before ).
	 *
	 * @param int      $post_id     Post id.
	 * @param \WP_Post $post        Post.
	 * @param bool     $update      Whether this is an update.
	 * @param mixed    $post_before Post before the update (WP_Post) or null.
	 * @return void
	 */
	public function on_post_saved( $post_id, $post = null, $update = false, $post_before = null ) {
		$this->safely(
			function () use ( $post_id, $post, $update, $post_before ) {
				$type = $this->form_post_type( $post );
				if ( null === $type || in_array( $post->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
					return;
				}
				$id = Detector::to_id( $post_id );
				if ( $id <= 0 ) {
					return;
				}
				if ( ! $update ) {
					$this->record( 'form.created', 'created', $id, $this->post_title( $post ), self::POST_TYPES[ $type ] );
					return;
				}
				if ( ! is_object( $post_before ) || 'trash' === $post_before->post_status ) {
					return; // Restoring from the trash is reported by on_transition().
				}
				$changed = $post_before->post_title !== $post->post_title
					|| $post_before->post_content !== $post->post_content
					|| $post_before->post_status !== $post->post_status;
				if ( $changed ) {
					$this->record_update( $id, $this->post_title( $post ), self::POST_TYPES[ $type ] );
				}
			}
		);
	}

	/**
	 * wpcf7_after_update( $contact_form ): also fires for meta-only edits (mail, messages, additional settings).
	 *
	 * @param mixed $form Contact form object.
	 * @return void
	 */
	public function on_cf7_updated( $form = null ) {
		$this->safely(
			function () use ( $form ) {
				if ( ! is_object( $form ) || ! method_exists( $form, 'id' ) ) {
					return;
				}
				$id = Detector::to_id( $form->id() );
				if ( $id <= 0 ) {
					return;
				}
				$title = method_exists( $form, 'title' ) ? (string) $form->title() : '';
				$this->record_update( $id, $title, self::POST_TYPES['wpcf7_contact_form'] );
			}
		);
	}

	/**
	 * transition_post_status( $new_status, $old_status, $post ).
	 *
	 * @param string $new  New status.
	 * @param string $old  Old status.
	 * @param mixed  $post Post.
	 * @return void
	 */
	public function on_transition( $new, $old = '', $post = null ) {
		$this->safely(
			function () use ( $new, $old, $post ) {
				$type = $this->form_post_type( $post );
				if ( null === $type || $new === $old ) {
					return;
				}
				$id = Detector::to_id( $post->ID );
				if ( $id <= 0 ) {
					return;
				}
				if ( 'trash' === $new ) {
					$this->record( 'form.trashed', 'trashed', $id, $this->post_title( $post ), self::POST_TYPES[ $type ] );
				} elseif ( 'trash' === $old ) {
					$this->record( 'form.restored', 'restored', $id, $this->post_title( $post ), self::POST_TYPES[ $type ] );
				}
			}
		);
	}

	/**
	 * before_delete_post( $post_id, $post ): the title is still readable here.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    Post.
	 * @return void
	 */
	public function on_before_delete( $post_id, $post = null ) {
		$this->safely(
			function () use ( $post_id, $post ) {
				$type = $this->form_post_type( $post );
				$id   = Detector::to_id( $post_id );
				if ( null === $type || $id <= 0 ) {
					return;
				}
				$this->record( 'form.deleted', 'deleted', $id, $this->post_title( $post ), self::POST_TYPES[ $type ] );
			}
		);
	}

	/**
	 * @param mixed $form_id Fluent Forms form id.
	 * @return void
	 */
	public function on_fluent_created( $form_id ) {
		$this->fluent( 'form.created', 'created', $form_id );
	}

	/**
	 * @param mixed $form_id Fluent Forms form id.
	 * @return void
	 */
	public function on_fluent_updated( $form_id ) {
		$this->fluent( 'form.updated', 'updated', $form_id );
	}

	/**
	 * @param mixed $form_id Fluent Forms form id.
	 * @return void
	 */
	public function on_fluent_deleted( $form_id ) {
		$this->fluent( 'form.deleted', 'deleted', $form_id );
	}

	/**
	 * @param string $type    Event type.
	 * @param string $action  Action.
	 * @param mixed  $form_id Form id (an int, a digit string, or an object/array carrying "id").
	 * @return void
	 */
	private function fluent( $type, $action, $form_id ) {
		$this->safely(
			function () use ( $type, $action, $form_id ) {
				if ( is_object( $form_id ) && isset( $form_id->id ) ) {
					$form_id = $form_id->id;
				} elseif ( is_array( $form_id ) && isset( $form_id['id'] ) ) {
					$form_id = $form_id['id'];
				}
				$id = Detector::to_id( $form_id );
				if ( $id <= 0 ) {
					return;
				}
				$this->record( $type, $action, $id, $this->fluent_title( $id ), 'Fluent Forms' );
			}
		);
	}

	/**
	 * @param int $id Fluent Forms form id.
	 * @return string Title, or '' when it cannot be read (e.g. the row is already deleted).
	 */
	protected function fluent_title( $id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) {
			return '';
		}
		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One id lookup for a display title; the table name goes through the %i identifier placeholder (WordPress 6.2+).
		$title = $wpdb->get_var( $wpdb->prepare( 'SELECT title FROM %i WHERE id = %d', $table, $id ) );
		return is_string( $title ) ? $title : '';
	}

	/**
	 * @param mixed $post Candidate post.
	 * @return string|null Form post type, or null when this is not a form.
	 */
	private function form_post_type( $post ) {
		if ( ! is_object( $post ) || ! isset( $post->post_type, $post->post_status ) || ! is_string( $post->post_type ) ) {
			return null;
		}
		return isset( self::POST_TYPES[ $post->post_type ] ) ? $post->post_type : null;
	}

	/**
	 * @param mixed $post Post.
	 * @return string
	 */
	private function post_title( $post ) {
		return is_object( $post ) && isset( $post->post_title ) && is_string( $post->post_title ) ? $post->post_title : '';
	}

	/**
	 * Records one "updated" for the pair of hooks that report the same Contact Form 7 save.
	 *
	 * @param int    $id     Form id.
	 * @param string $title  Title.
	 * @param string $plugin Form plugin name.
	 * @return void
	 */
	private function record_update( $id, $title, $plugin ) {
		$now = time();
		if ( isset( $this->recent_updates[ $id ] ) && ( $now - $this->recent_updates[ $id ] ) <= self::PAIR_WINDOW_SECONDS ) {
			return;
		}
		$this->recent_updates[ $id ] = $now;
		$this->record( 'form.updated', 'updated', $id, $title, $plugin );
	}

	/**
	 * @param string $type   Event type.
	 * @param string $action Action.
	 * @param int    $id     Form id.
	 * @param string $title  Title.
	 * @param string $plugin Form plugin name.
	 * @return void
	 */
	private function record( $type, $action, $id, $title, $plugin ) {
		$this->events->record(
			array(
				'event_type'  => $type,
				'object_type' => 'form',
				'object_id'   => (string) $id,
				'object_name' => '' !== $title ? $title : 'Form #' . $id,
				'action'      => $action,
				'metadata'    => array( 'form_plugin' => $plugin ),
			),
			'form_plugins_integration'
		);
	}

	/**
	 * A broken integration must never break the request that triggered the hook.
	 *
	 * @param callable $fn Work to do.
	 * @return void
	 */
	private function safely( $fn ) {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			do_action( 'site_activity_tracker_error', $e );
		}
	}
}
