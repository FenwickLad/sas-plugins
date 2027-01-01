<?php
/**
 * SAS growth pack (Jan 2027):
 *  - Google Merchant Center product feed: /?sas_feed=google
 *  - meta description + Open Graph tags, richer product schema (condition, brand, VAT)
 *  - eBay feedback trust strip (refreshed daily from eBay)
 *  - branded order emails + delivery/collection note
 *  - one-time fixes: footer/homepage links & tile names, eBay item location for NE33 listings
 */
defined('ABSPATH') || exit;

class SAS_Growth {
    const SELLER = 'specialist-auction-services_._com';

    public static function init() {
        add_action('wp_loaded', array(__CLASS__, 'feed'), 20);
        add_action('wp_head', array(__CLASS__, 'meta'), 2);
        add_filter('woocommerce_structured_data_product', array(__CLASS__, 'schema'), 10, 2);
        add_action('woocommerce_single_product_summary', array(__CLASS__, 'trust'), 26);
        add_action('woocommerce_before_shop_loop', array(__CLASS__, 'trust'), 6);
        add_action('sas_growth_feedback', array(__CLASS__, 'refresh_feedback'));
        add_action('init', array(__CLASS__, 'schedule'));
        add_action('init', array(__CLASS__, 'migrate'), 40);
        add_shortcode('sas_featured', array(__CLASS__, 'featured'));
        add_action('woocommerce_email_after_order_table', array(__CLASS__, 'email_note'), 20, 4);
    }

    public static function schedule() {
        if (!wp_next_scheduled('sas_growth_feedback')) wp_schedule_event(time() + 60, 'daily', 'sas_growth_feedback');
    }

    /* ---------- helpers ---------- */
    private static function condition($pid) {
        $c = strtolower((string) get_post_meta($pid, '_sas_condition_label', true));
        if (strpos($c, 'new') === 0) return 'new';
        return 'used';
    }
    private static function brand($pid) {
        $ai = get_post_meta($pid, '_sas_ai_result', true);
        $b = is_array($ai) ? trim((string) ($ai['identification']['brand'] ?? '')) : '';
        if ($b === '' || preg_match('/unconfirmed|unknown|possibly|not visible|no brand|unbranded|n\/a/i', $b)) return '';
        return $b;
    }
    private static function gross_price($p) {
        $price = (float) $p->get_price();
        return function_exists('sas_price_excludes_vat') && sas_price_excludes_vat($price) ? round($price * 1.2, 2) : $price;
    }
    private static function plain($html, $len) {
        $t = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(strip_shortcodes((string) $html))));
        return mb_strlen($t) > $len ? rtrim(mb_substr($t, 0, $len - 1)) . '…' : $t;
    }

    /* ---------- Google Merchant Center feed ---------- */
    public static function feed() {
        if (($_GET['sas_feed'] ?? '') !== 'google' || !function_exists('wc_get_products')) return;
        $ids = wc_get_products(array('status' => 'publish', 'limit' => -1, 'return' => 'ids', 'stock_status' => 'instock'));
        nocache_headers();
        header('Content-Type: application/xml; charset=utf-8');
        $x = function ($s) { return htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>';
        echo '<title>' . $x(get_bloginfo('name')) . '</title><link>' . $x(home_url('/')) . '</link><description>Specialist Auction Services product feed</description>';
        foreach ($ids as $id) {
            $p = wc_get_product($id);
            if (!$p || $p->is_type('external') || (float) $p->get_price() <= 0 || $p->get_catalog_visibility() === 'hidden') continue;
            $img = wp_get_attachment_url((int) $p->get_image_id());
            if (!$img) continue;
            $desc = self::plain($p->get_short_description() ?: $p->get_description(), 4900);
            if ($desc === '') $desc = $p->get_name();
            echo '<item>';
            echo '<g:id>' . $x($p->get_sku() ?: $id) . '</g:id>';
            echo '<g:title>' . $x(mb_substr($p->get_name(), 0, 150)) . '</g:title>';
            echo '<g:description>' . $x($desc) . '</g:description>';
            echo '<g:link>' . $x(get_permalink($id)) . '</g:link>';
            echo '<g:image_link>' . $x($img) . '</g:image_link>';
            foreach (array_slice($p->get_gallery_image_ids(), 0, 10) as $gid) { $u = wp_get_attachment_url($gid); if ($u) echo '<g:additional_image_link>' . $x($u) . '</g:additional_image_link>'; }
            echo '<g:availability>in_stock</g:availability>';
            echo '<g:price>' . number_format(self::gross_price($p), 2, '.', '') . ' GBP</g:price>';
            echo '<g:condition>' . self::condition($id) . '</g:condition>';
            $b = self::brand($id);
            if ($b) echo '<g:brand>' . $x($b) . '</g:brand>';
            echo '<g:identifier_exists>no</g:identifier_exists>';
            $terms = get_the_terms($id, 'product_cat');
            if ($terms && !is_wp_error($terms)) echo '<g:product_type>' . $x(html_entity_decode($terms[0]->name, ENT_QUOTES, 'UTF-8')) . '</g:product_type>';
            $ship = get_post_meta($id, '_sas_ebay_shipping_cost', true);
            if ($ship !== '') echo '<g:shipping><g:country>GB</g:country><g:service>UK delivery</g:service><g:price>' . number_format((float) $ship, 2, '.', '') . ' GBP</g:price></g:shipping>';
            if ($w = $p->get_weight()) echo '<g:shipping_weight>' . $x($w) . ' kg</g:shipping_weight>';
            echo '</item>';
        }
        echo '</channel></rss>';
        exit;
    }

    /* ---------- meta description + Open Graph ---------- */
    public static function meta() {
        if (is_admin()) return;
        $title = wp_get_document_title(); $desc = ''; $img = ''; $type = 'website'; $url = '';
        if (function_exists('is_product') && is_product()) {
            $p = wc_get_product(get_queried_object_id());
            if ($p) {
                $desc = self::plain($p->get_short_description() ?: $p->get_description(), 155);
                $img = wp_get_attachment_url((int) $p->get_image_id());
                $type = 'product'; $url = get_permalink($p->get_id());
            }
        } elseif (function_exists('is_product_category') && is_product_category()) {
            $t = get_queried_object();
            $desc = self::plain($t->description ?: ('Browse ' . $t->name . ' from Specialist Auction Services: used and new commercial, industrial and specialist items with UK delivery.'), 155);
            $url = get_term_link($t);
        } elseif (function_exists('is_shop') && is_shop()) {
            $desc = 'Shop current stock from Specialist Auction Services: commercial, industrial, automotive and specialist items, new and used, with UK delivery or collection.';
            $url = wc_get_page_permalink('shop');
        } elseif (is_front_page()) {
            $desc = 'Specialist Auction Services sells commercial, industrial and unusual assets direct and on eBay. Shop current stock with UK delivery, or sell an asset with us.';
            $url = home_url('/');
        } elseif (is_singular()) {
            $desc = self::plain(get_the_excerpt(), 155); $url = get_permalink();
        }
        if ($desc) echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<meta property="og:site_name" content="Specialist Auction Services">' . "\n";
        echo '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
        echo '<meta property="og:type" content="' . esc_attr($type) . '">' . "\n";
        if ($url && !is_wp_error($url)) echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
        if ($desc) echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
        if ($img) echo '<meta property="og:image" content="' . esc_url($img) . '">' . "\n" . '<meta name="twitter:card" content="summary_large_image">' . "\n";
    }

    /* ---------- product schema ---------- */
    public static function schema($markup, $product) {
        $pid = $product->get_id();
        $cond = self::condition($pid) === 'new' ? 'https://schema.org/NewCondition' : 'https://schema.org/UsedCondition';
        if (!empty($markup['offers']) && is_array($markup['offers'])) {
            foreach ($markup['offers'] as &$o) {
                $o['itemCondition'] = $cond;
                if (function_exists('sas_price_excludes_vat') && sas_price_excludes_vat($product->get_price()) && isset($o['priceSpecification'])) {
                    foreach ((array) $o['priceSpecification'] as $k => $ps) if (is_array($ps)) $o['priceSpecification'][$k]['valueAddedTaxIncluded'] = false;
                }
                $ship = get_post_meta($pid, '_sas_ebay_shipping_cost', true);
                if ($ship !== '') $o['shippingDetails'] = array('@type' => 'OfferShippingDetails', 'shippingRate' => array('@type' => 'MonetaryAmount', 'value' => (float) $ship, 'currency' => 'GBP'), 'shippingDestination' => array('@type' => 'DefinedRegion', 'addressCountry' => 'GB'));
            }
            unset($o);
        }
        $b = self::brand($pid);
        if ($b) $markup['brand'] = array('@type' => 'Brand', 'name' => $b);
        return $markup;
    }

    /* ---------- eBay feedback trust strip ---------- */
    public static function refresh_feedback() {
        if (!class_exists('SAS_Ebay_Connector')) return;
        $token = SAS_Ebay_Connector::get_access_token();
        if (is_wp_error($token)) return;
        $xml = '<?xml version="1.0" encoding="utf-8"?><GetUserRequest xmlns="urn:ebay:apis:eBLBaseComponents"><UserID>' . self::SELLER . '</UserID></GetUserRequest>';
        $r = wp_remote_post('https://api.ebay.com/ws/api.dll', array('timeout' => 30, 'headers' => array('X-EBAY-API-SITEID' => '3', 'X-EBAY-API-COMPATIBILITY-LEVEL' => '1349', 'X-EBAY-API-CALL-NAME' => 'GetUser', 'X-EBAY-API-IAF-TOKEN' => $token, 'Content-Type' => 'text/xml'), 'body' => $xml));
        if (is_wp_error($r)) return;
        $sx = @simplexml_load_string(wp_remote_retrieve_body($r));
        if (!$sx || (string) $sx->Ack === 'Failure') return;
        $u = $sx->User;
        update_option('sas_ebay_feedback', array('score' => (int) $u->FeedbackScore, 'pct' => (string) $u->PositiveFeedbackPercent, 'since' => substr((string) $u->RegistrationDate, 0, 4), 'time' => time()), false);
    }

    public static function trust() {
        if (current_action() === 'woocommerce_before_shop_loop' && !(function_exists('is_shop') && (is_shop() || is_product_category()))) return;
        $f = get_option('sas_ebay_feedback');
        if (!is_array($f) || empty($f['score'])) return;
        $url = 'https://www.ebay.co.uk/fdbk/feedback_profile/' . self::SELLER;
        echo '<a class="sas-trust" href="' . esc_url($url) . '" target="_blank" rel="noopener"><span class="sas-trust__stars">★★★★★</span><span><strong>' . esc_html(rtrim(rtrim($f['pct'], '0'), '.')) . '% positive</strong> eBay feedback · ' . esc_html(number_format((int) $f['score'])) . ' ratings' . ($f['since'] ? ' · eBay seller since ' . esc_html($f['since']) : '') . '</span><span class="sas-trust__go">See reviews ↗</span></a>';
        static $css = false;
        if (!$css) { $css = true; echo '<style>.sas-trust{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin:0 0 18px;padding:12px 14px;border:1px solid #dde3ec;border-left:4px solid #e0a800;border-radius:6px;background:#fffdf5;color:#172033;text-decoration:none;font-size:.93rem}.sas-trust__stars{color:#e0a800;letter-spacing:2px}.sas-trust__go{margin-left:auto;color:#0b1f5e;font-weight:700}.sas-trust:hover{border-color:#e0a800}</style>'; }
    }

    /* ---------- order emails ---------- */
    public static function email_note($order, $sent_to_admin, $plain, $email) {
        if ($sent_to_admin || !$order) return;
        $methods = array(); foreach ($order->get_shipping_methods() as $m) $methods[] = strtolower($m->get_method_title() . ' ' . $m->get_method_id());
        $m = implode(' ', $methods);
        if (strpos($m, 'collection') !== false || strpos($m, 'pickup') !== false) $t = 'Collection: we will email you within one working day to arrange a collection time from our Chester-le-Street unit. Please bring your order number.';
        elseif (strpos($m, 'quoted') !== false) $t = 'Delivery: we will email you a delivery quote for your address within one working day. Your order is dispatched once delivery is agreed and paid.';
        else $t = 'Delivery: your order will be dispatched within 3 working days. We will email you tracking details when it leaves us.';
        $t .= ' Questions? Reply to this email or contact orders@specialistauctionservices.com.';
        echo $plain ? "\n" . $t . "\n" : '<p style="margin:16px 0;padding:12px 14px;background:#f3f5f9;border-left:4px solid #0b1f5e">' . esc_html($t) . '</p>';
    }

    /* ---------- one-time fixes ---------- */
    /* Featured block: products starred in WooCommerce first, topped up with the highest-value in-stock items. */
    public static function featured($atts) {
        $a = shortcode_atts(array('limit' => 8, 'columns' => 4), $atts);
        $limit = max(1, (int) $a['limit']);
        $base = array('status' => 'publish', 'stock_status' => 'instock', 'type' => array('simple', 'variable'), 'visibility' => 'catalog', 'return' => 'ids');
        $ids = array();
        $star = function_exists('wc_get_featured_product_ids') ? wc_get_featured_product_ids() : array();
        if ($star) $ids = wc_get_products($base + array('include' => $star, 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC'));
        if (count($ids) < $limit) {
            $more = wc_get_products($base + array('limit' => $limit * 3, 'orderby' => 'meta_value_num', 'meta_key' => '_price', 'order' => 'DESC', 'exclude' => $ids));
            foreach ($more as $m) { if (count($ids) >= $limit) break; if (has_post_thumbnail($m)) $ids[] = $m; }
        }
        if (!$ids) return do_shortcode('[products limit="' . $limit . '" columns="' . (int) $a['columns'] . '" orderby="date" order="DESC"]');
        return do_shortcode('[products ids="' . implode(',', array_map('intval', $ids)) . '" limit="' . $limit . '" columns="' . (int) $a['columns'] . '" orderby="post__in"]');
    }

    public static function migrate() {
        if (!get_option('sas_growth_featured_20270102')) {
            update_option('sas_growth_featured_20270102', 1, false);
            $front = (int) get_option('page_on_front'); $done = 0;
            $raw = (string) get_post_meta($front, '_elementor_data', true);
            $data = $raw ? json_decode($raw, true) : null;
            if (is_array($data)) {
                $walk = function (&$els) use (&$walk, &$done) {
                    foreach ($els as &$e) {
                        if (isset($e['settings']['html']) && stripos($e['settings']['html'], 'Featured Assets') !== false) {
                            $n = preg_replace('/\[products limit="8" columns="4" orderby="date" order="DESC"[^\]]*\]/', '[sas_featured limit="8" columns="4"]', $e['settings']['html'], 1, $c);
                            if ($c) { $e['settings']['html'] = $n; $done++; }
                        }
                        if (!empty($e['elements'])) $walk($e['elements']);
                    }
                };
                $walk($data);
                if ($done) {
                    update_post_meta($front, '_elementor_data', wp_slash(wp_json_encode($data)));
                    if (class_exists('\Elementor\Plugin')) { try { \Elementor\Plugin::$instance->files_manager->clear_cache(); } catch (Throwable $e) {} }
                }
            }
            if (class_exists('SAS_Site_Upgrade')) SAS_Site_Upgrade::log('Homepage featured block: ' . ($done ? 'now shows starred products, topped up with highest-value stock.' : 'shortcode not found, unchanged.'));
        }
        if (!get_option('sas_growth_emails_20270101')) {
            update_option('sas_growth_emails_20270101', 1, false);
            update_option('woocommerce_email_base_color', '#0b1f5e');
            update_option('woocommerce_email_background_color', '#f3f5f9');
            update_option('woocommerce_email_body_background_color', '#ffffff');
            update_option('woocommerce_email_text_color', '#172033');
            update_option('woocommerce_email_footer_text', 'Specialist Auction Services Ltd · 167-169 Great Portland Street, London W1W 5PF · {site_url}');
            $logo = (int) get_theme_mod('custom_logo');
            if ($logo && ($u = wp_get_attachment_url($logo)) && !get_option('woocommerce_email_header_image')) update_option('woocommerce_email_header_image', $u);
            if (class_exists('SAS_Site_Upgrade')) SAS_Site_Upgrade::log('Emails: branded navy colours, footer and ' . ($logo ? 'logo' : 'no logo (none set in theme)') . '.');
        }
        if (!get_option('sas_growth_links_20270101')) {
            update_option('sas_growth_links_20270101', 1, false);
            $ids = get_posts(array('post_type' => array('elementor_library', 'page', 'wp_template_part'), 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'));
            $n = 0;
            $fix = function ($s) use (&$n) {
                $o = $s;
                $s = preg_replace('#href="/auctions/"([^>]*>\s*Browse Current Assets)#', 'href="/shop/"$1', $s);
                $s = preg_replace('#(>\s*)Industrial Machinery(\s*<)#', '$1Industrial Machinery &amp; Tools$2', $s);
                $s = preg_replace('#(>\s*)Technology (&amp;|&) Specialist Systems(\s*<)#', '$1Technology &amp; Electrical$3', $s);
                $s = preg_replace('#(>\s*)Storage (&amp;|&) Infrastructure(\s*<)#', '$1Storage, Garden &amp; Infrastructure$3', $s);
                if ($s !== $o) $n++;
                return $s;
            };
            foreach ($ids as $id) {
                $el = get_post_meta($id, '_elementor_data', true);
                $data = is_string($el) && $el !== '' ? json_decode($el, true) : null;
                if (is_array($data)) {
                    $before = $n; $changed = false;
                    $walk = function (&$node) use (&$walk, $fix, &$changed) {
                        foreach ($node as $k => &$v) {
                            if (is_array($v)) $walk($v);
                            elseif (is_string($v) && (strpos($v, '<') !== false)) { $nv = $fix($v); if ($nv !== $v) { $v = $nv; $changed = true; } }
                        }
                    };
                    $walk($data);
                    if ($changed) update_post_meta($id, '_elementor_data', wp_slash(wp_json_encode($data)));
                }
                $c = (string) get_post_field('post_content', $id);
                if ($c !== '') { $nc = $fix($c); if ($nc !== $c) wp_update_post(array('ID' => $id, 'post_content' => $nc)); }
            }
            if (class_exists('\Elementor\Plugin')) { try { \Elementor\Plugin::$instance->files_manager->clear_cache(); } catch (Throwable $e) {} }
            if (class_exists('SAS_Site_Upgrade')) SAS_Site_Upgrade::log('Links: footer "Browse Current Assets" and homepage category names updated (' . $n . ' changes).');
        }
        if (!get_option('sas_growth_location_20270101')) {
            update_option('sas_growth_location_20270101', 1, false);
            wp_schedule_single_event(time() + 20, 'sas_growth_location');
            wp_schedule_single_event(time() + 30, 'sas_growth_feedback');
        }
    }

    public static function fix_locations() {
        if (!class_exists('SAS_Ebay_Connector')) return;
        $token = SAS_Ebay_Connector::get_access_token();
        if (is_wp_error($token)) return;
        $call = function ($name, $inner) use ($token) {
            $r = wp_remote_post('https://api.ebay.com/ws/api.dll', array('timeout' => 40, 'headers' => array('X-EBAY-API-SITEID' => '3', 'X-EBAY-API-COMPATIBILITY-LEVEL' => '1349', 'X-EBAY-API-CALL-NAME' => $name, 'X-EBAY-API-IAF-TOKEN' => $token, 'Content-Type' => 'text/xml'), 'body' => '<?xml version="1.0" encoding="utf-8"?><' . $name . 'Request xmlns="urn:ebay:apis:eBLBaseComponents">' . $inner . '</' . $name . 'Request>'));
            return is_wp_error($r) ? null : @simplexml_load_string(wp_remote_retrieve_body($r));
        };
        $items = array();
        foreach (get_posts(array('post_type' => 'product', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_sas_trading_listing')) as $pid) $items[] = (string) get_post_meta($pid, '_sas_trading_listing', true);
        foreach (array_keys((array) get_option('sas_ebay_item_aliases', array())) as $a) $items[] = (string) $a;
        foreach (array_unique(array_filter($items)) as $item) {
            $g = $call('GetItem', '<ItemID>' . $item . '</ItemID>');
            if (!$g || !isset($g->Item)) continue;
            $pc = strtoupper(str_replace(' ', '', (string) $g->Item->PostalCode));
            if (strpos($pc, 'NE33') !== 0) continue; // only the old South Tyneside address
            $r = $call('ReviseItem', '<Item><ItemID>' . $item . '</ItemID><Location>Chester-le-Street</Location><PostalCode>DH2 2RH</PostalCode></Item>');
            $ok = $r && in_array((string) $r->Ack, array('Success', 'Warning'), true);
            if (class_exists('SAS_Site_Upgrade')) SAS_Site_Upgrade::log('eBay ' . $item . ' location NE33 -> Chester-le-Street DH2 2RH: ' . ($ok ? 'done' : 'FAILED ' . ($r ? (string) $r->Errors->LongMessage : 'no reply')));
        }
    }
}
SAS_Growth::init();
add_action('sas_growth_location', array('SAS_Growth', 'fix_locations'));
