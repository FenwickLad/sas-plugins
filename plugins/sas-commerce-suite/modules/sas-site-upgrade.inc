<?php
/**
 * SAS site upgrade (Jan 2027):
 *  - shop categories (6 homepage sectors), AI-assigned, also for new products
 *  - older eBay items become real website products (linked, own price, stock)
 *  - eBay stock follows website sales for Trading-API (hand-made) listings
 *  - homepage: latest products, shorter, links to the shop
 *  - shop: newest first, search + category filter
 *  - product page: condition, postage, returns, eBay link
 *  - checkout: "UK delivery" priced from each item's postage charge
 *  - read-only diagnostics page
 */
defined('ABSPATH') || exit;

/** SAS VAT rule: items priced £1,500 and over are sold plus VAT; under £1,500 include VAT. */
if (!function_exists('sas_price_excludes_vat')) {
    function sas_price_excludes_vat($price) { return (float) $price >= 1500; }
}

class SAS_Site_Upgrade {
    const CATS = array(
        'commercial-equipment'          => array('Commercial Equipment', 'Business, catering, hygiene and cleaning equipment, fixtures, fittings and operational kit.'),
        'industrial-machinery'          => array('Industrial Machinery & Tools', 'Welding, workshop and industrial tools, machinery, plant and consumables.'),
        'vehicles-automotive'           => array('Vehicles & Automotive', 'Vehicle parts, caravan and camping equipment, tyres, trims and automotive accessories.'),
        'technology-specialist-systems' => array('Technology & Electrical', 'Electrical, electronic, lighting, power, networking and specialist technical systems.'),
        'storage-infrastructure'        => array('Storage, Garden & Infrastructure', 'Storage, racking, garden, building and infrastructure items.'),
        'unique-bespoke-assets'         => array('Unique & Bespoke Assets', 'One-off installations, large specialist systems and anything that fits nowhere else.'),
    );
    const WEB_RATIO = 0.85; // website price for converted eBay items = eBay price x this

    public static function init() {
        add_action('admin_menu', function () {
            add_submenu_page('woocommerce', 'SAS Site Upgrade', 'SAS Site Upgrade', 'manage_woocommerce', 'sas-site-upgrade', array(__CLASS__, 'page'));
        }, 62);
        add_action('init', array(__CLASS__, 'maybe_migrate'), 30);
        add_action('init', array(__CLASS__, 'clean_old_descriptions'), 31);
        add_action('init', function () {
            if (get_option('sas_returns_20270101')) return;
            update_option('sas_returns_20270101', 1, false);
            foreach (array(77, 79) as $id) update_post_meta($id, '_sas_returns_policy', '14_buyer');
        }, 32);
        add_action('sas_site_upgrade_step', array(__CLASS__, 'run_step'));
        add_action('sas_classify_one', array(__CLASS__, 'classify_one'));
        add_action('transition_post_status', array(__CLASS__, 'on_publish'), 20, 3);
        add_action('woocommerce_product_set_stock', array(__CLASS__, 'push_trading_stock'));
        add_action('sas_trading_stock_one', array(__CLASS__, 'trading_stock_one'));

        // Front end
        add_filter('woocommerce_default_catalog_orderby', function () { return 'date'; });
        add_action('woocommerce_before_shop_loop', array(__CLASS__, 'shop_toolbar'), 5);
        add_action('woocommerce_single_product_summary', array(__CLASS__, 'product_facts'), 25);
        add_action('wp_head', array(__CLASS__, 'front_css'), 99);
        add_filter('woocommerce_product_tabs', function ($tabs) { unset($tabs['reviews']); return $tabs; }, 98);

        // Checkout postage
        add_action('woocommerce_shipping_init', array(__CLASS__, 'shipping_class'));
        add_action('woocommerce_cart_calculate_fees', array(__CLASS__, 'vat_fee'));
        add_filter('woocommerce_get_price_suffix', function ($suffix, $product) { return sas_price_excludes_vat($product->get_price()) ? ' <small class="sas-exvat">+ VAT</small>' : $suffix; }, 10, 2);
        add_filter('woocommerce_shipping_methods', function ($m) { $m['sas_item_postage'] = 'SAS_Item_Postage_Method'; return $m; });
    }

    /* ================= migration ================= */
    public static function maybe_migrate() {
        if (get_option('sas_site_upgrade_20270101')) return;
        update_option('sas_site_upgrade_20270101', current_time('mysql'), false);
        self::log('Upgrade started.');
        self::ensure_cats();
        self::homepage();
        self::add_shipping_method();
        $steps = array('convert', 'classify', 'cleanup');
        update_option('sas_site_upgrade_steps', $steps, false);
        wp_schedule_single_event(time() + 5, 'sas_site_upgrade_step');
    }

    public static function run_step() {
        $steps = (array) get_option('sas_site_upgrade_steps', array());
        if (!$steps) return;
        $step = array_shift($steps);
        update_option('sas_site_upgrade_steps', $steps, false);
        @set_time_limit(300);
        try {
            if ($step === 'convert') self::convert_all();
            if ($step === 'classify') self::classify_all();
            if ($step === 'cleanup') self::cleanup();
        } catch (Throwable $e) { self::log('Step ' . $step . ' failed: ' . $e->getMessage()); }
        if ($steps) wp_schedule_single_event(time() + 5, 'sas_site_upgrade_step');
        else self::log('Upgrade finished.');
    }

    public static function log($m) {
        $l = (array) get_option('sas_site_upgrade_log', array());
        array_unshift($l, current_time('mysql') . '  ' . $m);
        update_option('sas_site_upgrade_log', array_slice($l, 0, 120), false);
    }

    /* ---------- categories ---------- */
    public static function ensure_cats() {
        $ids = array();
        foreach (self::CATS as $slug => $c) {
            $t = get_term_by('slug', $slug, 'product_cat');
            if (!$t) { $r = wp_insert_term($c[0], 'product_cat', array('slug' => $slug, 'description' => $c[1])); $ids[$slug] = is_wp_error($r) ? 0 : (int) $r['term_id']; }
            else $ids[$slug] = (int) $t->term_id;
        }
        return $ids;
    }

    private static function claude($prompt, $max = 3000) {
        $key = trim((string) get_option('sas_anthropic_api_key', ''));
        if ($key === '') return new WP_Error('nokey', 'No Claude key');
        $model = trim((string) get_option('sas_intake_claude_model', '')) ?: 'claude-sonnet-5-6';
        $res = wp_remote_post('https://api.anthropic.com/v1/messages', array('timeout' => 120,
            'headers' => array('x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'),
            'body' => wp_json_encode(array('model' => $model, 'max_tokens' => $max, 'messages' => array(array('role' => 'user', 'content' => $prompt))))));
        if (is_wp_error($res)) return $res;
        $b = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200) return new WP_Error('api', $b['error']['message'] ?? 'HTTP error');
        $t = ''; foreach ((array) ($b['content'] ?? array()) as $c) if (($c['type'] ?? '') === 'text') $t .= $c['text'];
        if (preg_match('/\{.*\}/s', $t, $m)) $t = $m[0];
        $j = json_decode($t, true);
        return is_array($j) ? $j : new WP_Error('json', 'Unreadable AI reply');
    }

    private static function cat_prompt_list() {
        $s = ''; foreach (self::CATS as $slug => $c) $s .= "- $slug: {$c[0]} ({$c[1]})\n"; return $s;
    }

    private static function needs_cat($pid) {
        $terms = wp_get_post_terms($pid, 'product_cat', array('fields' => 'slugs'));
        return !array_intersect((array) $terms, array_keys(self::CATS));
    }

    private static function set_cat($pid, $slug) {
        if (!isset(self::CATS[$slug])) return false;
        $ids = self::ensure_cats();
        wp_set_object_terms($pid, array($ids[$slug]), 'product_cat', false); // replaces "uncategorized"
        if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($pid);
        return true;
    }

    public static function classify_all() {
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids'));
        $todo = array();
        foreach ($ids as $id) if (self::needs_cat($id)) $todo[$id] = get_the_title($id) . ' | eBay category: ' . (string) get_post_meta($id, '_sas_ebay_category_name', true);
        if (!$todo) { self::log('Categories: nothing to assign.'); return; }
        foreach (array_chunk($todo, 40, true) as $chunk) {
            $lines = ''; foreach ($chunk as $id => $t) $lines .= $id . ': ' . $t . "\n";
            $r = self::claude("Put each shop product into exactly one of these website categories:\n" . self::cat_prompt_list() . "\nProducts (id: title | eBay category):\n$lines\nReply with JSON only: {\"<id>\": \"<category-slug>\", ...}");
            if (is_wp_error($r)) { self::log('Categories AI error: ' . $r->get_error_message()); foreach ($chunk as $id => $t) wp_schedule_single_event(time() + 60, 'sas_classify_one', array($id)); continue; }
            $n = 0; foreach ($r as $id => $slug) if (isset($chunk[(int) $id]) && self::set_cat((int) $id, (string) $slug)) $n++;
            self::log('Categories assigned: ' . $n . ' of ' . count($chunk) . '.');
        }
    }

    public static function on_publish($new, $old, $post) {
        if ($new !== 'publish' || $post->post_type !== 'product') return;
        if (!self::needs_cat($post->ID)) return;
        if (!wp_next_scheduled('sas_classify_one', array($post->ID))) wp_schedule_single_event(time() + 30, 'sas_classify_one', array($post->ID));
    }

    public static function classify_one($pid) {
        $pid = (int) $pid;
        if (!$pid || !self::needs_cat($pid)) return;
        $r = self::claude("Put this shop product into exactly one of these website categories:\n" . self::cat_prompt_list() . "\nProduct: " . get_the_title($pid) . ' | eBay category: ' . get_post_meta($pid, '_sas_ebay_category_name', true) . "\nReply with JSON only: {\"category\": \"<slug>\"}", 200);
        if (is_wp_error($r) || !self::set_cat($pid, (string) ($r['category'] ?? ''))) self::set_cat($pid, 'unique-bespoke-assets');
    }

    /* ---------- eBay Trading helper ---------- */
    private static function trading($call, $inner) {
        if (!class_exists('SAS_Ebay_Connector')) return new WP_Error('noconn', 'eBay connector missing');
        $token = SAS_Ebay_Connector::get_access_token();
        if (is_wp_error($token)) return $token;
        $xml = '<?xml version="1.0" encoding="utf-8"?><' . $call . 'Request xmlns="urn:ebay:apis:eBLBaseComponents">' . $inner . '</' . $call . 'Request>';
        $r = wp_remote_post('https://api.ebay.com/ws/api.dll', array('timeout' => 40, 'headers' => array('X-EBAY-API-SITEID' => '3', 'X-EBAY-API-COMPATIBILITY-LEVEL' => '1349', 'X-EBAY-API-CALL-NAME' => $call, 'X-EBAY-API-IAF-TOKEN' => $token, 'Content-Type' => 'text/xml'), 'body' => $xml));
        if (is_wp_error($r)) return $r;
        $sx = @simplexml_load_string(wp_remote_retrieve_body($r));
        if (!$sx) return new WP_Error('trading', $call . ': unreadable reply');
        if ((string) $sx->Ack === 'Failure') return new WP_Error('trading', $call . ': ' . (string) $sx->Errors->LongMessage);
        return $sx;
    }

    private static function legacy_item_id($pid) {
        $v = (string) get_post_meta($pid, '_sas_ebay_item_id', true);
        if (preg_match('/(\d{10,})/', $v, $m)) return $m[1];
        return '';
    }

    /* ---------- convert the older items ---------- */
    public static function convert_all() {
        $ids = array(946, 948, 950, 77, 79);
        foreach ($ids as $pid) {
            $r = self::convert_one($pid);
            self::log('#' . $pid . ': ' . (is_wp_error($r) ? 'ERROR ' . $r->get_error_message() : $r));
        }
        // Biosphere: #952 duplicates #77 (same asset, second eBay listing). Keep the link, bin the copy.
        $dup = wc_get_product(952);
        if ($dup && $dup->is_type('external')) {
            $aliases = (array) get_option('sas_ebay_item_aliases', array());
            $aliases['257645950095'] = 77;
            update_option('sas_ebay_item_aliases', $aliases, false);
            update_post_meta(77, '_sas_ebay_url_2', (string) $dup->get_product_url());
            wp_trash_post(952);
            self::log('#952 (duplicate Biosphere) moved to Bin; its eBay listing 257645950095 is now linked to #77.');
        }
    }

    public static function convert_one($pid) {
        $p = wc_get_product($pid);
        if (!$p) return new WP_Error('nop', 'not found');
        $item = self::legacy_item_id($pid);
        if (!$item) return new WP_Error('noitem', 'no eBay item id');
        $sx = self::trading('GetItem', '<ItemID>' . $item . '</ItemID><DetailLevel>ReturnAll</DetailLevel><IncludeItemSpecifics>true</IncludeItemSpecifics>');
        if (is_wp_error($sx)) return $sx;
        $it = $sx->Item;
        $ebay_price = (float) $it->SellingStatus->CurrentPrice;
        $avail = max(0, (int) $it->Quantity - (int) $it->SellingStatus->QuantitySold);
        $was_external = $p->is_type('external');
        $url = $was_external ? (string) $p->get_product_url() : (string) get_post_meta($pid, '_sas_ebay_url', true);
        if (!$url) $url = 'https://www.ebay.co.uk/itm/' . $item;

        if ($was_external) {
            wp_set_object_terms($pid, 'simple', 'product_type');
            delete_post_meta($pid, '_product_url');
            delete_post_meta($pid, '_button_text');
            wc_delete_product_transients($pid);
            $p = new WC_Product_Simple($pid);
            $p->set_name((string) $it->Title);
            $desc = (string) $it->Description;
            $desc = preg_replace('#<(meta|title)[^>]*>.*?</title>|<meta[^>]*>#is', '', $desc);
            $p->set_description(wp_kses_post($desc));
            $web = floor($ebay_price * self::WEB_RATIO);
            $p->set_regular_price(wc_format_decimal($web, 2));
            $p->set_sku('SAS-EBAY-' . $item);
            // Photos from the eBay listing
            $urls = array(); foreach ($it->PictureDetails->PictureURL as $u) $urls[] = (string) $u;
            if ($urls) {
                require_once ABSPATH . 'wp-admin/includes/media.php'; require_once ABSPATH . 'wp-admin/includes/file.php'; require_once ABSPATH . 'wp-admin/includes/image.php';
                $att = array();
                foreach (array_slice($urls, 0, 24) as $i => $u) {
                    $u = preg_replace('#\$_\d+\.#', '$_57.', $u);
                    $tmp = download_url($u, 60);
                    if (is_wp_error($tmp)) continue;
                    $file = array('name' => sanitize_title(mb_substr((string) $it->Title, 0, 50)) . '-' . ($i + 1) . '.jpg', 'tmp_name' => $tmp);
                    $aid = media_handle_sideload($file, $pid, (string) $it->Title);
                    if (is_wp_error($aid)) { @unlink($tmp); continue; }
                    $att[] = (int) $aid;
                }
                if ($att) { $p->set_image_id(array_shift($att)); $p->set_gallery_image_ids($att); }
            }
            $cond = (string) $it->ConditionDisplayName;
            if ($cond && !get_post_meta($pid, '_sas_condition_label', true)) update_post_meta($pid, '_sas_condition_label', $cond);
        }
        $p->set_manage_stock(true);
        $p->set_stock_quantity(max(1, $avail));
        $p->set_stock_status('instock');
        $p->set_catalog_visibility('visible');
        $p->set_status('publish');
        $p->save();
        update_post_meta($pid, '_sas_ebay_price', wc_format_decimal($ebay_price, 2));
        update_post_meta($pid, '_sas_ebay_url', esc_url_raw($url));
        update_post_meta($pid, '_sas_ebay_listing', 'yes');
        update_post_meta($pid, '_sas_trading_listing', $item);
        if (!get_post_meta($pid, '_sas_ebay_shipping_cost', true)) {
            $sc = isset($it->ShippingDetails->ShippingServiceOptions->ShippingServiceCost) ? (string) $it->ShippingDetails->ShippingServiceOptions->ShippingServiceCost : '';
            if ($sc !== '' && (float) $sc > 0) update_post_meta($pid, '_sas_ebay_shipping_cost', wc_format_decimal($sc, 2));
        }
        return ($was_external ? 'converted to a website product' : 'linked') . ' — website £' . $p->get_regular_price() . ', eBay £' . number_format($ebay_price, 2) . ', stock ' . max(1, $avail);
    }

    /* Website copies of the old hand-made eBay descriptions: drop the eBay-only bits. */
    public static function clean_old_descriptions() {
        if (get_option('sas_clean_olddesc_20270101')) return;
        update_option('sas_clean_olddesc_20270101', current_time('mysql'), false);
        foreach (array(946, 948, 950, 77, 79) as $pid) {
            $p = wc_get_product($pid); if (!$p) continue;
            $d = $p->get_description(); $o = $d;
            if (class_exists('DOMDocument') && $d !== '') {
                $doc = new DOMDocument(); libxml_use_internal_errors(true);
                $doc->loadHTML('<?xml encoding="utf-8"?><div id="sasroot">' . $d . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                $xp = new DOMXPath($doc);
                $kill = array();
                foreach ($xp->query('//div') as $div) {
                    $t = trim(preg_replace('/\s+/', ' ', $div->textContent));
                    if (stripos($t, 'VAT INFORMATION') === 0 && strlen($t) < 400) $kill[] = $div;
                    elseif ($xp->query('./img[contains(@src,"specialist-auction-services-logo")]', $div)->length) $kill[] = $div;
                }
                foreach ($kill as $k) if ($k->parentNode) $k->parentNode->removeChild($k);
                $root = $doc->getElementById('sasroot'); $out = '';
                foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
                $d = $out;
            }
            $d = preg_replace('/through eBay Messages|via eBay Messages|using eBay Messages/i', 'via our Contact page', $d);
            $d = str_ireplace(array('Please message us through eBay', 'message us on eBay'), array('Please contact us', 'contact us'), $d);
            if ($d !== $o) { $p->set_description(wp_kses_post($d)); $p->save(); self::log('#' . $pid . ': website description tidied (eBay VAT box, logo header and eBay Messages wording removed).'); }
        }
    }

    /* ---------- website sale -> eBay quantity (hand-made listings) ---------- */
    public static function push_trading_stock($product) {
        $pid = $product->get_id();
        if (!get_post_meta($pid, '_sas_trading_listing', true)) return;
        if (!wp_next_scheduled('sas_trading_stock_one', array($pid))) wp_schedule_single_event(time() + 10, 'sas_trading_stock_one', array($pid));
    }

    public static function trading_stock_one($pid) {
        $pid = (int) $pid; $item = (string) get_post_meta($pid, '_sas_trading_listing', true);
        $p = wc_get_product($pid); if (!$p || !$item) return;
        $qty = max(0, (int) $p->get_stock_quantity());
        $ids = array($item); foreach ((array) get_option('sas_ebay_item_aliases', array()) as $alias => $target) if ((int) $target === $pid) $ids[] = (string) $alias;
        foreach ($ids as $id) {
            if ($qty > 0) $r = self::trading('ReviseInventoryStatus', '<InventoryStatus><ItemID>' . $id . '</ItemID><Quantity>' . $qty . '</Quantity></InventoryStatus>');
            else $r = new WP_Error('sold_out', 'Sold out on the website — please end eBay listing ' . $id . ' so it cannot sell twice.');
            $msg = 'eBay ' . $id . ' → quantity ' . $qty . ': ' . (is_wp_error($r) ? 'FAILED ' . $r->get_error_message() : 'done');
            self::log($msg);
            if (is_wp_error($r)) wp_mail(get_option('admin_email'), 'SAS: update eBay stock by hand', "Website stock for \"" . $p->get_name() . "\" is now $qty but eBay listing $id could not be updated automatically.\n\n" . $r->get_error_message());
        }
    }

    /* ---------- homepage ---------- */
    public static function homepage() {
        $front = (int) get_option('page_on_front');
        $raw = (string) get_post_meta($front, '_elementor_data', true);
        if (!$raw) { self::log('Homepage: no Elementor data, skipped.'); return; }
        if (!get_option('sas_home_backup_20270101')) update_option('sas_home_backup_20270101', array('elementor' => $raw, 'content' => get_post_field('post_content', $front)), false);
        $data = json_decode($raw, true);
        if (!is_array($data)) { self::log('Homepage: unreadable Elementor data.'); return; }
        $drop = array('Built for assets that need more than a basic listing', 'Register, browse and be ready');
        $fix = function ($html) {
            $html = preg_replace('/\[products ids="77,78,79" limit="\d+" columns="\d+" orderby="id" order="ASC"/', '[products limit="8" columns="4" orderby="date" order="DESC"', $html);
            $html = str_replace('href="/auctions/"', 'href="/shop/"', $html);
            $html = preg_replace('#href="/shop/"([^>]*)>(\s*Browse live auctions)#', 'href="/auctions/"$1>$2', $html);
            $html = str_replace(array('View Live Auctions', 'View all listings →'), array('Shop Current Stock', 'View all stock →'), $html);
            return $html;
        };
        $walk = function (&$els) use (&$walk, $fix) {
            foreach ($els as &$e) {
                if (isset($e['settings']['html'])) $e['settings']['html'] = $fix($e['settings']['html']);
                if (!empty($e['elements'])) $walk($e['elements']);
            }
        };
        $kept = array(); $removed = 0;
        foreach ($data as $top) {
            $blob = wp_json_encode($top);
            $hit = false; foreach ($drop as $d) if (strpos($blob, $d) !== false) $hit = true;
            if ($hit) { $removed++; continue; }
            $kept[] = $top;
        }
        $walk($kept);
        update_post_meta($front, '_elementor_data', wp_slash(wp_json_encode($kept)));
        $content = $fix((string) get_post_field('post_content', $front));
        wp_update_post(array('ID' => $front, 'post_content' => $content));
        if (class_exists('\Elementor\Plugin')) { try { \Elementor\Plugin::$instance->files_manager->clear_cache(); } catch (Throwable $e) {} }
        self::log('Homepage: product blocks now show the latest 8 items, ' . $removed . ' long sections removed, buttons point to the shop. Backup kept.');
    }

    /* ---------- checkout postage ---------- */
    public static function shipping_class() {
        if (!class_exists('SAS_Item_Postage_Method')) require_once __DIR__ . '/sas-item-postage.inc';
    }

    /* Items £1,500 and over are priced ex VAT: add 20% at checkout (only when WooCommerce is not already calculating tax). */
    public static function vat_fee($cart) {
        if (is_admin() && !wp_doing_ajax()) return;
        if (get_option('woocommerce_calc_taxes') === 'yes') return;
        $base = 0.0;
        foreach ($cart->get_cart() as $line) {
            $p = $line['data'];
            if ($p && sas_price_excludes_vat($p->get_price())) $base += (float) $line['line_total'];
        }
        if ($base > 0) $cart->add_fee('VAT 20% (items priced ex VAT)', round($base * 0.2, 2), false);
    }

    public static function add_shipping_method() {
        if (!class_exists('WC_Shipping_Zones')) return;
        foreach (WC_Shipping_Zones::get_zones() as $z) {
            $zone = new WC_Shipping_Zone($z['id']);
            $has = false; foreach ($zone->get_shipping_methods() as $m) if ($m->id === 'sas_item_postage') $has = true;
            if (!$has) { $zone->add_shipping_method('sas_item_postage'); self::log('Checkout: "UK delivery" added to shipping zone ' . $zone->get_zone_name() . '.'); }
        }
    }

    public static function cleanup() {
        wc_delete_product_transients();
        if (function_exists('wc_update_product_lookup_tables')) wc_update_product_lookup_tables();
        self::log('Caches cleared.');
    }

    /* ================= front end ================= */
    public static function shop_toolbar() {
        if (!is_shop() && !is_product_category()) return;
        $cur = is_product_category() ? get_queried_object()->slug : '';
        echo '<form class="sas-shopbar" role="search" method="get" action="' . esc_url(wc_get_page_permalink('shop')) . '">';
        echo '<input type="search" name="s" placeholder="Search stock…" value="' . esc_attr(get_search_query()) . '" aria-label="Search stock"><input type="hidden" name="post_type" value="product"><button type="submit">Search</button></form>';
        echo '<nav class="sas-catchips" aria-label="Categories"><a class="' . ($cur === '' ? 'on' : '') . '" href="' . esc_url(wc_get_page_permalink('shop')) . '">All</a>';
        foreach (self::CATS as $slug => $c) {
            $t = get_term_by('slug', $slug, 'product_cat');
            if (!$t || !$t->count) continue;
            echo '<a class="' . ($cur === $slug ? 'on' : '') . '" href="' . esc_url(get_term_link($t)) . '">' . esc_html($t->name) . ' <span>' . (int) $t->count . '</span></a>';
        }
        echo '</nav>';
    }

    public static function product_facts() {
        global $product;
        if (!$product || $product->is_type('external')) return;
        $pid = $product->get_id();
        $cond = (string) get_post_meta($pid, '_sas_condition_label', true);
        $post = get_post_meta($pid, '_sas_ebay_shipping_cost', true);
        $url = (string) get_post_meta($pid, '_sas_ebay_url', true);
        if (!$url && ($lid = get_post_meta($pid, '_sas_ebay_listing_id', true)) && preg_match('/(\d{10,})/', (string) $lid, $m)) $url = 'https://www.ebay.co.uk/itm/' . $m[1];
        echo '<ul class="sas-facts">';
        if ($cond) echo '<li><strong>Condition</strong><span>' . esc_html($cond) . '</span></li>';
        $pal = get_post_meta($pid, '_sas_pallet', true);
        echo '<li><strong>Delivery</strong><span>' . ($post !== '' ? ($pal ? 'Pallet delivery £' : 'UK delivery £') . esc_html(number_format((float) $post, 2)) . ' · dispatched within 3 working days' . ($pal ? ' (UK mainland; Highlands, islands &amp; NI quoted)' : '') : 'Delivery quoted after order') . '</span></li>';
        echo '<li><strong>Collection</strong><span>Free collection from Chester-le-Street by arrangement</span></li>';
        $rtn = get_post_meta($pid, '_sas_returns_policy', true) === '14_buyer' ? '14-day returns · buyer pays return delivery' : '30-day returns · free return postage';
        echo '<li><strong>Returns</strong><span>' . esc_html($rtn) . ' · <a href="' . esc_url(home_url('/terms-conditions/')) . '">see terms</a></span></li>';
        echo '<li><strong>VAT</strong><span>' . (sas_price_excludes_vat($product->get_price()) ? 'Price excludes VAT — 20% VAT (£' . esc_html(number_format((float) $product->get_price() * 0.2, 2)) . ') is added at checkout' : 'Price includes VAT — no VAT added at checkout') . '</span></li>';
        if ($url) echo '<li class="sas-ebay"><strong>Also on eBay</strong><span><a href="' . esc_url($url) . '" target="_blank" rel="noopener">View this item on eBay ↗</a></span></li>';
        echo '</ul>';
    }

    public static function front_css() {
        if (is_admin()) return; ?>
<style id="sas-site-upgrade">
/* product cards: equal heights, aligned titles, prices and buttons */
ul.products li.product{display:flex!important;flex-direction:column!important;height:100%}
ul.products li.product>a.woocommerce-LoopProduct-link{display:flex!important;flex-direction:column!important;flex:1 1 auto!important}
ul.products li.product a.woocommerce-LoopProduct-link img{width:100%!important;aspect-ratio:1/1;object-fit:cover;height:auto!important}
ul.products li.product .woocommerce-loop-product__title{flex:1 1 auto!important;display:-webkit-box!important;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;min-height:calc(3 * 1.3em);line-height:1.3!important;padding-left:var(--sas-card-pad,18px)!important;padding-right:var(--sas-card-pad,18px)!important}
ul.products li.product a.woocommerce-LoopProduct-link .price{margin-top:auto!important;margin-left:0!important;margin-right:0!important;padding-left:var(--sas-card-pad,18px)!important;padding-right:var(--sas-card-pad,18px)!important}
ul.products li.product>a.button,ul.products li.product>.added_to_cart{margin-top:14px!important}
ul.products li.product>a.button{margin-left:var(--sas-card-pad,18px)!important;margin-right:var(--sas-card-pad,18px)!important}
body.single-product div.product .summary::before{content:none!important;display:none!important}
.sas-facts{list-style:none;margin:18px 0;padding:0;border:1px solid #dde3ec;border-radius:6px;overflow:hidden;font-size:.95rem}
.sas-facts li{display:flex;gap:12px;padding:10px 14px;border-top:1px solid #eef1f6;margin:0}
.sas-facts li:first-child{border-top:0}
.sas-facts strong{flex:0 0 110px;color:#0b1f5e}
.sas-facts span{flex:1;color:#344054}
.sas-facts .sas-ebay a{color:#0b1f5e;font-weight:700}
.sas-shopbar{display:flex;gap:8px;margin:0 0 14px;max-width:560px}
.sas-shopbar input[type=search]{flex:1;min-width:0;padding:11px 14px;border:1px solid #cdd7ed;border-radius:6px;font-size:1rem}
.sas-shopbar button{padding:11px 18px;border:0;border-radius:6px;background:#0b1f5e;color:#fff;font-weight:700;cursor:pointer}
.sas-catchips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 20px}
.sas-catchips a{padding:7px 12px;border:1px solid #cdd7ed;border-radius:999px;color:#0b1f5e;text-decoration:none;font-size:.88rem;background:#fff}
.sas-catchips a.on,.sas-catchips a:hover{background:#0b1f5e;color:#fff;border-color:#0b1f5e}
.sas-catchips span{opacity:.65;font-size:.8em}
/* My Account */
body.woocommerce-account main{max-width:1100px;margin:0 auto;padding:24px 16px 48px}
body.woocommerce-account h1{color:#0b1f5e;font-weight:800;letter-spacing:-.02em}
body.woocommerce-account .u-columns.col2-set{display:grid;grid-template-columns:1fr 1fr;gap:24px}
body.woocommerce-account .u-columns .col-1,body.woocommerce-account .u-columns .col-2{width:auto!important;float:none!important;max-width:none}
body.woocommerce-account .u-columns h2{color:#0b1f5e;font-size:1.35rem;margin:0 0 12px}
body.woocommerce-account form.woocommerce-form-login,body.woocommerce-account form.woocommerce-form-register,body.woocommerce-account form.woocommerce-ResetPassword,body.woocommerce-account .woocommerce-MyAccount-content{background:#fff;border:1px solid #dde3ec;border-top:5px solid #0b1f5e;border-radius:6px;padding:24px;margin:0;box-shadow:0 8px 24px rgba(11,31,94,.06)}
body.woocommerce-account .woocommerce form .input-text,body.woocommerce-account input[type=text],body.woocommerce-account input[type=email],body.woocommerce-account input[type=password],body.woocommerce-account input[type=tel],body.woocommerce-account select{width:100%;padding:11px 12px;border:1px solid #cdd7ed;border-radius:6px;font-size:1rem;background:#fff}
body.woocommerce-account .woocommerce-Button,body.woocommerce-account button.button,body.woocommerce-account .button{background:#0b1f5e!important;color:#fff!important;border:0!important;border-radius:6px!important;padding:12px 22px!important;font-weight:700!important}
body.woocommerce-account .woocommerce-Button:hover,body.woocommerce-account .button:hover{background:#071747!important}
body.woocommerce-account .lost_password a,body.woocommerce-account .woocommerce-MyAccount-content a:not(.button){color:#0b1f5e;font-weight:600}
body.woocommerce-account .woocommerce{display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap}
body.woocommerce-account .woocommerce>.u-columns,body.woocommerce-account .woocommerce>form,body.woocommerce-account .woocommerce>.woocommerce-notices-wrapper{flex:1 1 100%}
body.woocommerce-account .woocommerce-MyAccount-navigation{flex:0 0 240px;width:auto!important;float:none!important}
body.woocommerce-account .woocommerce-MyAccount-navigation ul{list-style:none;margin:0;padding:0;background:#fff;border:1px solid #dde3ec;border-radius:6px;overflow:hidden}
body.woocommerce-account .woocommerce-MyAccount-navigation li{margin:0;border-top:1px solid #eef1f6}
body.woocommerce-account .woocommerce-MyAccount-navigation li:first-child{border-top:0}
body.woocommerce-account .woocommerce-MyAccount-navigation a{display:block;padding:12px 16px;color:#0b1f5e;text-decoration:none;font-weight:600}
body.woocommerce-account .woocommerce-MyAccount-navigation li.is-active a,body.woocommerce-account .woocommerce-MyAccount-navigation a:hover{background:#0b1f5e;color:#fff}
body.woocommerce-account .woocommerce-MyAccount-content{flex:1 1 400px;width:auto!important;float:none!important}
body.woocommerce-account table.shop_table{border:1px solid #dde3ec;border-radius:6px;border-collapse:separate;overflow:hidden}
body.woocommerce-account table.shop_table th{background:#f3f5f9;color:#0b1f5e}
body.woocommerce-account .woocommerce-Addresses{display:grid;grid-template-columns:1fr 1fr;gap:16px}
body.woocommerce-account .woocommerce-Address{width:auto!important;float:none!important;background:#f7f8fb;border:1px solid #dde3ec;border-radius:6px;padding:16px}
@media (max-width:767px){
 body.woocommerce-account .u-columns.col2-set,body.woocommerce-account .woocommerce-Addresses{grid-template-columns:1fr}
 body.woocommerce-account .woocommerce-MyAccount-navigation{flex:1 1 100%}
 body.woocommerce-account .woocommerce-MyAccount-navigation ul{display:flex;flex-wrap:wrap}
 body.woocommerce-account .woocommerce-MyAccount-navigation li{border-top:0;border-right:1px solid #eef1f6;flex:1 1 50%}
}
@media (max-width:767px){
 body.woocommerce-cart main,body.woocommerce-checkout main{overflow-x:hidden}
 body.woocommerce-cart .wp-block-woocommerce-cart,body.woocommerce-checkout .wp-block-woocommerce-checkout,body.woocommerce-cart .woocommerce,body.woocommerce-checkout .woocommerce{width:auto!important;max-width:100%!important;margin-left:0!important;margin-right:0!important;padding-left:14px!important;padding-right:14px!important;box-sizing:border-box!important;transform:none!important;left:auto!important}
 body.woocommerce-cart .wc-block-cart,body.woocommerce-checkout .wc-block-checkout{margin:0!important;max-width:100%!important}
 .home ul.products{display:grid!important;grid-template-columns:1fr 1fr!important;gap:12px!important}
 .home ul.products li.product{width:auto!important;margin:0!important}
 .home ul.products li.product img{aspect-ratio:1/1;object-fit:cover}
 .home ul.products li.product .woocommerce-loop-product__title{font-size:.92rem!important;line-height:1.3}
 .home ul.products li.product .price{font-size:1rem!important}
 .home ul.products li.product .button{font-size:.8rem!important;padding:9px 6px!important}
 body.woocommerce ul.products{display:grid!important;grid-template-columns:1fr 1fr!important;gap:12px!important}
 body.woocommerce ul.products li.product{width:auto!important;margin:0!important}
}
</style>
<?php }

    /* ================= diagnostics ================= */
    public static function page() {
        if (!current_user_can('manage_woocommerce')) return;
        echo '<div class="wrap"><h1>SAS Site Upgrade</h1>';
        $log = (array) get_option('sas_site_upgrade_log', array());
        echo '<h2>Log</h2><pre id="sas-upg-log" style="white-space:pre-wrap;background:#fff;padding:10px;border:1px solid #ddd">' . esc_html(implode("\n", $log)) . '</pre>';
        echo '<p id="sas-tax">Tax settings: calc_taxes=' . esc_html(get_option('woocommerce_calc_taxes')) . ', prices_include_tax=' . esc_html(get_option('woocommerce_prices_include_tax')) . '</p>';
        echo '<p>Pending steps: ' . esc_html(implode(', ', (array) get_option('sas_site_upgrade_steps', array())) ?: 'none') . '</p>';
        if (empty($_GET['diag'])) { echo '<p><a href="' . esc_url(admin_url('admin.php?page=sas-site-upgrade&diag=1')) . '">Show diagnostics</a></p></div>'; return; }
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'));
        $rows = array();
        foreach ($ids as $id) { $p = wc_get_product($id); if (!$p) continue;
            $rows[] = array($id, $p->get_type(), get_post_status($id), mb_substr($p->get_name(), 0, 40), $p->get_regular_price(), get_post_meta($id, '_sas_ebay_price', true), implode(',', wp_list_pluck(get_the_terms($id, 'product_cat') ?: array(), 'slug')), $p->get_stock_quantity(), count($p->get_gallery_image_ids()) + ($p->get_image_id() ? 1 : 0), strlen($p->get_description()), get_post_meta($id, '_sas_ebay_shipping_cost', true)); }
        echo '<pre id="sas-diag" style="white-space:pre-wrap;font-size:11px">' . esc_html(wp_json_encode($rows)) . '</pre></div>';
    }
}
SAS_Site_Upgrade::init();
