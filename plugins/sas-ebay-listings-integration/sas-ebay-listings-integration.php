<?php
/**
 * Plugin Name: SAS eBay Listings Integration
 * Description: Synchronises active eBay seller listings into WooCommerce and powers the SAS eBay Listings page.
 * Version: 0.4.4
 * Author: Specialist Auction Services
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * WC requires at least: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SAS_EBAY_VERSION', '0.4.4');

require_once __DIR__ . '/includes/lister-guard.php'; // safety fixes for the eBay auto lister
require_once __DIR__ . '/includes/shipping-finder.php'; // WooCommerce > Shipping Finder: cheapest courier quotes
require_once __DIR__ . '/includes/mu-cleanup.php'; // one-time removal of leftover mu-plugin helpers (hash-checked)
define('SAS_EBAY_CRON_HOOK', 'sas_ebay_sync_cron');

final class SAS_EBay_Listings_Integration {
    private const OPTION = 'sas_ebay_settings';
    private const LOG_OPTION = 'sas_ebay_last_sync';

    public function __construct() {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_sas_ebay_sync_now', [$this, 'manual_sync']);
        add_action(SAS_EBAY_CRON_HOOK, [$this, 'cron_sync']);
        add_shortcode('sas_ebay_listings', [$this, 'shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'assets']);
    }

    public function admin_menu(): void {
        add_submenu_page(
            'woocommerce',
            'SAS eBay Listings',
            'SAS eBay Listings',
            'manage_woocommerce',
            'sas-ebay-listings',
            [$this, 'settings_page']
        );
    }

    public function register_settings(): void {
        register_setting('sas_ebay_group', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize_settings'],
            'default' => [],
        ]);
    }

    public function sanitize_settings($input): array {
        $existing = $this->settings();

        return [
            'seller_username' => sanitize_text_field($input['seller_username'] ?? ''),
            'client_id' => sanitize_text_field($input['client_id'] ?? ''),
            'client_secret' => !empty($input['client_secret'])
                ? sanitize_text_field($input['client_secret'])
                : ($existing['client_secret'] ?? ''),
            'marketplace' => in_array(($input['marketplace'] ?? ''), ['EBAY_GB', 'EBAY_US'], true)
                ? $input['marketplace']
                : 'EBAY_GB',
            'hide_missing' => !empty($input['hide_missing']) ? 'yes' : 'no',
        ];
    }

    private function settings(): array {
        return wp_parse_args((array) get_option(self::OPTION, []), [
            'seller_username' => '',
            'client_id' => '',
            'client_secret' => '',
            'marketplace' => 'EBAY_GB',
            'hide_missing' => 'yes',
        ]);
    }

    public function settings_page(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $settings = $this->settings();
        $last = (array) get_option(self::LOG_OPTION, []);
        ?>
        <div class="wrap">
            <h1>SAS eBay Listings Integration</h1>
            <p>Synchronises active eBay listings into WooCommerce and displays them with the <code>[sas_ebay_listings]</code> shortcode.</p>

            <?php if (!empty($_GET['sas_ebay_sync'])): ?>
                <div class="notice notice-<?php echo esc_attr($_GET['sas_ebay_sync'] === 'success' ? 'success' : 'error'); ?> is-dismissible">
                    <p><?php echo esc_html($_GET['message'] ?? 'Sync finished.'); ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('sas_ebay_group'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="sas-ebay-seller">eBay seller username</label></th>
                        <td><input id="sas-ebay-seller" class="regular-text" name="<?php echo esc_attr(self::OPTION); ?>[seller_username]" value="<?php echo esc_attr($settings['seller_username']); ?>" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sas-ebay-client-id">Production Client ID</label></th>
                        <td><input id="sas-ebay-client-id" class="regular-text" name="<?php echo esc_attr(self::OPTION); ?>[client_id]" value="<?php echo esc_attr($settings['client_id']); ?>" autocomplete="off" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sas-ebay-client-secret">Production Client Secret</label></th>
                        <td>
                            <input id="sas-ebay-client-secret" type="password" class="regular-text" name="<?php echo esc_attr(self::OPTION); ?>[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo $settings['client_secret'] ? esc_attr('Saved — leave blank to keep it') : ''; ?>">
                            <p class="description">Stored in WordPress options and never displayed back in the browser.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Marketplace</th>
                        <td>
                            <select name="<?php echo esc_attr(self::OPTION); ?>[marketplace]">
                                <option value="EBAY_GB" <?php selected($settings['marketplace'], 'EBAY_GB'); ?>>eBay UK</option>
                                <option value="EBAY_US" <?php selected($settings['marketplace'], 'EBAY_US'); ?>>eBay US</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Ended or missing listings</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[hide_missing]" value="1" <?php checked($settings['hide_missing'], 'yes'); ?>> Hide products no longer returned by eBay</label></td>
                    </tr>
                </table>
                <?php submit_button('Save eBay settings'); ?>
            </form>

            <hr>
            <h2>Manual synchronisation</h2>
            <p>The automatic sync runs hourly. Use this button after changing credentials or publishing a new eBay listing.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sas_ebay_sync_now">
                <?php wp_nonce_field('sas_ebay_sync_now'); ?>
                <?php submit_button('Sync eBay listings now', 'secondary', 'submit', false); ?>
            </form>

            <?php if ($last): ?>
                <h2>Last sync</h2>
                <table class="widefat striped" style="max-width:720px">
                    <tbody>
                    <tr><td>Time</td><td><?php echo esc_html($last['time'] ?? ''); ?></td></tr>
                    <tr><td>Status</td><td><?php echo esc_html($last['status'] ?? ''); ?></td></tr>
                    <tr><td>Listings received</td><td><?php echo esc_html((string)($last['received'] ?? 0)); ?></td></tr>
                    <tr><td>Products created</td><td><?php echo esc_html((string)($last['created'] ?? 0)); ?></td></tr>
                    <tr><td>Products updated</td><td><?php echo esc_html((string)($last['updated'] ?? 0)); ?></td></tr>
                    <tr><td>Products hidden</td><td><?php echo esc_html((string)($last['hidden'] ?? 0)); ?></td></tr>
                    <tr><td>Message</td><td><?php echo esc_html($last['message'] ?? ''); ?></td></tr>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    public function manual_sync(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('You are not allowed to run this synchronisation.');
        }

        check_admin_referer('sas_ebay_sync_now');

        try {
            $result = $this->sync();
            $url = add_query_arg([
                'page' => 'sas-ebay-listings',
                'sas_ebay_sync' => 'success',
                'message' => sprintf(
                    'Sync complete: %d received, %d created, %d updated and %d hidden.',
                    $result['received'],
                    $result['created'],
                    $result['updated'],
                    $result['hidden']
                ),
            ], admin_url('admin.php'));
        } catch (Throwable $e) {
            $this->record_failure($e->getMessage());
            $url = add_query_arg([
                'page' => 'sas-ebay-listings',
                'sas_ebay_sync' => 'error',
                'message' => $e->getMessage(),
            ], admin_url('admin.php'));
        }

        wp_safe_redirect($url);
        exit;
    }

    /**
     * Hourly cron entry point. Failures are recorded instead of being thrown,
     * so a missing setting or an eBay outage no longer causes a fatal error.
     */
    public function cron_sync(): void {
        try {
            $this->sync();
        } catch (Throwable $e) {
            $this->record_failure($e->getMessage());
        }
    }

    private function record_failure(string $message): void {
        update_option(self::LOG_OPTION, [
            'time' => gmdate(DATE_ATOM),
            'status' => 'error',
            'received' => 0,
            'created' => 0,
            'updated' => 0,
            'hidden' => 0,
            'message' => $message,
        ], false);
    }

    private function access_token(): string {
        $cached = get_transient('sas_ebay_app_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $settings = $this->settings();
        if (!$settings['client_id'] || !$settings['client_secret']) {
            throw new RuntimeException('The eBay Production Client ID and Client Secret have not been configured.');
        }

        $response = wp_remote_post('https://api.ebay.com/identity/v1/oauth2/token', [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($settings['client_id'] . ':' . $settings['client_secret']),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body' => [
                'grant_type' => 'client_credentials',
                'scope' => 'https://api.ebay.com/oauth/api_scope',
            ],
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException('eBay authentication failed: ' . $response->get_error_message());
        }

        $status = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($status < 200 || $status >= 300 || empty($data['access_token'])) {
            throw new RuntimeException('eBay authentication failed: ' . ($data['error_description'] ?? 'HTTP ' . $status));
        }

        $ttl = max(60, ((int)($data['expires_in'] ?? 7200)) - 300);
        set_transient('sas_ebay_app_token', $data['access_token'], $ttl);

        return $data['access_token'];
    }

    private function fetch_items(): array {
        $settings = $this->settings();
        if (!$settings['seller_username']) {
            throw new RuntimeException('The eBay seller username has not been configured.');
        }

        $token = $this->access_token();
        $items = [];
        $offset = 0;
        $limit = 200;

        do {
            // The Browse search needs a keyword or category. Category 0 with the
            // sellers and buyingOptions filters returns every active listing for the seller.
            $query = [
                'category_ids' => '0',
                'filter' => 'sellers:{' . $settings['seller_username'] . '},buyingOptions:{AUCTION|FIXED_PRICE}',
                'limit' => $limit,
                'offset' => $offset,
            ];

            $url = 'https://api.ebay.com/buy/browse/v1/item_summary/search?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $response = wp_remote_get($url, [
                'timeout' => 45,
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'X-EBAY-C-MARKETPLACE-ID' => $settings['marketplace'],
                    'Accept' => 'application/json',
                ],
            ]);

            if (is_wp_error($response)) {
                throw new RuntimeException('eBay listing request failed: ' . $response->get_error_message());
            }

            $status = wp_remote_retrieve_response_code($response);
            $data = json_decode(wp_remote_retrieve_body($response), true);

            if ($status < 200 || $status >= 300) {
                $message = $data['errors'][0]['message'] ?? ('HTTP ' . $status);
                throw new RuntimeException('eBay listing request failed: ' . $message);
            }

            $page_items = is_array($data['itemSummaries'] ?? null) ? $data['itemSummaries'] : [];
            $items = array_merge($items, $page_items);

            $total = (int)($data['total'] ?? count($items));
            $offset += $limit;
        } while ($offset < $total && count($page_items) === $limit && $offset < 10000);

        return $items;
    }

    public function sync(): array {
        if (!class_exists('WooCommerce') || !function_exists('wc_get_product')) {
            throw new RuntimeException('WooCommerce must be active.');
        }

        $items = $this->fetch_items();
        $seen = [];
        $created = 0;
        $updated = 0;

        foreach ($items as $item) {
            $item_id = sanitize_text_field($item['itemId'] ?? '');
            if (!$item_id) {
                continue;
            }

            $seen[] = $item_id;
            // Second eBay listing of an asset that already has a website product: keep linked, never copy.
            if (preg_match('/(\d{10,})/', $item_id, $am) && isset(((array) get_option('sas_ebay_item_aliases', []))[$am[1]])) {
                $updated++;
                continue;
            }
            $title = sanitize_text_field($item['title'] ?? 'eBay listing');
            $url = esc_url_raw($item['itemWebUrl'] ?? '');

            $existing_id = $this->find_product_by_item_id($item_id);
            if (!$existing_id) {
                $existing_id = $this->find_site_product_for_item($item, $title);
            }

            $product = $existing_id ? wc_get_product($existing_id) : new WC_Product_External();

            if (!$product) {
                continue;
            }

            // A product sold directly on this site that is also listed on eBay:
            // link it to the listing without changing its type, price or stock.
            if (!$product->is_type('external')) {
                update_post_meta($existing_id, '_sas_ebay_listing', 'yes');
                update_post_meta($existing_id, '_sas_ebay_item_id', $item_id);
                update_post_meta($existing_id, '_sas_ebay_url', $url);
                update_post_meta($existing_id, '_sas_ebay_last_sync', gmdate(DATE_ATOM));
                $updated++;
                continue;
            }

            $currency = sanitize_text_field($item['price']['currency'] ?? 'GBP');
            $price = wc_format_decimal($item['price']['value'] ?? '0');
            $image_url = esc_url_raw($item['image']['imageUrl'] ?? '');

            $product->set_name($title);
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_product_url($url);
            $product->set_button_text('View on eBay');
            $product->set_regular_price($price);
            $product->set_price($price);
            $product->set_stock_status('instock');

            if (!$existing_id) {
                $product->set_sku('EBAY-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $item_id));
            }

            $product_id = $product->save();

            update_post_meta($product_id, '_sas_ebay_listing', 'yes');
            update_post_meta($product_id, '_sas_ebay_item_id', $item_id);
            update_post_meta($product_id, '_sas_ebay_currency', $currency);
            update_post_meta($product_id, '_sas_ebay_last_sync', gmdate(DATE_ATOM));
            update_post_meta($product_id, '_sas_ebay_end_date', sanitize_text_field($item['itemEndDate'] ?? ''));

            if ($image_url && !$product->get_image_id()) {
                $attachment_id = $this->sideload_image($image_url, $product_id, $title);
                if ($attachment_id) {
                    $product->set_image_id($attachment_id);
                    $product->save();
                }
            }

            $existing_id ? $updated++ : $created++;
        }

        // Never hide everything because eBay returned an empty list.
        $hidden = $items ? $this->hide_missing($seen) : 0;

        $result = [
            'received' => count($items),
            'created' => $created,
            'updated' => $updated,
            'hidden' => $hidden,
        ];

        update_option(self::LOG_OPTION, [
            'time' => gmdate(DATE_ATOM),
            'status' => 'success',
            'received' => $result['received'],
            'created' => $created,
            'updated' => $updated,
            'hidden' => $hidden,
            'message' => 'eBay synchronisation completed successfully.',
        ], false);

        return $result;
    }

    private function find_product_by_item_id(string $item_id): int {
        $ids = get_posts([
            'post_type' => 'product',
            'post_status' => 'any',
            'fields' => 'ids',
            'posts_per_page' => 1,
            'meta_key' => '_sas_ebay_item_id',
            'meta_value' => $item_id,
        ]);

        return $ids ? (int)$ids[0] : 0;
    }

    /**
     * Finds a published site product for an eBay listing: first by the eBay
     * item number stored in any product field, then by an identical title.
     */
    private function find_site_product_for_item(array $item, string $title): int {
        $legacy_id = sanitize_text_field((string)($item['legacyItemId'] ?? ''));

        if ($legacy_id !== '') {
            $ids = get_posts([
                'post_type' => 'product',
                'post_status' => 'publish',
                'fields' => 'ids',
                'posts_per_page' => 1,
                'meta_query' => [
                    [
                        'value' => $legacy_id,
                    ],
                ],
            ]);

            if ($ids) {
                return (int)$ids[0];
            }
        }

        if ($title !== '') {
            $ids = get_posts([
                'post_type' => 'product',
                'post_status' => 'publish',
                'fields' => 'ids',
                'posts_per_page' => 1,
                'title' => $title,
            ]);

            if ($ids) {
                return (int)$ids[0];
            }
        }

        return 0;
    }

    private function hide_missing(array $seen): int {
        $settings = $this->settings();
        if ($settings['hide_missing'] !== 'yes') {
            return 0;
        }

        $query = new WP_Query([
            'post_type' => 'product',
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'fields' => 'ids',
            'posts_per_page' => -1,
            'meta_key' => '_sas_ebay_listing',
            'meta_value' => 'yes',
            'no_found_rows' => true,
        ]);

        $hidden = 0;

        foreach ($query->posts as $product_id) {
            $item_id = (string)get_post_meta($product_id, '_sas_ebay_item_id', true);
            if ($item_id && !in_array($item_id, $seen, true)) {
                $product = wc_get_product($product_id);

                // Site products stay for sale here; they only leave the eBay Listings page.
                if ($product && !$product->is_type('external')) {
                    update_post_meta($product_id, '_sas_ebay_listing', 'no');
                    continue;
                }

                if ($product && $product->get_catalog_visibility() !== 'hidden') {
                    $product->set_catalog_visibility('hidden');
                    $product->set_stock_status('outofstock');
                    $product->save();
                    update_post_meta($product_id, '_sas_ebay_missing_since', gmdate(DATE_ATOM));
                    $hidden++;
                }
            }
        }

        return $hidden;
    }

    private function sideload_image(string $url, int $product_id, string $title): int {
        if (!function_exists('media_sideload_image')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $attachment_id = media_sideload_image($url, $product_id, $title, 'id');
        return is_wp_error($attachment_id) ? 0 : (int)$attachment_id;
    }

    public function shortcode($atts): string {
        if (!function_exists('wc_get_template')) {
            return '';
        }

        $atts = shortcode_atts([
            'columns' => 3,
            'limit' => 24,
        ], $atts, 'sas_ebay_listings');

        $query = new WP_Query([
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => max(1, (int)$atts['limit']),
            'meta_query' => [
                [
                    'key' => '_sas_ebay_listing',
                    'value' => 'yes',
                ],
                [
                    'key' => '_visibility',
                    'compare' => 'NOT EXISTS',
                ],
            ],
            'tax_query' => [
                [
                    'taxonomy' => 'product_visibility',
                    'field' => 'name',
                    'terms' => ['exclude-from-catalog'],
                    'operator' => 'NOT IN',
                ],
            ],
        ]);

        ob_start();

        // WooCommerce styles product grids only inside a .woocommerce wrapper.
        echo '<div class="woocommerce sas-ebay-listings">';

        if ($query->have_posts()) {
            wc_set_loop_prop('columns', max(1, min(4, (int)$atts['columns'])));
            woocommerce_product_loop_start();

            while ($query->have_posts()) {
                $query->the_post();
                wc_get_template_part('content', 'product');
            }

            woocommerce_product_loop_end();
        } else {
            echo '<p class="sas-ebay-empty">No active eBay listings are available at present.</p>';
        }

        echo '</div>';

        wp_reset_postdata();
        return (string)ob_get_clean();
    }

    public function assets(): void {
        if (is_page('ebay-listings')) {
            wp_enqueue_style(
                'sas-ebay-listings',
                plugins_url('assets/ebay-listings.css', __FILE__),
                [],
                SAS_EBAY_VERSION
            );
        }
    }
}

register_activation_hook(__FILE__, static function (): void {
    if (!wp_next_scheduled(SAS_EBAY_CRON_HOOK)) {
        wp_schedule_event(time() + 300, 'hourly', SAS_EBAY_CRON_HOOK);
    }
});

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook(SAS_EBAY_CRON_HOOK);
});

add_action('plugins_loaded', static function (): void {
    new SAS_EBay_Listings_Integration();
});
