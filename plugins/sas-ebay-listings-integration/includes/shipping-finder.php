<?php
/**
 * SAS Shipping Finder: compares live delivery prices for a sold item across
 * Parcel2Go (also Parcel Monkey, whose API moves to Parcel2Go in Jan 2027), Interparcel,
 * Packlink PRO, Transglobal Express and ParcelBroker, cheapest first.
 * Quotes only: nothing is booked or paid from the site.
 *
 * Pages: WooCommerce > Shipping Finder (finder + settings).
 * Buttons: each eBay Fulfilment Queue order, and a box on WooCommerce orders.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class SAS_Shipping_Finder {
    const OPT = 'sas_ship_finder';
    const PAGE = 'sas-shipping-finder';

    /* Settings fields: key => [label, secret?] */
    private static function fields(): array {
        return array(
            'markup_pct'      => array('Markup on postage charged to customers (%)', false),
            'ref_postcode'    => array('Reference delivery postcode for pricing listings', false),
            'from_postcode'   => array('Sender postcode', false),
            'from_town'       => array('Sender town', false),
            'p2g_id'          => array('Parcel2Go / Parcel Monkey: client ID', false),
            'p2g_secret'      => array('Parcel2Go / Parcel Monkey: client secret', true),
            'ip_key'          => array('Interparcel: API key', true),
            'pl_key'          => array('Packlink PRO: API key', true),
            'tg_key'          => array('Transglobal Express: API key', false),
            'tg_pass'         => array('Transglobal Express: API password', true),
            'pb_key'          => array('ParcelBroker: API key', false),
            'pb_secret'       => array('ParcelBroker: shared secret', true),
            'pb_url'          => array('ParcelBroker: lookup URL', false),
        );
    }

    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'), 40);
        add_action('admin_post_sas_ship_finder_save', array(__CLASS__, 'save'));
        add_action('admin_footer', array(__CLASS__, 'queue_buttons'));
        add_action('add_meta_boxes', array(__CLASS__, 'order_box'));
        add_action('add_meta_boxes', array(__CLASS__, 'product_box'), 22);
        add_action('admin_post_sas_ship_set_postage', array(__CLASS__, 'set_postage'));
        add_action('admin_post_sas_ship_bulk_p2g', array(__CLASS__, 'bulk_start'));
        add_action('sas_ship_bulk_one', array(__CLASS__, 'bulk_one'), 10, 1);
        add_action('admin_notices', array(__CLASS__, 'bulk_bar'));
    }

    /* ---------- bulk: live Parcel2Go postage for unpublished intake drafts ---------- */
    private static function bulk_ids(): array {
        return get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'))));
    }

    public static function bulk_bar(): void {
        if (($_GET['page'] ?? '') !== 'sas-ebay-review-queue' || !current_user_can('manage_woocommerce')) return;
        $done = 0; $wait = 0; $fail = array();
        foreach (self::bulk_ids() as $pid) {
            $st = (string) get_post_meta($pid, '_sas_ship_bulk', true);
            if ($st === '') continue;
            if ($st === 'queued') $wait++; elseif (strpos($st, 'ok') === 0) $done++; else $fail[] = '#' . $pid . ': ' . esc_html($st);
        }
        echo '<div class="notice notice-info"><p><strong>Live postage (Parcel2Go):</strong> sets each unpublished intake draft\'s eBay postage to the cheapest live Parcel2Go price for its packed size, delivered to ' . esc_html(self::get('ref_postcode')) . ', plus your ' . esc_html(rtrim(rtrim(number_format(self::markup(), 2), '0'), '.')) . '% markup, then updates the eBay draft. '
            . '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ship_bulk_p2g'), 'sas_ship_bulk_p2g')) . '">Price all drafts with Parcel2Go</a></p>';
        if ($done || $wait || $fail) echo '<p>Postage: ' . $done . ' priced' . ($wait ? ', ' . $wait . ' waiting' : '') . ($fail ? ', ' . count($fail) . ' need attention' : '') . '.</p>' . ($fail ? '<ul style="margin-left:18px;list-style:disc"><li>' . implode('</li><li>', array_slice($fail, 0, 30)) . '</li></ul>' : '');
        echo '</div>';
    }

    public static function bulk_start(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_ship_bulk_p2g');
        $n = 0;
        foreach (self::bulk_ids() as $pid) {
            if (get_post_meta($pid, '_sas_ebay_status', true) === 'published') continue;
            update_post_meta($pid, '_sas_ship_bulk', 'queued');
            wp_schedule_single_event(time() + 3 + $n * 8, 'sas_ship_bulk_one', array((int) $pid));
            $n++;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'sas-ebay-review-queue'), admin_url('admin.php')));
        exit;
    }

    public static function bulk_one($pid): void {
        $pid = (int) $pid;
        $p = function_exists('wc_get_product') ? wc_get_product($pid) : null;
        if (!$p || get_post_meta($pid, '_sas_ebay_status', true) === 'published') return;
        $kg = (float) $p->get_weight(); $l = (float) $p->get_length(); $w = (float) $p->get_width(); $h = (float) $p->get_height();
        if ($kg <= 0 || $l <= 0 || $w <= 0 || $h <= 0) { update_post_meta($pid, '_sas_ship_bulk', 'no packed weight/size on the product'); return; }
        if ($kg > 30 || max($l, $w, $h) > 150) { update_post_meta($pid, '_sas_ship_bulk', 'too big for parcel (' . $kg . ' kg) - pallet quote needed'); return; }
        $q = array('from_postcode' => self::get('from_postcode'), 'from_town' => self::get('from_town'), 'postcode' => self::get('ref_postcode'), 'town' => '', 'country' => 'GB',
            'weight' => $kg, 'length' => $l, 'width' => $w, 'height' => $h, 'value' => (float) ($p->get_price() ?: 20), 'type' => 'parcel');
        $res = self::p2g($q);
        if ($res === null) { update_post_meta($pid, '_sas_ship_bulk', 'Parcel2Go key not saved'); return; }
        if (is_wp_error($res)) { update_post_meta($pid, '_sas_ship_bulk', 'Parcel2Go: ' . $res->get_error_message()); return; }
        $best = null;
        foreach ($res as $r) { $v = $r['inc'] ?? ($r['ex'] !== null ? $r['ex'] * 1.2 : null); if ($v !== null && $v > 0 && ($best === null || $v < $best['v'])) $best = $r + array('v' => $v); }
        if (!$best) { update_post_meta($pid, '_sas_ship_bulk', 'no Parcel2Go service for this size'); return; }
        $charge = self::charge($best['v']);
        $svc = trim($best['carrier'] . ' – ' . $best['service'], ' –');
        update_post_meta($pid, '_sas_ebay_shipping_mode', 'set_per_item');
        update_post_meta($pid, '_sas_ebay_shipping_cost', number_format($charge, 2, '.', ''));
        delete_post_meta($pid, '_sas_ebay_additional_shipping_cost');
        delete_post_meta($pid, '_sas_prep_postage_estimated');
        update_post_meta($pid, '_sas_ebay_shipping_priced_with', $svc . ' £' . number_format($best['v'], 2) . ' (' . current_time('mysql') . ')');
        $msg = 'ok £' . number_format($charge, 2) . ' via ' . $svc;
        if (class_exists('SAS_Ebay_Connector') && get_post_meta($pid, '_sas_ebay_offer_id', true)) {
            $u = SAS_Ebay_Connector::create_or_update_draft($pid);
            if (is_wp_error($u)) $msg = 'postage set £' . number_format($charge, 2) . ' but eBay draft update failed: ' . $u->get_error_message();
        }
        update_post_meta($pid, '_sas_ship_bulk', $msg);
    }

    /* ---------- settings storage (secrets encrypted at rest) ---------- */
    private static function key(): string { return hash('sha256', 'sas-ship|' . wp_salt('auth'), true); }
    private static function enc(string $p): string {
        if ($p === '') return '';
        $iv = random_bytes(12); $tag = '';
        $c = openssl_encrypt($p, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $c === false ? '' : base64_encode($iv . $tag . $c);
    }
    private static function dec(string $b): string {
        $r = base64_decode($b, true); if (!$r || strlen($r) < 29) return '';
        $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16));
        return $p === false ? '' : $p;
    }
    public static function get(string $k): string {
        $o = get_option(self::OPT, array());
        $v = (string) ($o[$k] ?? '');
        $f = self::fields();
        if ($k === 'pb_url' && $v === '') return 'https://parcelbroker.co.uk/api/v2/lookup';
        if ($k === 'from_postcode' && $v === '') return 'DH2 2RH';
        if ($k === 'from_town' && $v === '') return 'Chester-le-Street';
        if ($k === 'markup_pct' && $v === '') return '25';
        if ($k === 'ref_postcode' && $v === '') return 'PL1 1AA'; // far end of mainland UK, so listing prices cover long-distance deliveries
        return !empty($f[$k][1]) ? self::dec($v) : $v;
    }

    public static function save(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_ship_finder_save');
        $o = get_option(self::OPT, array());
        foreach (self::fields() as $k => $f) {
            if (!empty($_POST['clear_' . $k])) { unset($o[$k]); continue; }
            $v = trim(sanitize_text_field(wp_unslash($_POST[$k] ?? '')));
            if ($f[1]) { if ($v !== '') $o[$k] = self::enc($v); }
            else { $o[$k] = $v; }
        }
        update_option(self::OPT, $o, false);
        delete_transient('sas_ship_p2g_token');
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE . '&tab=settings&saved=1'));
        exit;
    }

    public static function menu(): void {
        add_submenu_page('woocommerce', 'Shipping Finder', 'Shipping Finder', 'manage_woocommerce', self::PAGE, array(__CLASS__, 'page'));
    }

    public static function markup(): float { $m = (float) self::get('markup_pct'); return $m >= 0 && $m <= 500 ? $m : 25.0; }
    public static function charge(?float $cost): ?float { return $cost === null ? null : ceil($cost * (1 + self::markup() / 100) * 100) / 100; }

    /* ---------- prefill from an eBay fulfilment order or a WooCommerce order ---------- */
    private static function prefill(): array {
        $d = array('postcode' => '', 'town' => '', 'country' => 'GB', 'weight' => '', 'length' => '', 'width' => '', 'height' => '', 'value' => '', 'label' => '', 'ref' => '');
        $products = array();
        if (!empty($_GET['fulfil'])) {
            $id = absint($_GET['fulfil']);
            if (get_post_type($id) === 'sas_fulfil_order') {
                $ship = (array) get_post_meta($id, '_sas_ebay_ship_to', true);
                $a = (array) ($ship['contactAddress'] ?? array());
                $d['postcode'] = (string) ($a['postalCode'] ?? '');
                $d['town'] = (string) ($a['city'] ?? '');
                $d['country'] = (string) ($a['countryCode'] ?? 'GB');
                $d['label'] = 'eBay order ' . get_post_meta($id, '_sas_ebay_order_id', true);
                $d['ref'] = 'fulfil:' . $id;
                foreach ((array) get_post_meta($id, '_sas_ebay_line_items', true) as $line) {
                    $sku = (string) ($line['sku'] ?? '');
                    $pid = $sku !== '' ? wc_get_product_id_by_sku($sku) : 0;
                    if ($pid) $products[] = array($pid, max(1, (int) ($line['quantity'] ?? 1)));
                }
                $p = (array) get_post_meta($id, '_sas_ebay_pricing_summary', true);
                $d['value'] = (string) ($p['priceSubtotal']['value'] ?? '');
            }
        } elseif (!empty($_GET['product'])) {
            $pid = absint($_GET['product']);
            if (get_post_type($pid) === 'product') {
                $products[] = array($pid, 1);
                $d['postcode'] = self::get('ref_postcode');
                $d['label'] = 'Pricing eBay postage for: ' . get_the_title($pid);
                $d['ref'] = 'product:' . $pid;
                $p = wc_get_product($pid); if ($p) $d['value'] = (string) $p->get_price();
            }
        } elseif (!empty($_GET['order']) && function_exists('wc_get_order')) {
            $order = wc_get_order(absint($_GET['order']));
            if ($order) {
                $d['postcode'] = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
                $d['town'] = $order->get_shipping_city() ?: $order->get_billing_city();
                $d['country'] = $order->get_shipping_country() ?: ($order->get_billing_country() ?: 'GB');
                $d['label'] = 'Website order #' . $order->get_order_number();
                $d['ref'] = 'order:' . $order->get_id();
                $d['value'] = (string) $order->get_subtotal();
                foreach ($order->get_items() as $item) {
                    if (method_exists($item, 'get_product_id') && $item->get_product_id()) $products[] = array((int) $item->get_product_id(), max(1, (int) $item->get_quantity()));
                }
            }
        }
        $w = 0.0;
        foreach ($products as $i => $pq) {
            $p = wc_get_product($pq[0]); if (!$p) continue;
            if ($p->get_weight() !== '') $w += wc_get_weight((float) $p->get_weight(), 'kg') * $pq[1];
            if ($i === 0) {
                foreach (array('length', 'width', 'height') as $dim) {
                    $g = 'get_' . $dim; $v = $p->$g();
                    if ($v !== '') $d[$dim] = (string) round(wc_get_dimension((float) $v, 'cm'));
                }
            }
        }
        if ($w > 0) $d['weight'] = (string) round($w, 2);
        if ($d['ref'] !== '') {
            $saved = get_option('sas_ship_dims_' . md5($d['ref']), array());
            foreach (array('weight', 'length', 'width', 'height') as $k) if (!empty($saved[$k]) && $d[$k] === '') $d[$k] = $saved[$k];
        }
        foreach ($d as $k => $v) if (isset($_GET[$k]) && $k !== 'ref' && $k !== 'label') $d[$k] = sanitize_text_field(wp_unslash($_GET[$k]));
        return $d;
    }

    /* ---------- providers ---------- */
    private static function http(string $method, string $url, array $headers, $body = null) {
        $args = array('method' => $method, 'timeout' => 20, 'headers' => $headers);
        if ($body !== null) $args['body'] = is_string($body) ? $body : wp_json_encode($body);
        $r = wp_remote_request($url, $args);
        if (is_wp_error($r)) return $r;
        $code = (int) wp_remote_retrieve_response_code($r);
        $raw = (string) wp_remote_retrieve_body($r);
        $json = json_decode($raw, true);
        return array('code' => $code, 'raw' => $raw, 'json' => is_array($json) ? $json : null);
    }
    private static function money($v): ?float {
        if (is_array($v)) $v = $v['value'] ?? $v['amount'] ?? $v['Value'] ?? $v['Amount'] ?? null;
        return is_numeric($v) ? (float) $v : null;
    }
    private static function pick(array $a, array $keys) {
        foreach ($keys as $k) {
            $cur = $a; $ok = true;
            foreach (explode('.', $k) as $part) { if (is_array($cur) && array_key_exists($part, $cur)) $cur = $cur[$part]; else { $ok = false; break; } }
            if ($ok && $cur !== null && $cur !== '') return $cur;
        }
        return null;
    }

    private static function p2g(array $q) {
        $id = self::get('p2g_id'); $sec = self::get('p2g_secret');
        if ($id === '' || $sec === '') return null;
        $tok = get_transient('sas_ship_p2g_token');
        if (!$tok) {
            $r = wp_remote_post('https://www.parcel2go.com/auth/connect/token', array('timeout' => 20, 'body' => array('grant_type' => 'client_credentials', 'scope' => 'public-api', 'client_id' => $id, 'client_secret' => $sec)));
            if (is_wp_error($r)) return $r;
            $b = json_decode(wp_remote_retrieve_body($r), true);
            if (empty($b['access_token'])) return new WP_Error('p2g', 'Sign-in failed: ' . ($b['error_description'] ?? $b['error'] ?? 'HTTP ' . wp_remote_retrieve_response_code($r)));
            $tok = $b['access_token'];
            set_transient('sas_ship_p2g_token', $tok, max(60, (int) ($b['expires_in'] ?? 3600) - 120));
        }
        $iso3 = function ($c) { $m = array('GB' => 'GBR', 'IE' => 'IRL', 'FR' => 'FRA', 'DE' => 'DEU', 'NL' => 'NLD', 'ES' => 'ESP', 'IT' => 'ITA', 'BE' => 'BEL', 'US' => 'USA'); return $m[strtoupper($c)] ?? strtoupper($c); };
        $body = array(
            'CollectionAddress' => array('Country' => 'GBR', 'Postcode' => $q['from_postcode'], 'Town' => $q['from_town']),
            'DeliveryAddress' => array('Country' => $iso3($q['country']), 'Postcode' => $q['postcode'], 'Town' => $q['town']),
            'Parcels' => array(array('Value' => (float) $q['value'], 'Weight' => (float) $q['weight'], 'Length' => (float) $q['length'], 'Width' => (float) $q['width'], 'Height' => (float) $q['height'])),
        );
        $r = self::http('POST', 'https://www.parcel2go.com/api/quotes', array('Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json', 'Accept' => 'application/json'), $body);
        if (is_wp_error($r)) return $r;
        if ($r['code'] >= 300 || !$r['json']) return new WP_Error('p2g', 'HTTP ' . $r['code'] . ': ' . substr($r['raw'], 0, 300), $r['raw']);
        $list = $r['json']['Quotes'] ?? $r['json']['quotes'] ?? (array_is_list($r['json']) ? $r['json'] : array());
        $out = array();
        foreach ((array) $list as $s) {
            $inc = self::money(self::pick($s, array('TotalPrice', 'TotalPriceIncVat', 'Price.Total', 'totalPrice')));
            $ex = self::money(self::pick($s, array('TotalPriceExVat', 'TotalPriceExcVat', 'Price.Net', 'totalPriceExVat')));
            if ($inc === null && $ex === null) continue;
            $out[] = array(
                'provider' => 'Parcel2Go',
                'carrier' => (string) self::pick($s, array('Service.CourierName', 'Service.Courier', 'CourierName', 'Courier')),
                'service' => (string) self::pick($s, array('Service.Name', 'ServiceName', 'Name')),
                'ex' => $ex, 'inc' => $inc,
                'time' => (string) self::pick($s, array('EstimatedDeliveryDate', 'Service.Transit', 'Service.DeliveryTime')),
                'how' => (string) self::pick($s, array('Service.CollectionType', 'CollectionType', 'Service.Type')),
            );
        }
        return $out ? $out : new WP_Error('p2g', 'No services read from the reply. Raw reply saved for checking.', $r['raw']);
    }

    private static function interparcel(array $q) {
        $key = self::get('ip_key'); if ($key === '') return null;
        $body = array(
            'collection' => array('city' => $q['from_town'], 'postcode' => $q['from_postcode'], 'country' => 'GB'),
            'delivery' => array('city' => $q['town'], 'postcode' => $q['postcode'], 'country' => strtoupper($q['country'])),
            'parcels' => array(array('weight' => (float) $q['weight'], 'length' => (int) ceil($q['length']), 'width' => (int) ceil($q['width']), 'height' => (int) ceil($q['height']))),
        );
        if ($q['type'] === 'pallet') $body['filter'] = array('serviceLevel' => array('pallet'));
        $r = self::http('POST', 'https://api.interparcel.com/quote', array('Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-Interparcel-Auth' => $key, 'X-Interparcel-API-Version' => '3'), $body);
        if (is_wp_error($r)) return $r;
        $j = $r['json'];
        if (!$j || (int) ($j['status'] ?? 1) !== 0) return new WP_Error('ip', ($j['errorMessage'] ?? 'HTTP ' . $r['code']), $r['raw']);
        $out = array();
        foreach ((array) ($j['services'] ?? array()) as $s) {
            $p = self::money($s['price'] ?? null); if ($p === null) continue;
            $tax = !empty($s['taxable']);
            $days = isset($s['delivery']['daysFrom']) ? ($s['delivery']['daysFrom'] . (($s['delivery']['daysTo'] ?? '') !== '' && $s['delivery']['daysTo'] != $s['delivery']['daysFrom'] ? '–' . $s['delivery']['daysTo'] : '') . ' working days') : '';
            $out[] = array('provider' => 'Interparcel', 'carrier' => (string) ($s['carrier'] ?? ''), 'service' => (string) ($s['name'] ?? $s['service'] ?? ''), 'ex' => $p, 'inc' => $tax ? round($p * 1.2, 2) : $p, 'time' => $days, 'how' => (string) ($s['pickupType'] ?? ''));
        }
        return $out;
    }

    private static function packlink(array $q) {
        $key = self::get('pl_key'); if ($key === '' || $q['type'] === 'pallet') return null;
        $to_c = strtoupper($q['country']);
        $pc = function ($p, $mode) {
            $p = strtoupper(preg_replace('/\s+/', '', (string) $p));
            if ($mode === 'nospace') return $p;
            if ($mode === 'outward') return strlen($p) > 3 ? substr($p, 0, -3) : $p;
            return strlen($p) > 3 ? substr($p, 0, -3) . ' ' . substr($p, -3) : $p;
        };
        $r = null; $tried = array();
        foreach (array(array('GB', 'space'), array('GB', 'nospace'), array('GB', 'outward'), array('UK', 'space')) as $v) {
            list($cc, $mode) = $v;
            $params = array('from[country]' => $cc, 'from[zip]' => $pc($q['from_postcode'], $mode), 'to[country]' => ($to_c === 'GB' ? $cc : $to_c), 'to[zip]' => ($to_c === 'GB' ? $pc($q['postcode'], $mode) : $q['postcode']),
                'packages[0][weight]' => round((float) $q['weight'], 2), 'packages[0][length]' => (int) ceil($q['length']), 'packages[0][width]' => (int) ceil($q['width']), 'packages[0][height]' => (int) ceil($q['height']),
                'sortBy' => 'totalPrice', 'source' => 'PRO');
            $r = self::http('GET', 'https://api.packlink.com/v1/services?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), array('Authorization' => $key, 'Accept' => 'application/json'));
            if (is_wp_error($r)) return $r;
            $tried[] = $cc . '/' . $mode . '=' . $r['code'];
            if ($r['code'] === 401 || $r['code'] === 403) break;
            if ($r['code'] < 300 && is_array($r['json'])) { update_option('sas_pl_format', $cc . '/' . $mode, false); break; }
        }
        if ($r['code'] >= 300 || !is_array($r['json'])) return new WP_Error('pl', 'HTTP ' . $r['code'] . ' (' . implode(', ', $tried) . '): ' . substr($r['raw'], 0, 300), $r['raw']);
        $out = array();
        foreach ($r['json'] as $s) {
            if (!is_array($s)) continue;
            $inc = self::money($s['price']['total_price'] ?? null); $ex = self::money($s['price']['base_price'] ?? null);
            if ($inc === null) continue;
            $h = (int) ($s['transit_hours'] ?? 0);
            $out[] = array('provider' => 'Packlink PRO', 'carrier' => (string) ($s['carrier_name'] ?? ''), 'service' => (string) ($s['name'] ?? ''), 'ex' => $ex, 'inc' => $inc, 'time' => $h ? round($h / 24) . ' day(s)' : (string) ($s['transit_time'] ?? ''), 'how' => !empty($s['dropoff']) ? 'dropoff' : 'collection');
        }
        return $out;
    }

    private static function transglobal(array $q) {
        $key = self::get('tg_key'); $pass = self::get('tg_pass'); if ($key === '' || $pass === '') return null;
        $body = array(
            'Credentials' => array('APIKey' => $key, 'Password' => $pass),
            'Shipment' => array(
                'Consignment' => array('ItemType' => $q['type'] === 'pallet' ? 'Pallet' : 'Parcel', 'ConsignmentValue' => (float) $q['value'], 'ConsignmentCurrency' => array('CurrencyCode' => 'GBP'),
                    'Packages' => array(array('Weight' => (float) $q['weight'], 'Length' => (float) $q['length'], 'Width' => (float) $q['width'], 'Height' => (float) $q['height']))),
                'CollectionAddress' => array('Postcode' => $q['from_postcode'], 'City' => $q['from_town'], 'Country' => array('CountryCode' => 'GB')),
                'DeliveryAddress' => array('Postcode' => $q['postcode'], 'City' => $q['town'], 'Country' => array('CountryCode' => strtoupper($q['country']))),
            ),
        );
        $r = self::http('POST', 'https://services3.transglobalexpress.co.uk/Quote/V2/GetQuote', array('Content-Type' => 'application/json', 'Accept' => 'application/json'), $body);
        if (is_wp_error($r)) return $r;
        $j = $r['json'];
        if (!$j || empty($j['ServiceResults'])) {
            $n = $j['Notifications'][0]['Message'] ?? ($j['Notifications'][0]['Description'] ?? 'HTTP ' . $r['code']);
            return new WP_Error('tg', (string) $n, $r['raw']);
        }
        $out = array();
        foreach ($j['ServiceResults'] as $s) {
            $t = (array) ($s['TotalCost'] ?? array());
            $drop = self::money($t['TotalCostGrossWithoutCollection'] ?? null); $coll = self::money($t['TotalCostGrossWithCollection'] ?? null);
            $use_drop = $drop !== null && $drop > 0;
            $inc = $use_drop ? $drop : $coll;
            $ex = self::money($use_drop ? ($t['TotalCostNetWithoutCollection'] ?? null) : ($t['TotalCostNetWithCollection'] ?? null));
            if ($inc === null) continue;
            $out[] = array('provider' => 'Transglobal Express', 'carrier' => (string) ($s['CarrierName'] ?? ''), 'service' => (string) ($s['ServiceName'] ?? ''), 'ex' => $ex, 'inc' => $inc,
                'time' => (string) ($s['TransitTimeEstimate'] ?? ''), 'how' => $use_drop ? ('dropoff' . ($coll ? ' (collection £' . number_format($coll, 2) . ')' : '')) : 'collection');
        }
        return $out;
    }

    private static function parcelbroker(array $q) {
        $key = self::get('pb_key'); $sec = self::get('pb_secret'); if ($key === '' || $sec === '') return null;
        $pub = wp_generate_password(16, false);
        $body = array('lookup' => array(
            'header' => array('apikey' => $key, 'key' => $pub, 'token' => sha1($sec . '_' . $pub), 'uniqueid' => (string) (time() . wp_rand(1000, 9999))),
            'shipment' => array('type' => $q['type'] === 'pallet' ? 'PALLET' : 'PARCEL',
                'collection' => array('postcode' => $q['from_postcode'], 'countrycode' => 'GB'),
                'destination' => array('postcode' => $q['postcode'], 'countrycode' => strtoupper($q['country'])),
                'parcels' => array(array('weight' => (float) $q['weight'], 'length' => (float) $q['length'], 'width' => (float) $q['width'], 'height' => (float) $q['height']))),
        ));
        $r = self::http('POST', self::get('pb_url'), array('Content-Type' => 'application/json', 'Accept' => 'application/json'), $body);
        if (is_wp_error($r)) return $r;
        $j = $r['json'];
        $services = $j['services'] ?? ($j['lookup']['services'] ?? null);
        if (!$j || !is_array($services)) return new WP_Error('pb', (string) ($j['header']['message'] ?? $j['header']['status'] ?? 'HTTP ' . $r['code']), $r['raw']);
        $out = array();
        foreach ($services as $s) {
            $inc = self::money($s['total'] ?? null); if ($inc === null) continue;
            $out[] = array('provider' => 'ParcelBroker', 'carrier' => (string) ($s['carrier'] ?? ''), 'service' => (string) ($s['name'] ?? ''), 'ex' => self::money($s['net'] ?? null), 'inc' => $inc, 'time' => (string) ($s['cutoff'] ?? '') !== '' ? 'cut-off ' . $s['cutoff'] : '', 'how' => '');
        }
        return $out;
    }

    private static function providers(): array {
        return array('Parcel2Go / Parcel Monkey' => 'p2g', 'Interparcel' => 'interparcel', 'Packlink PRO' => 'packlink', 'Transglobal Express' => 'transglobal', 'ParcelBroker' => 'parcelbroker');
    }

    private static function run(array $q): array {
        $rows = array(); $status = array();
        foreach (self::providers() as $label => $fn) {
            $t = microtime(true);
            try { $res = self::$fn($q); } catch (Throwable $e) { $res = new WP_Error('x', $e->getMessage()); }
            $ms = round((microtime(true) - $t) * 1000);
            if ($res === null) { $status[$label] = array('state' => 'off', 'msg' => $fn === 'packlink' && $q['type'] === 'pallet' ? 'Parcels only' : 'No key saved'); continue; }
            if (is_wp_error($res)) {
                $status[$label] = array('state' => 'error', 'msg' => $res->get_error_message());
                $raw = $res->get_error_data(); if (is_string($raw)) update_option('sas_ship_last_raw_' . $fn, array('time' => current_time('mysql'), 'raw' => substr($raw, 0, 20000)), false);
                continue;
            }
            $status[$label] = array('state' => 'ok', 'msg' => count($res) . ' services, ' . $ms . ' ms');
            foreach ($res as $row) $rows[] = $row;
        }
        usort($rows, function ($a, $b) { return ($a['inc'] ?? $a['ex'] ?? 9e9) <=> ($b['inc'] ?? $b['ex'] ?? 9e9); });
        return array($rows, $status);
    }

    /* ---------- pages ---------- */
    public static function page(): void {
        if (!current_user_can('manage_woocommerce')) return;
        $tab = sanitize_key($_GET['tab'] ?? 'find');
        $url = admin_url('admin.php?page=' . self::PAGE);
        echo '<div class="wrap"><h1>Shipping Finder</h1><p>Compares live delivery prices across your courier comparison accounts, cheapest first. Quotes only: book the one you choose on that site.</p>';
        echo '<h2 class="nav-tab-wrapper"><a class="nav-tab' . ($tab === 'find' ? ' nav-tab-active' : '') . '" href="' . esc_url($url) . '">Find cheapest delivery</a><a class="nav-tab' . ($tab === 'settings' ? ' nav-tab-active' : '') . '" href="' . esc_url($url . '&tab=settings') . '">Settings &amp; API keys</a></h2>';
        if ($tab === 'settings') { self::settings_page(); echo '</div>'; return; }

        $d = self::prefill();
        $type = sanitize_key($_GET['type'] ?? 'parcel');
        echo '<form method="get" style="background:#fff;border:1px solid #dcdcde;padding:16px;max-width:980px"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        foreach (array('fulfil', 'order', 'product') as $k) if (!empty($_GET[$k])) echo '<input type="hidden" name="' . $k . '" value="' . esc_attr(absint($_GET[$k])) . '">';
        if ($d['label']) echo '<p><strong>' . esc_html($d['label']) . '</strong></p>';
        $in = function ($name, $label, $val, $w = 110, $type = 'text') { return '<label style="display:inline-block;margin:0 12px 10px 0">' . esc_html($label) . '<br><input type="' . $type . '" step="any" name="' . $name . '" value="' . esc_attr($val) . '" style="width:' . $w . 'px"></label>'; };
        echo $in('postcode', 'Deliver to postcode', $d['postcode'], 120) . $in('town', 'Town', $d['town'], 150) . $in('country', 'Country (2 letters)', $d['country'], 80);
        echo '<br>' . $in('weight', 'Packed weight (kg)', $d['weight'], 100, 'number') . $in('length', 'Length (cm)', $d['length'], 90, 'number') . $in('width', 'Width (cm)', $d['width'], 90, 'number') . $in('height', 'Height (cm)', $d['height'], 90, 'number') . $in('value', 'Item value (£)', $d['value'], 100, 'number');
        echo '<label style="display:inline-block;margin:0 12px 10px 0">Type<br><select name="type"><option value="parcel"' . selected($type, 'parcel', false) . '>Parcel</option><option value="pallet"' . selected($type, 'pallet', false) . '>Pallet</option></select></label>';
        echo '<input type="hidden" name="go" value="1"><p><button class="button button-primary">Find cheapest delivery</button></p></form>';

        if (empty($_GET['go'])) { echo '</div>'; return; }
        $missing = array();
        foreach (array('postcode' => 'postcode', 'weight' => 'weight', 'length' => 'length', 'width' => 'width', 'height' => 'height') as $k => $l) if ((string) $d[$k] === '' || ($k !== 'postcode' && (float) $d[$k] <= 0)) $missing[] = $l;
        if ($missing) { echo '<div class="notice notice-error inline"><p>Please fill in: ' . esc_html(implode(', ', $missing)) . '.</p></div></div>'; return; }
        if ($d['ref'] !== '') update_option('sas_ship_dims_' . md5($d['ref']), array_intersect_key($d, array_flip(array('weight', 'length', 'width', 'height'))), false);

        $q = $d + array('type' => $type, 'from_postcode' => self::get('from_postcode'), 'from_town' => self::get('from_town'));
        $ckey = 'sas_ship_q_' . md5(wp_json_encode($q));
        $cached = get_transient($ckey);
        if (!$cached) { $cached = self::run($q); set_transient($ckey, $cached, 15 * MINUTE_IN_SECONDS); }
        list($rows, $status) = $cached;

        echo '<h2>Results</h2><p style="color:#50575e">From ' . esc_html($q['from_postcode']) . ' to ' . esc_html(strtoupper($q['postcode'])) . ' · ' . esc_html($q['weight']) . 'kg · ' . esc_html($q['length'] . '×' . $q['width'] . '×' . $q['height']) . 'cm · ' . esc_html(ucfirst($type)) . ' · prices cached for 15 minutes</p>';
        echo '<p>';
        foreach ($status as $label => $s) {
            $c = $s['state'] === 'ok' ? '#137333' : ($s['state'] === 'error' ? '#b32d2e' : '#787c82');
            echo '<span style="display:inline-block;margin:0 14px 6px 0"><strong style="color:' . $c . '">' . esc_html($label) . ':</strong> ' . esc_html($s['msg']) . '</span>';
        }
        echo '</p>';
        if (!$rows) { echo '<div class="notice notice-warning inline"><p>No prices came back. Check the API keys in Settings, and the size and weight.</p></div></div>'; return; }
        $pid = absint($_GET['product'] ?? 0);
        $mk = rtrim(rtrim(number_format(self::markup(), 2), '0'), '.');
        echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th></th><th>Cost inc VAT</th><th>Ex VAT</th><th>Charge customer (+' . esc_html($mk) . '%)</th><th>Courier &amp; service</th><th>Via</th><th>Delivery</th><th>Hand-over</th>' . ($pid ? '<th></th>' : '') . '</tr></thead><tbody>';
        foreach ($rows as $i => $r) {
            $f = function ($v) { return $v === null ? '—' : '£' . number_format((float) $v, 2); };
            $charge = self::charge($r['inc'] ?? $r['ex']);
            $btn = '';
            if ($pid && $charge !== null) {
                $u = wp_nonce_url(admin_url('admin-post.php?action=sas_ship_set_postage&product=' . $pid . '&charge=' . rawurlencode(number_format($charge, 2, '.', '')) . '&svc=' . rawurlencode(trim($r['carrier'] . ' ' . $r['service']))), 'sas_ship_set_postage_' . $pid);
                $btn = '<td><a class="button button-small" href="' . esc_url($u) . '">Use as eBay postage</a></td>';
            }
            echo '<tr' . ($i === 0 ? ' style="background:#ecfdf3"' : '') . '><td>' . ($i === 0 ? '<strong style="color:#137333">Cheapest</strong>' : ($i + 1)) . '</td><td>' . $f($r['inc']) . '</td><td>' . $f($r['ex']) . '</td><td><strong>' . $f($charge) . '</strong></td><td>' . esc_html(trim($r['carrier'] . ' – ' . $r['service'], ' –')) . '</td><td>' . esc_html($r['provider']) . '</td><td>' . esc_html(preg_match('/^\d{4}-\d{2}-\d{2}T/', (string) $r['time']) ? date('D j M', strtotime($r['time'])) : $r['time']) . '</td><td>' . esc_html($r['how']) . '</td>' . $btn . '</tr>';
        }
        echo '</tbody></table><p class="description">"Charge customer" is the cost including VAT plus your ' . esc_html($mk) . '% picking and packing markup, rounded up to the penny. Change the markup in Settings. Book the chosen service on that site, then add the carrier and tracking number to the order. Interparcel prices are shown ex VAT with 20% added where the service is VAT-able.</p></div>';
    }

    private static function settings_page(): void {
        if (!empty($_GET['saved'])) echo '<div class="notice notice-success inline"><p>Saved.</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sas_ship_finder_save">';
        wp_nonce_field('sas_ship_finder_save');
        echo '<p>Keys are stored encrypted and are never shown again after saving. Leave a box empty to keep the saved key. Parcel Monkey accounts move to the Parcel2Go API in January 2027, so Parcel Monkey uses the Parcel2Go credentials.</p><table class="form-table">';
        foreach (self::fields() as $k => $f) {
            $has = self::get($k) !== '';
            echo '<tr><th><label for="sf_' . $k . '">' . esc_html($f[0]) . '</label></th><td>';
            if ($f[1]) {
                echo '<input id="sf_' . $k . '" type="password" autocomplete="off" class="regular-text" name="' . $k . '" placeholder="' . ($has ? 'saved (hidden), type to replace' : 'not set') . '"> ';
                if ($has) echo '<label><input type="checkbox" name="clear_' . $k . '" value="1"> remove</label>';
            } else {
                echo '<input id="sf_' . $k . '" type="text" class="regular-text" name="' . $k . '" value="' . esc_attr(self::get($k)) . '">';
            }
            echo '</td></tr>';
        }
        echo '</table>';
        submit_button('Save settings');
        echo '</form><h2>Last raw replies (for troubleshooting)</h2>';
        foreach (self::providers() as $label => $fn) {
            $r = get_option('sas_ship_last_raw_' . $fn);
            if (!$r) continue;
            echo '<details style="margin:6px 0"><summary>' . esc_html($label . ' – ' . $r['time']) . '</summary><pre style="white-space:pre-wrap;max-height:300px;overflow:auto;background:#fff;border:1px solid #dcdcde;padding:8px">' . esc_html($r['raw']) . '</pre></details>';
        }
    }

    /* ---------- buttons on orders ---------- */
    public static function queue_buttons(): void {
        if (($_GET['page'] ?? '') !== 'sas-ebay-fulfilment' || !current_user_can('manage_woocommerce')) return;
        $base = admin_url('admin.php?page=' . self::PAGE . '&go=1&fulfil=');
        ?>
        <script>
        document.querySelectorAll('.sas-fulfil-card[id^="order-"]').forEach(function (card) {
            var id = card.id.replace('order-', '');
            var a = document.createElement('a');
            a.className = 'button button-primary'; a.style.margin = '8px 0';
            a.href = <?php echo wp_json_encode($base); ?> + encodeURIComponent(id);
            a.textContent = 'Find cheapest delivery';
            var head = card.querySelector('.sas-fulfil-head');
            (head && head.parentNode ? head.parentNode.insertBefore(a, head.nextSibling) : card.appendChild(a));
        });
        </script>
        <?php
    }

    public static function product_box(): void {
        add_meta_box('sas-ship-price', 'Price eBay Postage', function ($post) {
            echo '<p><a class="button" style="width:100%;text-align:center" href="' . esc_url(admin_url('admin.php?page=' . self::PAGE . '&go=1&product=' . (int) $post->ID)) . '">Price postage for this item</a></p><p class="description">Quotes this item\'s packed weight and size (Shipping tab) and sets the chosen service\'s price + ' . esc_html(rtrim(rtrim(number_format(self::markup(), 2), '0'), '.')) . '% as its eBay postage charge.</p>';
        }, 'product', 'side', 'high');
    }

    public static function set_postage(): void {
        $pid = absint($_GET['product'] ?? 0);
        if (!$pid || !current_user_can('edit_post', $pid)) wp_die('Not allowed.');
        check_admin_referer('sas_ship_set_postage_' . $pid);
        $charge = round((float) ($_GET['charge'] ?? 0), 2);
        if ($charge <= 0) wp_die('Invalid price.');
        update_post_meta($pid, '_sas_ebay_shipping_mode', 'set_per_item');
        update_post_meta($pid, '_sas_ebay_shipping_cost', number_format($charge, 2, '.', ''));
        delete_post_meta($pid, '_sas_ebay_additional_shipping_cost');
        update_post_meta($pid, '_sas_ebay_shipping_priced_with', sanitize_text_field(wp_unslash($_GET['svc'] ?? '')) . ' (' . current_time('mysql') . ')');
        update_option('sas_ebay_admin_notice', array('message' => 'eBay postage set to £' . number_format($charge, 2) . ' (' . sanitize_text_field(wp_unslash($_GET['svc'] ?? '')) . ' + ' . self::markup() . '%). If the item is already on eBay, click Update Live eBay Listing to apply it there.', 'type' => 'success', 'time' => time()), false);
        wp_safe_redirect(get_edit_post_link($pid, 'raw'));
        exit;
    }

    public static function order_box(): void {
        foreach (array('shop_order', 'woocommerce_page_wc-orders') as $screen) {
            add_meta_box('sas-ship-finder', 'Shipping Finder', function ($post_or_order) {
                $id = is_object($post_or_order) && method_exists($post_or_order, 'get_id') ? $post_or_order->get_id() : (int) ($post_or_order->ID ?? 0);
                echo '<p><a class="button button-primary" style="width:100%;text-align:center" href="' . esc_url(admin_url('admin.php?page=' . self::PAGE . '&go=1&order=' . $id)) . '">Find cheapest delivery</a></p><p class="description">Compares live courier prices for this order.</p>';
            }, $screen, 'side', 'default');
        }
    }
}

SAS_Shipping_Finder::init();
