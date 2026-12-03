<?php
/**
 * Modular WooCommerce Change Detector.
 *
 * Monitors product creation, updates, price changes, stock changes, and deletion.
 * Only loaded when WooCommerce is active.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\WooCommerce;

use SiteActivityTracker\Event_Manager;
use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Class WooCommerce_Integration
 */
class WooCommerce_Integration {

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;

	/**
	 * @param Event_Manager $events  Event manager.
	 * @param Context       $context Context.
	 * @param Environment   $env     Environment.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * Checks if WooCommerce is active before registering hooks.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'WooCommerce' ) || defined( 'WC_PLUGIN_FILE' );
	}

	/**
	 * Registers WooCommerce lifecycle hooks.
	 *
	 * @return void
	 */
	/** @var array Map of product ID to pre-save regular price. */
	private $pre_prices = array();

	/**
	 * Registers WooCommerce lifecycle hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}

		add_action( 'woocommerce_new_product', array( $this, 'on_new_product' ), 10, 2 );
		add_action( 'woocommerce_before_product_object_save', array( $this, 'on_before_product_save' ), 10, 2 );
		add_action( 'woocommerce_update_product', array( $this, 'on_update_product' ), 10, 2 );
		add_action( 'woocommerce_delete_product', array( $this, 'on_delete_product' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'on_stock_change' ), 10, 1 );
	}

	/**
	 * Captures the original regular price before changes are committed to DB.
	 *
	 * @param \WC_Product $product Product instance.
	 * @param mixed       $data_store Data store.
	 * @return void
	 */
	public function on_before_product_save( $product, $data_store = null ) {
		try {
			unset( $data_store );
			if ( ! $product || ! method_exists( $product, 'get_id' ) ) {
				return;
			}
			$id = (int) $product->get_id();
			if ( $id <= 0 ) {
				return;
			}
			// Read current price from database before save commits
			$stored = get_post_meta( $id, '_regular_price', true );
			if ( '' !== $stored && false !== $stored ) {
				$this->pre_prices[ $id ] = (string) $stored;
			} elseif ( method_exists( $product, 'get_data' ) ) {
				$data = $product->get_data();
				if ( isset( $data['regular_price'] ) && '' !== $data['regular_price'] ) {
					$this->pre_prices[ $id ] = (string) $data['regular_price'];
				}
			}
		} catch ( \Throwable $e ) {
			// Suppress
		}
	}

	/**
	 * Product created hook.
	 *
	 * @param int        $product_id Product ID.
	 * @param \WC_Product $product    Product instance.
	 * @return void
	 */
	public function on_new_product( $product_id, $product = null ) {
		try {
			$title = $product && method_exists( $product, 'get_name' ) ? $product->get_name() : get_the_title( $product_id );
			$this->events->record(
				array(
					'event_type'   => 'woocommerce.product_created',
					'object_type'  => 'woocommerce_product',
					'object_id'    => (string) $product_id,
					'object_name'  => (string) $title,
					'action'       => 'created',
					'after_value'  => $product && method_exists( $product, 'get_price' ) ? (string) $product->get_price() : '',
				),
				'woocommerce'
			);
		} catch ( \Throwable $e ) {
			// Suppress errors to satisfy spec section 50
		}
	}

	/**
	 * Product update & price change hook.
	 *
	 * @param int        $product_id Product ID.
	 * @param \WC_Product $product    Product instance.
	 * @return void
	 */
	public function on_update_product( $product_id, $product = null ) {
		try {
			if ( ! $product || ! method_exists( $product, 'get_name' ) ) {
				return;
			}

			$title     = $product->get_name();
			$new_price = method_exists( $product, 'get_regular_price' ) ? (string) $product->get_regular_price() : '';
			$old_price = isset( $this->pre_prices[ $product_id ] ) ? $this->pre_prices[ $product_id ] : null;
			unset( $this->pre_prices[ $product_id ] );

			// Fallback: check WC_Data changes map if pre-save hook was bypassed
			if ( null === $old_price && method_exists( $product, 'get_changes' ) && method_exists( $product, 'get_data' ) ) {
				$changes = $product->get_changes();
				$data    = $product->get_data();
				if ( isset( $changes['regular_price'], $data['regular_price'] ) ) {
					$old_price = (string) $data['regular_price'];
				}
			}
			if ( null === $old_price ) {
				$old_price = (string) get_post_meta( $product_id, '_regular_price', true );
			}

			if ( '' !== $old_price && '' !== $new_price && (string) $old_price !== (string) $new_price ) {
				$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$';
				$this->events->record(
					array(
						'event_type'   => 'woocommerce.price_changed',
						'object_type'  => 'woocommerce_product',
						'object_id'    => (string) $product_id,
						'object_name'  => (string) $title,
						'action'       => 'price_changed',
						'before_value' => $symbol . $old_price,
						'after_value'  => $symbol . $new_price,
					),
					'woocommerce'
				);
				return;
			}

			$this->events->record(
				array(
					'event_type'   => 'woocommerce.product_updated',
					'object_type'  => 'woocommerce_product',
					'object_id'    => (string) $product_id,
					'object_name'  => (string) $title,
					'action'       => 'updated',
				),
				'woocommerce'
			);
		} catch ( \Throwable $e ) {
			// Suppress error
		}
	}

	/**
	 * Product deletion hook.
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	public function on_delete_product( $product_id ) {
		try {
			$title = get_the_title( $product_id ) ?: 'Product #' . $product_id;
			$this->events->record(
				array(
					'event_type'  => 'woocommerce.product_deleted',
					'object_type' => 'woocommerce_product',
					'object_id'   => (string) $product_id,
					'object_name' => (string) $title,
					'action'      => 'deleted',
				),
				'woocommerce'
			);
		} catch ( \Throwable $e ) {
			// Suppress error
		}
	}

	/**
	 * Product stock quantity change hook.
	 *
	 * @param \WC_Product $product Product instance.
	 * @return void
	 */
	public function on_stock_change( $product ) {
		try {
			if ( ! $product || ! method_exists( $product, 'get_id' ) ) {
				return;
			}
			$stock = method_exists( $product, 'get_stock_quantity' ) ? (string) $product->get_stock_quantity() : '';
			$this->events->record(
				array(
					'event_type'   => 'woocommerce.stock_changed',
					'object_type'  => 'woocommerce_product',
					'object_id'    => (string) $product->get_id(),
					'object_name'  => (string) $product->get_name(),
					'action'       => 'stock_changed',
					'after_value'  => 'Stock: ' . $stock,
				),
				'woocommerce'
			);
		} catch ( \Throwable $e ) {
			// Suppress error
		}
	}

	/**
	 * Quick edit save callback.
	 *
	 * @param \WC_Product $product Product instance.
	 * @return void
	 */
	public function on_quick_edit_save( $product ) {
		if ( $product && method_exists( $product, 'get_id' ) ) {
			$this->on_update_product( $product->get_id(), $product );
		}
	}
}
