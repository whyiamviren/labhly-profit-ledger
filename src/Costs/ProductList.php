<?php
/**
 * Cost column and Quick Edit field on the WooCommerce Products list.
 *
 * @package Labhly
 */

namespace Labhly\Costs;

use Labhly\Finance\Decimal;
use Labhly\Security\Capabilities as Caps;

defined( 'ABSPATH' ) || exit;

final class ProductList {

	public static function register(): void {
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'columns' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'woocommerce_product_quick_edit_end', array( __CLASS__, 'quick_edit_field' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( __CLASS__, 'quick_edit_save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function columns( $cols ) {
		if ( ! current_user_can( Caps::COSTS ) || ! is_array( $cols ) ) {
			return $cols;
		}
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'price' === $k ) {
				$out['labhly_cost'] = __( 'Cost', 'labhly-profit-ledger' );
			}
		}
		if ( ! isset( $out['labhly_cost'] ) ) {
			$out['labhly_cost'] = __( 'Cost', 'labhly-profit-ledger' );
		}
		return $out;
	}

	public static function column( $column, $post_id ): void {
		if ( 'labhly_cost' !== $column || ! current_user_can( Caps::COSTS ) ) {
			return;
		}
		$p = wc_get_product( $post_id );
		if ( ! $p ) {
			return;
		}
		$cur = CostService::current( $p );
		$raw = null === $cur['cost'] ? '' : self::plain( $cur['cost'] );
		echo '<div class="hidden" id="labhly_inline_' . esc_attr( $p->get_id() ) . '" data-cost="' . esc_attr( '' === $raw ? '' : wc_format_localized_price( $raw ) ) . '"></div>';

		if ( $p->is_type( 'variable' ) ) {
			$total   = 0;
			$missing = 0;
			foreach ( $p->get_children() as $vid ) {
				$v = wc_get_product( $vid );
				if ( ! $v ) {
					continue;
				}
				$total++;
				$vc = CostService::current( $v );
				if ( 'missing' === $vc['state'] && ! ( null !== $cur['cost'] && 'yes' === $p->get_meta( CostService::META_INHERIT ) ) ) {
					$missing++;
				}
			}
			if ( ! $total ) {
				echo '<span class="na">&ndash;</span>';
				return;
			}
			$link = add_query_arg( array( 'page' => 'labhly-costs', 's' => $p->get_name() ), admin_url( 'admin.php' ) );
			if ( $missing ) {
				/* translators: 1: variations without cost, 2: all variations */
				echo '<a class="labhly-cost-missing" href="' . esc_url( $link ) . '">' . esc_html( sprintf( __( '%1$d of %2$d variations missing', 'labhly-profit-ledger' ), $missing, $total ) ) . '</a>';
			} else {
				/* translators: %d: number of variations */
				echo '<a href="' . esc_url( $link ) . '">' . esc_html( sprintf( _n( '%d variation, all costed', 'All %d variations costed', $total, 'labhly-profit-ledger' ), $total ) ) . '</a>';
			}
			return;
		}

		if ( 'missing' === $cur['state'] ) {
			echo '<span class="labhly-cost-missing">' . esc_html__( 'Missing', 'labhly-profit-ledger' ) . '</span>';
			return;
		}
		echo wp_kses_post( wc_price( $cur['cost'] ) );
		$price = $p->get_price();
		if ( '' !== $price && Decimal::of( $price )->is_positive() ) {
			$margin = Decimal::of( $price )->sub( $cur['cost'] )->mul( 100 )->div( $price );
			$cls    = $margin->is_negative() ? ' labhly-cost-neg' : '';
			/* translators: %s: margin percentage */
			echo '<br><small class="labhly-cost-margin' . esc_attr( $cls ) . '">' . esc_html( sprintf( __( '%s margin', 'labhly-profit-ledger' ), wc_format_localized_decimal( $margin->round( 1 ) ) . '%' ) ) . '</small>';
		}
	}

	private static function plain( string $v ): string {
		return false !== strpos( $v, '.' ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v;
	}

	public static function quick_edit_field(): void {
		if ( ! current_user_can( Caps::COSTS ) ) {
			return;
		}
		echo '<br class="clear"><label class="alignleft labhly-qe"><span class="title">' . esc_html__( 'Cost', 'labhly-profit-ledger' ) . '</span><span class="input-text-wrap"><input type="text" name="labhly_qe_cost" class="text wc_input_price" inputmode="decimal" placeholder="' . esc_attr__( 'unknown', 'labhly-profit-ledger' ) . '" value=""></span></label><input type="hidden" name="labhly_qe_loaded" value="">';
	}

	/**
	 * Saves the Quick Edit cost. WooCommerce's own Quick Edit nonce is verified here
	 * as well. Nothing is saved unless the script filled the field in, so a failed
	 * script can never clear an existing cost.
	 */
	public static function quick_edit_save( $product ): void {
		if ( ! $product instanceof \WC_Product || ! current_user_can( Caps::COSTS ) ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce_quick_edit_nonce'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_quick_edit_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_quick_edit_nonce' ) ) {
			return;
		}
		if ( empty( $_POST['labhly_qe_loaded'] ) || ! isset( $_POST['labhly_qe_cost'] ) ) {
			return;
		}
		$parsed = CostService::parse_input( sanitize_text_field( wp_unslash( $_POST['labhly_qe_cost'] ) ) );
		if ( ! is_wp_error( $parsed ) ) {
			CostService::set( $product, $parsed, 'quick_edit', true );
		}
	}

	public static function assets( $hook ): void {
		if ( 'edit.php' !== $hook || ! current_user_can( Caps::COSTS ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script( 'labhly-products-list', LABHLY_URL . 'assets/products-list.js', array( 'jquery', 'inline-edit-post' ), LABHLY_VERSION, true );
		wp_register_style( 'labhly-products-list', false, array(), LABHLY_VERSION );
		wp_enqueue_style( 'labhly-products-list' );
		wp_add_inline_style( 'labhly-products-list', '.column-labhly_cost{width:9ch}.labhly-cost-missing{color:#b42318;font-weight:600}.labhly-cost-margin{color:#6b7584}.labhly-cost-neg{color:#b42318}' );
	}
}
