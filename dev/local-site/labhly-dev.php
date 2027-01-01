<?php
/* In the repository this file lives in dev/local-site/. To use it, copy it with the tests/ folder into <wordpress-root>/labhly-dev/. */
/**
 * Local developer helper (LOCALHOST ONLY, delete after use).
 * ?do=install&slug=plugin-check  – install + activate a WordPress.org plugin
 * ?do=tests                        – run Labhly integration + engine tests (JSON)
 * ?do=hpos                         – migrate orders to HPOS, switch storage, rebuild, compare totals
 * ?do=state                        – order storage + counts
 * ?do=screens                      – render every Labhly screen as admin and report PHP errors and key markup
 */
if ( ! in_array( $_SERVER['REMOTE_ADDR'] ?? '', array( '127.0.0.1', '::1' ), true ) ) {
	http_response_code( 403 );
	exit;
}
@set_time_limit( 600 );
require dirname( __DIR__ ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( 1 );
header( 'Content-Type: application/json' );
$do = isset( $_GET['do'] ) ? preg_replace( '/[^a-z_]/', '', $_GET['do'] ) : '';

try {
	switch ( $do ) {
		case 'install':
			$slug = preg_replace( '/[^a-z0-9-]/', '', $_GET['slug'] ?? '' );
			if ( ! file_exists( WP_PLUGIN_DIR . "/{$slug}" ) ) {
				WP_Filesystem();
				$tmp = download_url( "https://downloads.wordpress.org/plugin/{$slug}.latest-stable.zip", 300 );
				if ( is_wp_error( $tmp ) ) {
					throw new RuntimeException( $tmp->get_error_message() );
				}
				$r = unzip_file( $tmp, WP_PLUGIN_DIR );
				@unlink( $tmp );
				if ( is_wp_error( $r ) ) {
					throw new RuntimeException( $r->get_error_message() );
				}
			}
			$main = array_keys( get_plugins( "/{$slug}" ) )[0] ?? '';
			$r    = activate_plugin( "{$slug}/{$main}" );
			echo wp_json_encode( array( 'ok' => ! is_wp_error( $r ), 'plugin' => "{$slug}/{$main}" ) );
			break;

		case 'tests':
			define( 'LABHLY_TESTS', true );
			require_once __DIR__ . '/tests/run-finance-tests.php';
			require_once __DIR__ . '/tests/integration-tests.php';
			$unit  = labhly_run_finance_tests();
			$integ = labhly_integration_tests();
			$fail  = array_values( array_filter( array_merge( $unit, $integ ), static fn( $r ) => ! $r[1] ) );
			echo wp_json_encode(
				array(
					'unit'        => count( $unit ),
					'integration' => count( $integ ),
					'failed'      => $fail,
					'results'     => array_map( static fn( $r ) => ( $r[1] ? 'PASS ' : 'FAIL ' ) . $r[0] . ( $r[1] ? '' : ': ' . ( $r[2] ?? '' ) ), $integ ),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
			);
			break;

		case 'hpos':
			$before = \Labhly\Reports\ReportService::summary( '2026-01-01', '2026-12-31', 'INR', array( 'refund_mode' => 'refund' ) );
			$sync   = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
			if ( ! $sync->check_orders_table_exists() ) {
				$sync->create_database_tables();
			}
			$batches = 0;
			while ( $batches < 200 ) {
				$ids = $sync->get_next_batch_to_process( 100 );
				if ( empty( $ids ) ) {
					break;
				}
				$sync->process_batch( $ids );
				$batches++;
			}
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
			wp_cache_flush();
			echo wp_json_encode( array( 'ok' => true, 'batches' => $batches, 'before' => array( (string) $before['net_revenue'], (string) $before['contribution_profit'], $before['orders'] ) ) );
			break;

		case 'rebuild':
			\Labhly\Jobs\Jobs::start( true, 100 );
			$g = 0;
			while ( \Labhly\Jobs\Jobs::run_batch() && $g++ < 60 ) {
				// continue.
			}
			$after = \Labhly\Reports\ReportService::summary( '2026-01-01', '2026-12-31', 'INR', array( 'refund_mode' => 'refund' ) );
			echo wp_json_encode( array( 'state' => \Labhly\Jobs\Jobs::state(), 'hpos' => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'after' => array( (string) $after['net_revenue'], (string) $after['contribution_profit'], $after['orders'] ) ) );
			break;

		case 'migrate_rename':
			// One-off local migration of the dev site's data from an earlier working name.
			// Usage: ?do=migrate_rename&from=<old prefix>&old=<old-folder/old-file.php>
			global $wpdb;
			$from = sanitize_key( wp_unslash( $_GET['from'] ?? 'wpiq' ) );
			$oldp = sanitize_text_field( wp_unslash( $_GET['old'] ?? '' ) );
			if ( $oldp ) {
				deactivate_plugins( $oldp, true );
			}
			$done = array();
			foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots', 'cost_history', 'expenses', 'expense_categories', 'audit_log' ) as $t ) {
				$old = $wpdb->prefix . $from . '_' . $t;
				$new = $wpdb->prefix . 'labhly_' . $t;
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) ) {
					$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
					$done[] = $t;
				}
			}
			$like = $wpdb->esc_like( $from . '_' ) . '%';
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = REPLACE(option_name, %s, 'labhly_') WHERE option_name LIKE %s", $from . '_', $like ) );
			$mlike = $wpdb->esc_like( '_' . $from . '_' ) . '%';
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = REPLACE(meta_key, %s, '_labhly_') WHERE meta_key LIKE %s", '_' . $from . '_', $mlike ) );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_orders_meta' ) ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders_meta SET meta_key = REPLACE(meta_key, %s, '_labhly_') WHERE meta_key LIKE %s", '_' . $from . '_', $mlike ) );
			}
			foreach ( wp_roles()->role_objects as $role ) {
				foreach ( array( 'view_reports', 'export_reports', 'manage_costs', 'manage_expenses', 'manage_settings' ) as $c ) {
					$role->remove_cap( $from . '_' . $c );
				}
			}
			as_unschedule_all_actions( '', array(), $from );
			$r = activate_plugin( 'labhly-profit-ledger/labhly-profit-ledger.php' );
			echo wp_json_encode( array( 'ok' => ! is_wp_error( $r ), 'tables' => $done, 'err' => is_wp_error( $r ) ? $r->get_error_message() : '' ) );
			break;

		case 'use_storage':
			$hpos = 'hpos' === ( $_GET['mode'] ?? '' );
			update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
			wp_cache_flush();
			echo wp_json_encode( array( 'ok' => true, 'hpos' => $hpos ) );
			break;

		case 'screens':
			// Render each admin screen server-side as user 1 and collect PHP notices/warnings.
			$errors = array();
			set_error_handler(
				static function ( $no, $str, $file, $line ) use ( &$errors ) {
					if ( false !== strpos( $file, 'labhly' ) ) {
						$errors[] = "$str @ " . basename( $file ) . ":$line";
					}
					return false;
				}
			);
			$render = static function ( callable $fn, array $get ) {
				$backup = $_GET;
				$_GET   = $get;
				ob_start();
				try {
					$fn();
				} catch ( Throwable $e ) {
					echo 'EXCEPTION: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
				}
				$_GET = $backup;
				return (string) ob_get_clean();
			};
			$out = array();
			$checks = array(
				'dashboard'      => array( array( '\Labhly\Admin\Admin', 'dashboard' ), array( 'page' => 'labhly' ), array( 'labhly-d-kpis', 'labhly-d-note-loss' ) ),
				'orders'         => array( array( '\Labhly\Admin\Admin', 'orders' ), array( 'page' => 'labhly-orders' ), array( 'name="profit"', 'labhly-row-loss' ) ),
				'orders_loss'    => array( array( '\Labhly\Admin\Admin', 'orders' ), array( 'page' => 'labhly-orders', 'profit' => 'loss' ), array( 'labhly-row-loss' ) ),
				'orders_low'     => array( array( '\Labhly\Admin\Admin', 'orders' ), array( 'page' => 'labhly-orders', 'profit' => 'low' ), array( 'labhly-row-' ) ),
				'costs'          => array( array( '\Labhly\Admin\Admin', 'costs' ), array( 'page' => 'labhly-costs' ), array( 'Import and export', 'labhly-cost-input' ) ),
				'costs_import'   => array( array( '\Labhly\Admin\Admin', 'costs' ), array( 'page' => 'labhly-costs', 'tab' => 'import' ), array( 'labhly_cost_export', 'name="labhly_csv"', 'labhly_cost_import_preview' ) ),
				'settings'       => array( array( '\Labhly\Admin\Admin', 'settings' ), array( 'page' => 'labhly-settings' ), array( 'name="low_margin_pct"' ) ),
				'products'       => array( array( '\Labhly\Admin\Admin', 'products' ), array( 'page' => 'labhly-products' ), array( 'labhly-table' ) ),
				'expenses'       => array( array( '\Labhly\Admin\Admin', 'expenses' ), array( 'page' => 'labhly-expenses' ), array( 'labhly-table' ) ),
				'status'         => array( array( '\Labhly\Admin\Admin', 'status' ), array( 'page' => 'labhly-status' ), array( 'labhly' ) ),
			);
			foreach ( $checks as $name => $c ) {
				$html         = $render( $c[0], $c[1] );
				$missing      = array_values( array_filter( $c[2], static fn( $n ) => false === strpos( $html, $n ) ) );
				$out[ $name ] = array( 'bytes' => strlen( $html ), 'exception' => false !== strpos( $html, 'EXCEPTION:' ) ? substr( $html, strpos( $html, 'EXCEPTION:' ), 200 ) : '', 'fatal' => (bool) preg_match( '/Fatal error|Warning:|Notice:|Deprecated:/', $html ), 'missing' => $missing, 'em_dash' => substr_count( $html, "\u{2014}" ), 'loss_rows' => substr_count( $html, 'labhly-row-loss' ), 'low_rows' => substr_count( $html, 'labhly-row-low' ) );
			}
			// Products list column and Quick Edit field.
			$pids = wc_get_products( array( 'limit' => 3, 'type' => array( 'simple', 'variable' ), 'return' => 'ids' ) );
			$col  = '';
			foreach ( $pids as $pid ) {
				ob_start();
				\Labhly\Costs\ProductList::column( 'labhly_cost', $pid );
				$col .= ob_get_clean() . ' | ';
			}
			ob_start();
			\Labhly\Costs\ProductList::quick_edit_field();
			$qe  = ob_get_clean();
			$cols = \Labhly\Costs\ProductList::columns( array( 'cb' => '', 'name' => 'Name', 'price' => 'Price', 'date' => 'Date' ) );
			$out['products_list'] = array( 'columns' => array_keys( $cols ), 'cells' => wp_strip_all_tags( $col ), 'has_inline_data' => false !== strpos( $col, 'labhly_inline_' ), 'quick_edit_field' => false !== strpos( $qe, 'labhly_qe_cost' ) && false !== strpos( $qe, 'labhly_qe_loaded' ) );
			// Quick Edit save: without the "loaded" flag nothing changes; with it the cost is saved and history written.
			$p0   = wc_get_product( $pids[0] );
			$was  = \Labhly\Costs\CostService::current( $p0 );
			$_POST = array( 'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ), 'labhly_qe_cost' => '' );
			\Labhly\Costs\ProductList::quick_edit_save( $p0 );
			$out['quick_edit_without_script_keeps_cost'] = \Labhly\Costs\CostService::current( wc_get_product( $pids[0] ) ) === $was;
			$_POST = array( 'labhly_qe_loaded' => '1', 'labhly_qe_cost' => '1' );
			\Labhly\Costs\ProductList::quick_edit_save( $p0 );
			$out['quick_edit_without_nonce_ignored'] = \Labhly\Costs\CostService::current( wc_get_product( $pids[0] ) ) === $was;
			$_POST = array();
			restore_error_handler();
			$out['php_errors'] = array_slice( array_unique( $errors ), 0, 20 );
			$out['alerts_30d'] = \Labhly\Reports\ReportService::profit_alerts( \Labhly\Admin\View::filters() );
			echo wp_json_encode( $out );
			break;

		case 'state':
			global $wpdb;
			echo wp_json_encode(
				array(
					'hpos'      => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
					'sync'      => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
					'snapshots' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}labhly_order_snapshots" ),
					'last'      => $wpdb->get_results( "SELECT order_id, status, created_via, report_date_local, cost_completeness, synced_at_gmt FROM {$wpdb->prefix}labhly_order_snapshots ORDER BY order_id DESC LIMIT 3", ARRAY_A ),
					'pending'   => count( as_get_scheduled_actions( array( 'group' => 'labhly', 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ),
				)
			);
			break;

		default:
			echo wp_json_encode( array( 'ok' => false, 'msg' => 'unknown action' ) );
	}
} catch ( Throwable $e ) {
	http_response_code( 500 );
	echo wp_json_encode( array( 'ok' => false, 'msg' => $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ) );
}
