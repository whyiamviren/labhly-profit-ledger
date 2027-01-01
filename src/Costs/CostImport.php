<?php
/**
 * Product cost import and export (CSV).
 *
 * Flow: download the current costs, edit them in a spreadsheet, upload, review a
 * preview of every change, then apply. Nothing is written until the merchant
 * confirms the preview. A blank cost cell never clears a cost.
 *
 * @package Labhly
 */

namespace Labhly\Costs;

use Labhly\Admin\View;
use Labhly\Database\Schema;
use Labhly\Finance\Decimal;
use Labhly\Jobs\Jobs;
use Labhly\Security\Capabilities as Caps;
use Labhly\Security\CsvEscaper as Csv;
use Labhly\Support\Audit;

defined( 'ABSPATH' ) || exit;

final class CostImport {

	const MAX_BYTES     = 2097152; // 2 MB.
	const MAX_ROWS      = 2000;
	const PREVIEW_ROWS  = 200;
	const TRANSIENT     = 'labhly_cost_import_';
	const BACKFILL_FROM = '2000-01-01 00:00:00'; // Start of the estimated interval for past orders.

	public static function register(): void {
		add_action( 'admin_post_labhly_cost_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_labhly_cost_import_preview', array( __CLASS__, 'preview' ) );
		add_action( 'admin_post_labhly_cost_import_commit', array( __CLASS__, 'commit' ) );
	}

	private static function key(): string {
		return self::TRANSIENT . get_current_user_id();
	}

	private static function back( string $msg, bool $error = false, array $args = array() ): void {
		$args = array_merge( array( 'page' => 'labhly-costs', 'tab' => 'import', 'labhly_msg' => rawurlencode( $msg ) ), $args );
		if ( $error ) {
			$args['labhly_err'] = 1;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------ Export */

	public static function export(): void {
		check_admin_referer( 'labhly_cost_export' );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage costs.', 'labhly-profit-ledger' ), 403 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'product-costs-' . wp_date( 'Y-m-d' ) . '.csv' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for Excel.
		fwrite( $out, Csv::line( array_map( static fn( $h ) => array( 'text', $h ), array( 'product_id', 'parent_id', 'sku', 'name', 'type', 'price', 'cost' ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$page = 1;
		do {
			$q = new \WP_Query(
				array(
					'post_type'      => array( 'product', 'product_variation' ),
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => 500,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => false,
				)
			);
			foreach ( $q->posts as $id ) {
				$p = wc_get_product( $id );
				if ( ! $p ) {
					continue;
				}
				$cur = CostService::current( $p );
				fwrite( // phpcs:ignore WordPress.WP.AlternativeFunctions
					$out,
					Csv::line(
						array(
							array( 'num', $p->get_id() ),
							array( 'num', $p->get_parent_id() ),
							array( 'text', $p->get_sku() ),
							array( 'text', $p->get_name() ),
							array( 'text', $p->get_type() ),
							array( 'num', (string) $p->get_price() ),
							array( 'num', null === $cur['cost'] ? '' : self::plain( $cur['cost'] ) ),
						)
					)
				);
			}
			++$page;
		} while ( $page <= (int) $q->max_num_pages );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/** '12.500000' => '12.5'. */
	private static function plain( string $v ): string {
		return false !== strpos( $v, '.' ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v;
	}

	/* ------------------------------------------------------------ Upload and preview */

	public static function preview(): void {
		check_admin_referer( 'labhly_cost_import' );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage costs.', 'labhly-profit-ledger' ), 403 );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- file array checked field by field below.
		$file = isset( $_FILES['labhly_csv'] ) && is_array( $_FILES['labhly_csv'] ) ? $_FILES['labhly_csv'] : null;
		// phpcs:enable
		if ( ! $file || ! isset( $file['error'], $file['tmp_name'], $file['name'], $file['size'] ) || UPLOAD_ERR_NO_FILE === (int) $file['error'] ) {
			self::back( __( 'Choose a CSV file to upload.', 'labhly-profit-ledger' ), true );
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( __( 'The file could not be uploaded. Please try again.', 'labhly-profit-ledger' ), true );
		}
		$ext = strtolower( pathinfo( sanitize_file_name( wp_unslash( $file['name'] ) ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			self::back( __( 'Please upload a .csv file.', 'labhly-profit-ledger' ), true );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			self::back( __( 'The file is larger than 2 MB. Split it into smaller files and import them one at a time.', 'labhly-profit-ledger' ), true );
		}

		$result = self::parse_file( $file['tmp_name'] );
		if ( isset( $result['error'] ) ) {
			self::back( $result['error'], true );
		}
		$result['token'] = wp_generate_password( 20, false );
		$result['file']  = sanitize_file_name( wp_unslash( $file['name'] ) );
		set_transient( self::key(), $result, HOUR_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array( 'page' => 'labhly-costs', 'tab' => 'import', 'step' => 'preview' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Read a CSV file into a change plan.
	 *
	 * @return array{error?:string,updates?:array,rows?:array,counts?:array,total?:int}
	 */
	public static function parse_file( string $path ): array {
		try {
			$f = new \SplFileObject( $path, 'r' );
		} catch ( \Throwable $e ) {
			return array( 'error' => __( 'The file could not be read.', 'labhly-profit-ledger' ) );
		}
		$first = (string) $f->fgets();
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$delim = self::delimiter( $first );
		$f->rewind();
		$f->setFlags( \SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::READ_AHEAD | \SplFileObject::DROP_NEW_LINE );
		$f->setCsvControl( $delim, '"', '\\' );

		$lines = array();
		foreach ( $f as $row ) {
			if ( ! is_array( $row ) || array( null ) === $row ) {
				continue;
			}
			$lines[] = $row;
			if ( count( $lines ) > self::MAX_ROWS + 1 ) {
				/* translators: %d: maximum number of rows */
				return array( 'error' => sprintf( __( 'The file has more than %d rows. Split it into smaller files and import them one at a time.', 'labhly-profit-ledger' ), self::MAX_ROWS ) );
			}
		}
		return self::plan( $lines );
	}

	private static function delimiter( string $line ): string {
		$best = ',';
		$max  = -1;
		foreach ( array( ',', ';', "\t" ) as $d ) {
			$n = substr_count( $line, $d );
			if ( $n > $max ) {
				$max  = $n;
				$best = $d;
			}
		}
		return $best;
	}

	/**
	 * Turn parsed CSV lines (first line = headers) into a change plan. Public for tests.
	 *
	 * @param array $lines Rows of cells.
	 */
	public static function plan( array $lines ): array {
		if ( ! $lines ) {
			return array( 'error' => __( 'The file is empty.', 'labhly-profit-ledger' ) );
		}
		$head = array();
		foreach ( array_shift( $lines ) as $i => $h ) {
			$h          = strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) ) );
			$h          = preg_replace( '/[^a-z0-9]+/', '_', $h );
			$head[ $i ] = trim( $h, '_' );
		}
		$col = static function ( array $names ) use ( $head ) {
			foreach ( $head as $i => $h ) {
				if ( in_array( $h, $names, true ) ) {
					return $i;
				}
			}
			return null;
		};
		$c_id   = $col( array( 'product_id', 'id', 'variation_id' ) );
		$c_sku  = $col( array( 'sku' ) );
		$c_cost = $col( array( 'cost', 'product_cost', 'unit_cost', 'cost_price', 'cogs', 'purchase_price' ) );
		if ( null === $c_cost || ( null === $c_id && null === $c_sku ) ) {
			return array( 'error' => __( 'The first row must contain column names: a "cost" column, and a "product_id" or "sku" column. Download the current costs to get a file in the right format.', 'labhly-profit-ledger' ) );
		}
		if ( ! $lines ) {
			return array( 'error' => __( 'The file has column names but no products.', 'labhly-profit-ledger' ) );
		}

		$updates = array();
		$rows    = array();
		$counts  = array( 'update' => 0, 'same' => 0, 'blank' => 0, 'error' => 0 );
		$seen    = array();
		foreach ( $lines as $n => $cells ) {
			$line = $n + 2; // Spreadsheet row number, including the header row.
			$id   = null !== $c_id ? self::cell( $cells, $c_id ) : '';
			$sku  = null !== $c_sku ? self::cell( $cells, $c_sku ) : '';
			$raw  = self::cell( $cells, $c_cost );
			$ref  = '' !== $sku ? $sku : $id;
			$out  = array( 'line' => $line, 'ref' => $ref, 'product_id' => 0, 'name' => '', 'old' => null, 'new' => null, 'status' => 'error', 'msg' => '' );

			$pid = 0;
			if ( '' !== $id && ctype_digit( $id ) ) {
				$pid = (int) $id;
			} elseif ( '' !== $sku ) {
				$pid = (int) wc_get_product_id_by_sku( $sku );
			}
			$p = $pid ? wc_get_product( $pid ) : null;
			if ( ! $p ) {
				$out['msg'] = ( '' === $id && '' === $sku ) ? __( 'No product ID or SKU', 'labhly-profit-ledger' ) : __( 'Product not found', 'labhly-profit-ledger' );
				$counts['error']++;
				$rows[] = $out;
				continue;
			}
			$out['product_id'] = $p->get_id();
			$out['name']       = $p->get_name();
			$cur               = CostService::current( $p );
			$out['old']        = $cur['cost'];

			if ( isset( $seen[ $p->get_id() ] ) ) {
				/* translators: %d: row number */
				$out['msg'] = sprintf( __( 'Same product as row %d; only the first row is used', 'labhly-profit-ledger' ), $seen[ $p->get_id() ] );
				$counts['error']++;
				$rows[] = $out;
				continue;
			}
			$seen[ $p->get_id() ] = $line;

			if ( '' === $raw ) {
				$out['status'] = 'blank';
				$out['msg']    = __( 'Cost cell empty, not changed', 'labhly-profit-ledger' );
				$counts['blank']++;
				$rows[] = $out;
				continue;
			}
			$parsed = CostService::parse_input( self::normalise_number( $raw ) );
			if ( is_wp_error( $parsed ) ) {
				$out['msg'] = $parsed->get_error_message();
				$counts['error']++;
				$rows[] = $out;
				continue;
			}
			$out['new'] = $parsed['cost'];
			if ( $cur['state'] === $parsed['state'] && $cur['cost'] === $parsed['cost'] ) {
				$out['status'] = 'same';
				$counts['same']++;
			} else {
				$out['status']              = 'update';
				$updates[ $p->get_id() ]    = $parsed;
				$counts['update']++;
			}
			$rows[] = $out;
		}

		// Keep errors first in the preview, then changes, then the rest.
		$order = array( 'error' => 0, 'update' => 1, 'blank' => 2, 'same' => 3 );
		usort( $rows, static fn( $a, $b ) => array( $order[ $a['status'] ], $a['line'] ) <=> array( $order[ $b['status'] ], $b['line'] ) );

		return array(
			'updates' => $updates,
			'rows'    => array_slice( $rows, 0, self::PREVIEW_ROWS ),
			'counts'  => $counts,
			'total'   => count( $lines ),
		);
	}

	private static function cell( array $cells, int $i ): string {
		$v = isset( $cells[ $i ] ) ? trim( (string) $cells[ $i ] ) : '';
		// Undo the formula-safety prefix added by spreadsheet exports ("'=...").
		if ( strlen( $v ) > 1 && "'" === $v[0] && in_array( $v[1], array( '=', '+', '-', '@' ), true ) ) {
			$v = substr( $v, 1 );
		}
		return sanitize_text_field( $v );
	}

	/**
	 * Accept "1,299.50", "1.299,50", "₹ 450", "450.00 INR". Public for tests.
	 */
	public static function normalise_number( string $raw ): string {
		$v = preg_replace( '/[^0-9.,\-]/', '', $raw );
		if ( '' === $v ) {
			return $raw; // Let parse_input report it as not a number.
		}
		$dot   = strrpos( $v, '.' );
		$comma = strrpos( $v, ',' );
		if ( false !== $dot && false !== $comma ) {
			$dec = $dot > $comma ? '.' : ',';
			$tho = '.' === $dec ? ',' : '.';
			$v   = str_replace( $tho, '', $v );
			$v   = str_replace( $dec, '.', $v );
		} elseif ( false !== $comma ) {
			$after = substr( $v, $comma + 1 );
			$store = function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.';
			if ( ',' === $store || 3 !== strlen( $after ) || substr_count( $v, ',' ) > 1 && 3 !== strlen( $after ) ) {
				$v = ( substr_count( $v, ',' ) > 1 ) ? str_replace( ',', '', $v ) : str_replace( ',', '.', $v );
			} else {
				$v = str_replace( ',', '', $v ); // "1,299" is a thousands separator.
			}
		} elseif ( false !== $dot && substr_count( $v, '.' ) > 1 ) {
			$v = str_replace( '.', '', $v ); // "1.299.000".
		}
		return $v;
	}

	/* ------------------------------------------------------------ Apply */

	public static function commit(): void {
		check_admin_referer( 'labhly_cost_import_commit' );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage costs.', 'labhly-profit-ledger' ), 403 );
		}
		$plan = get_transient( self::key() );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		if ( ! empty( $_POST['cancel'] ) ) {
			delete_transient( self::key() );
			self::back( __( 'Import cancelled. No costs were changed.', 'labhly-profit-ledger' ) );
		}
		$token    = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$backfill = ! empty( $_POST['backfill'] );
		// phpcs:enable
		if ( ! is_array( $plan ) || empty( $plan['token'] ) || ! hash_equals( $plan['token'], $token ) ) {
			self::back( __( 'This preview has expired. Please upload the file again.', 'labhly-profit-ledger' ), true );
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		$changed = 0;
		$filled  = 0;
		foreach ( (array) $plan['updates'] as $pid => $parsed ) {
			$p = wc_get_product( (int) $pid );
			if ( ! $p ) {
				continue;
			}
			$now    = gmdate( 'Y-m-d H:i:s' );
			$filled_this = $backfill && null !== $parsed['cost'] && ! self::has_history( (int) $pid );
			if ( CostService::set( $p, $parsed, 'import', true, $now, __( 'CSV import', 'labhly-profit-ledger' ) ) ) {
				$changed++;
				if ( $filled_this ) {
					self::backfill( $p, $parsed['cost'], $now );
					$filled++;
				}
			}
		}
		delete_transient( self::key() );
		update_option( 'labhly_cache_generation', (int) get_option( 'labhly_cache_generation', 0 ) + 1, false );
		if ( $filled ) {
			Jobs::start( true );
			/* translators: 1: number of costs changed, 2: number of products whose cost now also applies to past orders */
			$msg = sprintf( __( '%1$d costs updated. For %2$d products that never had a cost, the new cost also applies to past orders, which are being re-analysed in the background.', 'labhly-profit-ledger' ), $changed, $filled );
		} else {
			/* translators: %d: number of costs changed */
			$msg = sprintf( _n( '%d cost updated. It applies to orders from now on.', '%d costs updated. They apply to orders from now on.', $changed, 'labhly-profit-ledger' ), $changed );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'labhly-costs', 'labhly_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Explicit backfill (AGENTS.md rule 6): one "estimated" history interval that ends
	 * where the imported cost starts, so orders placed before today use it too. Logged.
	 */
	private static function backfill( \WC_Product $p, string $cost, string $until ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			Schema::table( 'cost_history' ),
			array(
				'product_id'         => $p->get_id(),
				'parent_id'          => $p->get_parent_id(),
				'cost'               => $cost,
				'cost_state'         => 'estimated',
				'currency'           => get_woocommerce_currency(),
				'effective_from_gmt' => self::BACKFILL_FROM,
				'effective_to_gmt'   => $until,
				'source'             => 'backfill',
				'user_id'            => get_current_user_id(),
				'note'               => __( 'CSV import, applied to past orders', 'labhly-profit-ledger' ),
				'created_at_gmt'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		Audit::log( 'cost_backfilled', 'product', $p->get_id(), null, array( 'cost' => $cost, 'until' => $until ) );
	}

	private static function has_history( int $product_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE product_id = %d LIMIT 1', Schema::table( 'cost_history' ), $product_id ) );
	}

	/* ------------------------------------------------------------ Screen */

	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$step = isset( $_GET['step'] ) ? sanitize_key( $_GET['step'] ) : '';
		$plan = 'preview' === $step ? get_transient( self::key() ) : false;
		if ( is_array( $plan ) && ! empty( $plan['token'] ) ) {
			self::render_preview( $plan );
			return;
		}

		$export = wp_nonce_url( admin_url( 'admin-post.php?action=labhly_cost_export' ), 'labhly_cost_export' );
		echo '<div class="labhly-import-grid">';
		echo '<section class="labhly-card"><h2>' . esc_html__( '1. Download your products', 'labhly-profit-ledger' ) . '</h2><p class="labhly-help">' . esc_html__( 'A spreadsheet of every product and variation with its ID, SKU, price and current cost. Fill in or change the cost column, then save it as CSV.', 'labhly-profit-ledger' ) . '</p><p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Download product costs (CSV)', 'labhly-profit-ledger' ) . '</a></p></section>';

		echo '<section class="labhly-card"><h2>' . esc_html__( '2. Upload the file', 'labhly-profit-ledger' ) . '</h2><p class="labhly-help">' . esc_html__( 'You will see every change before anything is saved.', 'labhly-profit-ledger' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="labhly-upload">';
		wp_nonce_field( 'labhly_cost_import' );
		echo '<input type="hidden" name="action" value="labhly_cost_import_preview"><label class="screen-reader-text" for="labhly-csv">' . esc_html__( 'CSV file', 'labhly-profit-ledger' ) . '</label><input type="file" id="labhly-csv" name="labhly_csv" accept=".csv,text/csv" required> <button type="submit" class="button button-primary">' . esc_html__( 'Check file', 'labhly-profit-ledger' ) . '</button></form></section>';
		echo '</div>';

		echo '<section class="labhly-card labhly-import-rules"><h2>' . esc_html__( 'How the file is read', 'labhly-profit-ledger' ) . '</h2><ul>';
		foreach (
			array(
				__( 'The first row holds the column names. You need a "cost" column and either "product_id" or "sku". Other columns are ignored, so you can keep names and prices for reference.', 'labhly-profit-ledger' ),
				__( 'Products are matched by product ID first, then by SKU. Variations have their own ID and SKU.', 'labhly-profit-ledger' ),
				__( 'An empty cost cell leaves the cost as it is. Enter 0 only for items that genuinely cost nothing.', 'labhly-profit-ledger' ),
				__( 'Amounts like 1,299.50 or ₹450 are fine. Enter costs in your store currency, excluding recoverable tax.', 'labhly-profit-ledger' ),
				/* translators: %d: maximum rows */
				sprintf( __( 'Up to %d products per file (2 MB).', 'labhly-profit-ledger' ), self::MAX_ROWS ),
			) as $rule
		) {
			echo '<li>' . esc_html( $rule ) . '</li>';
		}
		echo '</ul></section>';
	}

	private static function render_preview( array $plan ): void {
		$c   = $plan['counts'];
		$cur = get_woocommerce_currency();
		/* translators: %s: file name */
		echo '<section class="labhly-card"><h2>' . esc_html( sprintf( __( 'Review changes from %s', 'labhly-profit-ledger' ), $plan['file'] ) ) . '</h2>';
		echo '<ul class="labhly-import-counts">';
		$num = static fn( int $n ): string => '<strong>' . esc_html( number_format_i18n( $n ) ) . '</strong>';
		/* translators: %s: number of products */
		echo '<li class="is-update">' . wp_kses_post( sprintf( esc_html( _n( '%s cost will change', '%s costs will change', $c['update'], 'labhly-profit-ledger' ) ), $num( $c['update'] ) ) ) . '</li>';
		/* translators: %s: number of products */
		echo '<li>' . wp_kses_post( sprintf( esc_html( _n( '%s already up to date', '%s already up to date', $c['same'], 'labhly-profit-ledger' ) ), $num( $c['same'] ) ) ) . '</li>';
		/* translators: %s: number of rows */
		echo '<li>' . wp_kses_post( sprintf( esc_html( _n( '%s empty, not changed', '%s empty, not changed', $c['blank'], 'labhly-profit-ledger' ) ), $num( $c['blank'] ) ) ) . '</li>';
		/* translators: %s: number of rows */
		echo '<li class="' . ( $c['error'] ? 'is-error' : '' ) . '">' . wp_kses_post( sprintf( esc_html( _n( '%s row skipped', '%s rows skipped', $c['error'], 'labhly-profit-ledger' ) ), $num( $c['error'] ) ) ) . '</li>';
		echo '</ul>';

		$labels = array(
			'update' => array( __( 'Will change', 'labhly-profit-ledger' ), 'labhly-badge-ok' ),
			'same'   => array( __( 'No change', 'labhly-profit-ledger' ), 'labhly-badge-muted' ),
			'blank'  => array( __( 'Empty', 'labhly-profit-ledger' ), 'labhly-badge-muted' ),
			'error'  => array( __( 'Skipped', 'labhly-profit-ledger' ), 'labhly-badge-warn' ),
		);
		echo '<table class="labhly-table"><thead><tr><th class="num">' . esc_html__( 'Row', 'labhly-profit-ledger' ) . '</th><th>' . esc_html__( 'ID or SKU', 'labhly-profit-ledger' ) . '</th><th>' . esc_html__( 'Product', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Current cost', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'New cost', 'labhly-profit-ledger' ) . '</th><th>' . esc_html__( 'Result', 'labhly-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $plan['rows'] as $r ) {
			$l = $labels[ $r['status'] ];
			echo wp_kses(
				'<tr' . ( 'error' === $r['status'] ? ' class="labhly-row-low"' : '' ) . '><td class="num">' . esc_html( $r['line'] ) . '</td><td><code>' . esc_html( $r['ref'] ) . '</code></td><td>' . esc_html( $r['name'] ?: __( 'n/a', 'labhly-profit-ledger' ) ) . '</td><td class="num">' . ( null === $r['old'] ? esc_html__( 'unknown', 'labhly-profit-ledger' ) : View::money( Decimal::of( $r['old'] ), $cur ) ) . '</td><td class="num">' . ( null === $r['new'] ? '' : '<strong>' . View::money( Decimal::of( $r['new'] ), $cur ) . '</strong>' ) . '</td><td><span class="labhly-badge ' . esc_attr( $l[1] ) . '">' . esc_html( $l[0] ) . '</span>' . ( $r['msg'] ? ' <small>' . esc_html( $r['msg'] ) . '</small>' : '' ) . '</td></tr>',
				View::allowed_html()
			);
		}
		echo '</tbody></table>';
		if ( $plan['total'] > count( $plan['rows'] ) ) {
			/* translators: 1: rows shown, 2: rows in file */
			echo '<p class="description">' . esc_html( sprintf( __( 'Showing the first %1$d of %2$d rows, skipped rows first. All rows are applied.', 'labhly-profit-ledger' ), count( $plan['rows'] ), $plan['total'] ) ) . '</p>';
		}
		echo '</section>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="labhly-savebar labhly-import-apply">';
		wp_nonce_field( 'labhly_cost_import_commit' );
		echo '<input type="hidden" name="action" value="labhly_cost_import_commit"><input type="hidden" name="token" value="' . esc_attr( $plan['token'] ) . '">';
		echo '<label class="labhly-import-backfill"><input type="checkbox" name="backfill" value="1"> <span><strong>' . esc_html__( 'Also use these costs for past orders', 'labhly-profit-ledger' ) . '</strong><small>' . esc_html__( 'Only for products that have never had a cost, so their past orders stop showing as missing. Products with an earlier cost keep it for older orders.', 'labhly-profit-ledger' ) . '</small></span></label>';
		echo '<span class="labhly-import-actions"><button type="submit" name="cancel" value="1" class="button">' . esc_html__( 'Cancel', 'labhly-profit-ledger' ) . '</button> ';
		if ( $c['update'] > 0 ) {
			/* translators: %d: number of costs */
			echo '<button type="submit" class="button button-primary button-large">' . esc_html( sprintf( _n( 'Apply %d change', 'Apply %d changes', $c['update'], 'labhly-profit-ledger' ), $c['update'] ) ) . '</button>';
		}
		echo '</span></form>';
	}
}
