<?php
/**
 * Plugin Name: SAS eBay Product Importer
 * Description: Imports the three approved SAS eBay listing descriptions and images into WooCommerce, preserving product names, SKUs, prices and publication status.
 * Version: 0.1.2
 * Author: Specialist Auction Services
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

define('SAS_EBAY_IMPORT_VERSION', '0.1.2');
define('SAS_EBAY_IMPORT_FILE', __FILE__);
define('SAS_EBAY_IMPORT_DIR', plugin_dir_path(__FILE__));
define('SAS_EBAY_IMPORT_URL', plugin_dir_url(__FILE__));

require_once SAS_EBAY_IMPORT_DIR . 'includes/class-sas-ebay-importer.php';

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__('SAS eBay Product Importer requires WooCommerce.', 'sas-ebay-importer');
            echo '</p></div>';
        });
        return;
    }

    SAS_EBay_Product_Importer::instance();
}, 20);
