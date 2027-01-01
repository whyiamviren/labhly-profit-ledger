<?php
/**
 * Demo store for the WordPress.org Live Preview (WordPress Playground).
 *
 * Embedded into .wordpress-org/blueprints/blueprint.json by bin/build-blueprint.py.
 * Runs once inside a throwaway Playground site: a small shop with product costs,
 * 90 days of orders (a few of them loss-making), refunds, fee and shipping rules
 * and monthly expenses, then analyses every order so the dashboard is full.
 */

require '/wordpress/wp-load.php';

if ( ! class_exists( 'WooCommerce' ) || ! class_exists( '\Labhly\Costs\CostService' ) ) {
	return;
}
mt_srand( 2027 );

// Store basics and no onboarding screens.
foreach (
	array(
		'woocommerce_currency'                     => 'USD',
		'woocommerce_default_country'              => 'US:CA',
		'woocommerce_calc_taxes'                   => 'no',
		'woocommerce_manage_stock'                 => 'no',
		'woocommerce_coming_soon'                  => 'no',
		'woocommerce_allow_tracking'               => 'no',
		'woocommerce_task_list_hidden'             => 'yes',
		'woocommerce_show_marketplace_suggestions' => 'no',
		'woocommerce_onboarding_profile'           => array( 'skipped' => true, 'completed' => true ),
	) as $k => $v
) {
	update_option( $k, $v );
}
delete_transient( '_wc_activation_redirect' );
update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Direct bank transfer' ) );
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash on delivery' ) );

// Fee and shipping cost rules, as a merchant would enter them in Profit > Settings.
$s                        = get_option( 'labhly_settings', array() );
$s['gateway_fee_rules']   = array(
	'stripe' => array( 'fixed' => '0.30', 'rate' => '2.9', 'base' => 'incl', 'refund' => 'none' ),
	'cod'    => array( 'fixed' => '1.50', 'rate' => '0', 'base' => 'incl', 'refund' => 'none' ),
);
$s['shipping_cost_rules'] = array(
	'flat_rate'     => array( 'fixed' => '4.50', 'per_item' => '0.40' ),
	'free_shipping' => array( 'fixed' => '5.50', 'per_item' => '0.40' ),
);
update_option( 'labhly_settings', $s, false );

// Products: name, price, cost (null = cost not entered yet, shown as missing).
$catalog = array(
	array( 'Organic Cotton Tee', '24.00', '9.20' ),
	array( 'Canvas Tote Bag', '18.00', '5.10' ),
	array( 'Ceramic Pour-Over Set', '42.00', '17.80' ),
	array( 'Stainless Water Bottle', '29.00', '11.40' ),
	array( 'Recycled Notebook', '12.00', '3.30' ),
	array( 'Bamboo Desk Organizer', '36.00', '14.90' ),
	array( 'Soy Wax Candle', '22.00', '6.75' ),
	array( 'Wool Beanie', '28.00', '10.20' ),
	array( 'Leather Card Holder', '34.00', '12.60' ),
	array( 'Herbal Tea Sampler', '16.00', '6.90' ),
	array( 'Linen Apron', '38.00', null ),
	array( 'Gift Wrap Kit', '8.00', '7.60' ),
);
$from = gmdate( 'Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS );
$ids  = array();
foreach ( $catalog as $i => $row ) {
	$p = new WC_Product_Simple();
	$p->set_name( $row[0] );
	$p->set_regular_price( $row[1] );
	$p->set_sku( 'DEMO-' . ( 101 + $i ) );
	$p->set_status( 'publish' );
	$p->save();
	if ( null !== $row[2] ) {
		\Labhly\Costs\CostService::set( $p, \Labhly\Costs\CostService::parse_input( $row[2] ), 'seed', true, $from, 'Demo data' );
	}
	$ids[] = $p->get_id();
}

// 90 days of orders.
$names = array( 'Ava', 'Liam', 'Maya', 'Noah', 'Zoe', 'Ethan', 'Isla', 'Leo', 'Aria', 'Kai' );
$made  = array();
for ( $n = 0; $n < 200; $n++ ) {
	$created = time() - mt_rand( 0, 89 ) * DAY_IN_SECONDS - mt_rand( 0, 20 ) * HOUR_IN_SECONDS;
	$order   = wc_create_order();
	$first   = $names[ array_rand( $names ) ];
	$addr    = array( 'first_name' => $first, 'last_name' => 'Demo', 'email' => strtolower( $first ) . $n . '@example.test', 'address_1' => '1 Market St', 'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US' );
	$order->set_address( $addr, 'billing' );
	$order->set_address( $addr, 'shipping' );
	$lines = mt_rand( 1, 3 );
	for ( $l = 0; $l < $lines; $l++ ) {
		$order->add_product( wc_get_product( $ids[ array_rand( $ids ) ] ), mt_rand( 1, 100 ) <= 80 ? 1 : 2 );
	}
	$ship = new WC_Order_Item_Shipping();
	if ( $order->get_subtotal() >= 60 ) {
		$ship->set_props( array( 'method_title' => 'Free shipping', 'method_id' => 'free_shipping', 'total' => '0' ) );
	} else {
		$ship->set_props( array( 'method_title' => 'Flat rate', 'method_id' => 'flat_rate', 'total' => '5.00' ) );
	}
	$order->add_item( $ship );
	// A few heavy-discount promotions that end up losing money.
	if ( 0 === $n % 31 ) {
		$order->calculate_totals( false );
		$fee = new WC_Order_Item_Fee();
		$fee->set_props( array( 'name' => 'Launch promo', 'total' => (string) round( -0.6 * (float) $order->get_subtotal(), 2 ), 'tax_status' => 'none' ) );
		$order->add_item( $fee );
	}
	$cod = mt_rand( 1, 100 ) <= 25;
	$order->set_payment_method( $cod ? 'cod' : 'stripe' );
	$order->set_payment_method_title( $cod ? 'Cash on delivery' : 'Credit card (Stripe)' );
	$order->calculate_totals( false );
	$order->set_date_created( $created );
	$status = $created < time() - 5 * DAY_IN_SECONDS ? 'completed' : 'processing';
	$order->set_date_paid( $created + 600 );
	if ( 'completed' === $status ) {
		$order->set_date_completed( $created + 2 * DAY_IN_SECONDS );
	}
	$order->set_status( $status );
	$order->save();
	$made[] = $order->get_id();
}

// Refunds on a handful of completed orders.
foreach ( array_slice( $made, 5, 90, true ) as $i => $oid ) {
	if ( 0 !== $i % 12 ) {
		continue;
	}
	$order = wc_get_order( $oid );
	$items = $order->get_items();
	$item  = reset( $items );
	if ( ! $item ) {
		continue;
	}
	$amount = round( (float) $item->get_total() / max( 1, $item->get_quantity() ), 2 );
	$refund = wc_create_refund(
		array(
			'order_id'       => $oid,
			'amount'         => $amount,
			'reason'         => 'Demo: item returned',
			'line_items'     => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => $amount ) ),
			'restock_items'  => true,
			'refund_payment' => false,
		)
	);
	if ( $refund instanceof WC_Order_Refund ) {
		$refund->set_date_created( min( time() - 60, $order->get_date_created()->getTimestamp() + 4 * DAY_IN_SECONDS ) );
		$refund->save();
	}
}

// Monthly business expenses.
$cats = array();
foreach ( \Labhly\Expenses\ExpenseRepository::categories() as $c ) {
	$cats[ $c['slug'] ] = (int) $c['id'];
}
$tz = wp_timezone();
for ( $m = 3; $m >= 0; $m-- ) {
	$month = ( new DateTimeImmutable( 'first day of this month', $tz ) )->modify( "-{$m} months" );
	foreach ( array( array( 'Social media ads', 'advertising', 160, 4 ), array( 'Studio rent', 'rent', 220, 1 ), array( 'Store software', 'software', 29, 2 ) ) as $e ) {
		$date = $month->modify( '+' . ( $e[3] - 1 ) . ' days' );
		if ( $date > new DateTimeImmutable( 'now', $tz ) || ! isset( $cats[ $e[1] ] ) ) {
			continue;
		}
		\Labhly\Expenses\ExpenseRepository::create( array( 'title' => $e[0], 'category_id' => $cats[ $e[1] ], 'amount' => (string) $e[2], 'currency' => 'USD', 'expense_date' => $date->format( 'Y-m-d' ), 'scope' => 'business', 'source' => 'seed' ) );
	}
}

// Analyse every order now, so the dashboard is ready when the preview opens.
\Labhly\Jobs\Jobs::start( true, 200 );
$guard = 0;
while ( \Labhly\Jobs\Jobs::run_batch() && $guard++ < 20 ) {
	// Keep going until all orders are analysed.
}
