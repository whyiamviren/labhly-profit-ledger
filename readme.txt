=== Labhly Profit Ledger for WooCommerce ===
Contributors: whyviru
Tags: profit, cost of goods, cogs, woocommerce reports, margin
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See what your WooCommerce store actually earns: product costs, refunds, payment fees, shipping costs and expenses in one profit report.

== Description ==

WooCommerce tells you what you sold. This plugin tells you what you kept.

It combines your sales with what each product cost you, payment gateway fees, shipping costs, refunds and business expenses, and turns them into a clear profit statement for any period.

= What you get =

* **Profit dashboard** – revenue, net profit, total costs, net profit margin and orders at a glance, compared with the previous period or the same period last year. A performance chart shows revenue and costs with net profit and margin by day, week or month, and a cost breakdown shows where the money goes.
* **Product costs** – a cost field for simple products and every variation, a bulk cost editor, a Cost column with Quick Edit on the Products list, and a full cost history. Changing a cost never rewrites the cost of past orders.
* **Import costs from a spreadsheet** – download every product with its current cost, fill in the cost column, upload it again and review every change before it is saved. Products are matched by ID or SKU.
* **Order profitability** – every order with revenue, discounts, refunds, product cost, shipping income and cost, gateway fee, contribution and margin. Open any order to see how its profit was calculated.
* **Loss-making orders** – orders that lost money are highlighted and can be shown on their own, and orders below your chosen margin are flagged. The dashboard tells you how many there were.
* **Product profitability** – profit and margin per product and per variation, including products you have since deleted.
* **Refunds handled correctly** – full, partial, quantity and amount-only refunds. Discounts and refunds are never counted twice. Product cost is only taken back for items returned to stock.
* **Payment gateway fees** – fixed and percentage rules per payment method, or the actual fee per order. Estimates are always labelled as estimates.
* **Shipping costs** – tracked separately from the shipping you charge. Rules per shipping method, or the actual courier cost per order.
* **Expenses** – advertising, salaries, rent, software and more, split into variable and running costs, with a guard against counting shipping or gateway costs twice.
* **Missing cost detection** – products without a cost are reported, never silently treated as free.
* **CSV export** – every report, protected against spreadsheet formula injection, with the same figures as the screen.

= Built to be trusted =

* Tax is never counted as revenue.
* Different currencies are reported separately and never added together.
* All money calculations use exact decimal arithmetic.
* Works with High-Performance Order Storage (HPOS) and classic order storage, block checkout and classic checkout.
* Orders are analysed in the background with Action Scheduler, so checkout is not slowed down.

= Privacy =

This plugin does not send any data to external services, does not load files from CDNs and does not track you. It stores no customer personal data: its reports use order numbers, dates and amounts only. Cost and profit data is only visible to users you allow (administrators and shop managers by default) and is removed from WooCommerce REST API responses.

= Third-party library =

The charts use [Chart.js](https://www.chartjs.org/) 4.6.3 (MIT licence), bundled in `assets/vendor/chart.umd.js`. Its unminified source is available at [github.com/chartjs/Chart.js](https://github.com/chartjs/Chart.js/tree/v4.6.3).

== Installation ==

1. Install and activate WooCommerce.
2. Install this plugin from Plugins → Add New, or upload the ZIP, and activate it.
3. Go to **Profit → Costs** and enter what each product costs you. Leave a cost empty if you do not know it; enter 0 only for items that are genuinely free.
4. Optional: in **Profit → Settings**, add your payment gateway fees and typical shipping costs.
5. Open **Profit → Dashboard**. Your existing orders are analysed in the background on activation; progress is shown on **Profit → Status**.

== Frequently Asked Questions ==

= Does it use WooCommerce's own Cost of Goods field? =

Yes. If you have enabled WooCommerce's Cost of Goods Sold feature, its costs are used first. Otherwise the plugin's own cost field is used. Costs maintained by other plugins are never overwritten.

= What happens when I change a product's cost? =

The new cost applies to orders placed from that moment on. Past orders keep the cost that applied when they were placed. The change is recorded in the product's cost history.

= Which date is a refund reported on? =

By default, on the day it was refunded (the same as WooCommerce Analytics). You can switch to the original order date on the dashboard or in Settings. All-time totals are identical either way.

= Is product cost reversed when I refund? =

Only for quantities WooCommerce restocked when you made the refund, because those items can be sold again. You can change this in Settings to "never" or "always".

= Why is net profit marked as estimated? =

Net profit includes the business expenses you enter and any gateway fees or shipping costs estimated from your rules. Enter actual amounts on an order to replace estimates.

= Do you combine different currencies? =

No. Each currency is reported separately. Product costs are entered in your store currency, so orders in other currencies show their costs as missing rather than guessing a conversion.

= Does deactivating the plugin delete my data? =

No. Data is only removed if you tick "Delete all data when the plugin is deleted" in Settings and then delete the plugin. WooCommerce orders and products are never touched.

== Screenshots ==

1. Profit dashboard: key figures and the performance chart.
2. Cost breakdown by type.
3. Profit statement with previous-period comparison.
4. Order profitability with cost sources.
5. Bulk product cost editor.

== Changelog ==

= 1.1.0 =
* New: import product costs from a CSV file, with a preview of every change before it is saved. Optionally applies the costs to past orders of products that never had a cost.
* New: download all products with their current costs as a CSV file.
* New: Cost column and Quick Edit field on the WooCommerce Products list.
* New: loss-making and low-margin order filter, row highlighting and a dashboard note. Set the low-margin level in Settings.
* New: Live Preview on WordPress.org with a demo shop.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.0 =
Import product costs from a spreadsheet, edit costs from the Products list, and find loss-making orders.

= 1.0.0 =
First release.
