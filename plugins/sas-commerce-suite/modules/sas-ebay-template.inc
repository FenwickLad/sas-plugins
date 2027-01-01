<?php
/**
 * SAS eBay listing template.
 * Builds the branded SAS HTML description (same design as the live SAS listings) for products created
 * through SAS Intake, adds it to the eBay inventory item and offer, and turns on Best Offer.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class SAS_Ebay_Template {
    const LOGO = 'https://i.postimg.cc/jdj9RK2b/specialist-auction-services-logo.jpg';
    const NAVY = '#0b1f5e';
    const MAX_DISCOUNT = 10; // percent

    public static function init(): void {
        add_filter('http_request_args', array(__CLASS__, 'filter_request'), 30, 2);
        add_action('admin_post_sas_ebay_template_preview', array(__CLASS__, 'preview'));
        add_action('admin_post_sas_ebay_refresh_drafts', array(__CLASS__, 'admin_refresh'));
        add_action('sas_ebay_refresh_draft', array(__CLASS__, 'refresh_one'), 10, 1);
        add_action('admin_notices', array(__CLASS__, 'review_queue_bar'));
        add_action('admin_post_sas_ebay_publish_all', array(__CLASS__, 'publish_all'));
        add_action('sas_ebay_publish_one', array(__CLASS__, 'publish_one'), 10, 1);
    }

    private static function intake_drafts(): array {
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'), array('key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS'))));
        return array_values(array_filter($ids, function ($id) { return get_post_meta($id, '_sas_ebay_status', true) !== 'published'; }));
    }

    public static function publish_all(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_ebay_publish_all');
        $n = 0;
        foreach (self::intake_drafts() as $pid) {
            update_post_meta($pid, '_sas_publish_result', 'queued');
            wp_schedule_single_event(time() + 3 + $n * 6, 'sas_ebay_publish_one', array((int) $pid));
            $n++;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'sas-ebay-review-queue'), admin_url('admin.php')));
        exit;
    }

    public static function publish_one($pid): void {
        $pid = (int) $pid;
        if (!class_exists('SAS_Ebay_Connector') || get_post_meta($pid, '_sas_ebay_status', true) === 'published') { update_post_meta($pid, '_sas_publish_result', 'ok (already live)'); return; }
        $p = wc_get_product($pid);
        if (!$p || ($p->managing_stock() && (int) $p->get_stock_quantity() < 1)) { update_post_meta($pid, '_sas_publish_result', 'skipped: no stock'); return; }
        $r = SAS_Ebay_Connector::publish_offer($pid);
        if (is_wp_error($r) && stripos($r->get_error_message(), 'condition') !== false) {
            // The chosen condition is not allowed in this eBay category: switch to the nearest allowed one and retry once.
            $fixed = self::fix_condition($pid);
            if ($fixed) {
                $u = SAS_Ebay_Connector::create_or_update_draft($pid);
                $r = is_wp_error($u) ? $u : SAS_Ebay_Connector::publish_offer($pid);
            }
        }
        update_post_meta($pid, '_sas_publish_result', is_wp_error($r) ? 'error: ' . $r->get_error_message() . ' [' . get_post_meta($pid, '_sas_condition_debug', true) . ']' : 'ok listing ' . ($r['listingId'] ?? ''));
    }

    /** Pick the closest condition eBay allows in the product's category. Returns the new condition or ''. */
    public static function fix_condition(int $pid): string {
        $cat = (string) get_post_meta($pid, '_sas_ebay_category_id', true);
        if ($cat === '' || !function_exists('sas_ebay_taxonomy_app_token')) return '';
        $tok = sas_ebay_taxonomy_app_token();
        if (is_wp_error($tok) || !$tok) return '';
        $res = wp_remote_get('https://api.ebay.com/sell/metadata/v1/marketplace/EBAY_GB/get_item_condition_policies?filter=' . rawurlencode('categoryIds:{' . $cat . '}'),
            array('timeout' => 25, 'headers' => array('Authorization' => 'Bearer ' . $tok, 'Accept' => 'application/json')));
        if (is_wp_error($res)) { update_post_meta($pid, '_sas_condition_debug', 'metadata: ' . $res->get_error_message()); return ''; }
        $raw = wp_remote_retrieve_body($res);
        $b = json_decode($raw, true);
        $allowed = array();
        foreach ((array) ($b['itemConditionPolicies'][0]['itemConditions'] ?? array()) as $c) $allowed[] = (int) ($c['conditionId'] ?? 0);
        update_post_meta($pid, '_sas_condition_debug', 'cat ' . $cat . ' allowed [' . implode(',', $allowed) . '] had ' . get_post_meta($pid, '_sas_ebay_condition', true) . ($allowed ? '' : ' raw ' . substr($raw, 0, 200)));
        if (!$allowed) return '';
        $id = array('NEW' => 1000, 'LIKE_NEW' => 2750, 'NEW_OTHER' => 1500, 'NEW_WITH_DEFECTS' => 1750, 'CERTIFIED_REFURBISHED' => 2000, 'SELLER_REFURBISHED' => 2500,
            'USED_EXCELLENT' => 3000, 'USED_VERY_GOOD' => 4000, 'USED_GOOD' => 5000, 'USED_ACCEPTABLE' => 6000, 'FOR_PARTS_OR_NOT_WORKING' => 7000);
        $ladder = array(1000 => array(1000, 1500, 2750), 1500 => array(1500, 1000, 2750, 3000), 2750 => array(2750, 1500, 3000), 3000 => array(3000, 4000, 5000),
            4000 => array(4000, 3000, 5000), 5000 => array(5000, 3000, 4000, 6000), 6000 => array(6000, 5000, 3000), 7000 => array(7000, 6000, 3000));
        $cur = $id[(string) get_post_meta($pid, '_sas_ebay_condition', true)] ?? 3000;
        foreach ($ladder[$cur] ?? array($cur, 3000) as $want) {
            if (in_array($want, $allowed, true)) {
                $enum = array_search($want, $id, true);
                if ($enum && $want !== $cur) { update_post_meta($pid, '_sas_ebay_condition', $enum); return $enum; }
                return '';
            }
        }
        return '';
    }

    public static function review_queue_bar(): void {
        if (($_GET['page'] ?? '') !== 'sas-ebay-review-queue' || !current_user_can('manage_woocommerce')) return;
        echo '<div class="notice notice-info"><p><strong>SAS eBay template:</strong> intake items are sent to eBay with the SAS branded description and Best Offer on (offers more than 10% below the price are declined automatically). '
            . '<a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_refresh_drafts'), 'sas_ebay_refresh_drafts')) . '">Update all intake listings (drafts and live) with the SAS template</a></p>';
        if (isset($_GET['sas_tpl_queued'])) echo '<p>' . (int) $_GET['sas_tpl_queued'] . ' draft(s) queued. They update one every few seconds; nothing is published.</p>';
        $all = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids', 'meta_key' => '_sas_template_status'));
        $ok = 0; $queued = 0; $errs = array();
        foreach ($all as $pid) {
            $st = (string) get_post_meta($pid, '_sas_template_status', true);
            if (strpos($st, 'applied') === 0) $ok++; elseif ($st === 'queued') $queued++; else $errs[] = '#' . $pid . ': ' . esc_html(substr($st, 7));
        }
        $pub = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids', 'meta_key' => '_sas_publish_result'));
        $pok = 0; $pq = 0; $perr = array();
        foreach ($pub as $pid) { $st = (string) get_post_meta($pid, '_sas_publish_result', true); if (strpos($st, 'ok') === 0) $pok++; elseif ($st === 'queued') $pq++; else $perr[] = '#' . $pid . ' ' . esc_html(get_the_title($pid)) . ': ' . esc_html($st); }
        $waiting = count(self::intake_drafts());
        echo '<p>' . ($waiting ? '<a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_publish_all'), 'sas_ebay_publish_all')) . '">Publish all ' . $waiting . ' intake drafts live on eBay</a>' : '') . '</p>';
        if ($pub) echo '<p>Publishing: ' . $pok . ' live' . ($pq ? ', ' . $pq . ' waiting' : '') . ($perr ? ', <strong>' . count($perr) . ' failed</strong>' : '') . '.</p>' . ($perr ? '<ul style="margin-left:18px;list-style:disc"><li>' . implode('</li><li>', array_slice($perr, 0, 40)) . '</li></ul>' : '');
        if ($all) echo '<p>Template status: ' . $ok . ' updated' . ($queued ? ', ' . $queued . ' waiting' : '') . ($errs ? ', <strong>' . count($errs) . ' failed</strong>' : '') . '.</p>' . ($errs ? '<ul style="margin-left:18px;list-style:disc"><li>' . implode('</li><li>', array_slice($errs, 0, 20)) . '</li></ul>' : '');
        echo '</div>';
    }

    /* ---------- apply to eBay API calls ---------- */
    public static function filter_request($args, $url) {
        if (strpos((string) $url, '/sell/inventory/v1/') === false || empty($args['body']) || !is_string($args['body'])) return $args;
        $method = strtoupper((string) ($args['method'] ?? 'GET'));
        $body = json_decode($args['body'], true);
        if (!is_array($body)) return $args;
        $pid = 0;
        if (preg_match('#/inventory_item/([^/?]+)$#', parse_url($url, PHP_URL_PATH), $m) && $method === 'PUT') {
            $pid = self::product_for_sku(rawurldecode($m[1]));
            if (isset($body['product']['title']) && function_exists('sas_ebay_plain_title')) {
                $body['product']['title'] = mb_substr(sas_ebay_plain_title($body['product']['title']), 0, 80);
                $args['body'] = wp_json_encode($body);
            }
            // The inventory item description is capped at 4,000 characters by eBay; the branded template goes in the
            // offer's listing description (which is what buyers see). Keep this one short and plain.
            if ($pid && self::applies($pid) && isset($body['product']['description'])) {
                $plain = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $body['product']['description'])));
                if ($plain === '') $plain = (string) ($body['product']['title'] ?? 'See listing description.');
                $body['product']['description'] = mb_substr($plain, 0, 3900);
                $args['body'] = wp_json_encode($body);
            }
        } elseif (preg_match('#/offer(/[^/]+)?$#', parse_url($url, PHP_URL_PATH)) && in_array($method, array('POST', 'PUT'), true)) {
            $sku = (string) ($body['sku'] ?? '');
            if ($sku === '' && preg_match('#/offer/([^/?]+)$#', parse_url($url, PHP_URL_PATH), $m)) {
                $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => '_sas_ebay_offer_id', 'meta_value' => rawurldecode($m[1])));
                $pid = $ids ? (int) $ids[0] : 0;
            } else {
                $pid = self::product_for_sku($sku);
            }
            if ($pid && self::applies($pid)) {
                $body['listingDescription'] = self::render($pid);
                $body['listingPolicies'] = is_array($body['listingPolicies'] ?? null) ? $body['listingPolicies'] : array();
                $terms = array('bestOfferEnabled' => true);
                $price = (float) ($body['pricingSummary']['price']['value'] ?? 0);
                if ($price > 0) {
                    // Max 10% off: offers below 90% of the price are declined automatically.
                    $floor = ceil($price * (1 - self::MAX_DISCOUNT / 100) * 100) / 100;
                    if ($floor > 0 && $floor < $price) $terms['autoDeclinePrice'] = array('value' => number_format($floor, 2, '.', ''), 'currency' => 'GBP');
                }
                $body['listingPolicies']['bestOfferTerms'] = $terms;
                $args['body'] = wp_json_encode($body);
            }
        }
        return $args;
    }

    private static function product_for_sku(string $sku): int {
        if ($sku === '') return 0;
        $id = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($sku) : 0;
        if (!$id && preg_match('/^SAS-(\d+)$/', $sku, $m)) $id = (int) $m[1];
        return $id;
    }

    /** Only products that came through SAS Intake get the generated template; hand-made listings are left alone. */
    private static function applies(int $pid): bool {
        return (bool) get_post_meta($pid, '_sas_intake_item_id', true) && !get_post_meta($pid, '_sas_ebay_custom_description', true);
    }

    /* ---------- the template ---------- */
    public static function render(int $pid): string {
        $p = wc_get_product($pid);
        if (!$p) return '';
        $r = get_post_meta($pid, '_sas_ai_result', true);
        $r = is_array($r) ? $r : array();
        $ident = is_array($r['identification'] ?? null) ? $r['identification'] : array();
        $listing = is_array($r['listing'] ?? null) ? $r['listing'] : array();
        $specs = is_array($r['specifications'] ?? null) ? $r['specifications'] : array();
        $e = function ($s) { $t = self::safe_text(wp_strip_all_tags((string) $s)); if (function_exists('sas_clean_listing_text')) $t = sas_clean_listing_text($t); return esc_html($t); };

        $cond_code = (string) get_post_meta($pid, '_sas_ebay_condition', true);
        $cond_label = array('NEW' => 'New', 'LIKE_NEW' => 'Like New', 'NEW_OTHER' => 'New (Other)', 'USED_EXCELLENT' => 'Used – Excellent', 'USED_VERY_GOOD' => 'Used – Very Good', 'USED_GOOD' => 'Used – Good', 'USED_ACCEPTABLE' => 'Used – Acceptable', 'FOR_PARTS_OR_NOT_WORKING' => 'For Parts / Untested')[$cond_code] ?? 'Used';
        $cond_override = trim((string) get_post_meta($pid, '_sas_condition_label', true));
        if ($cond_override !== '') $cond_label = $cond_override;
        $qty = max(1, (int) $p->get_stock_quantity());
        $brand = trim((string) ($ident['brand'] ?? ''));
        if ($brand === '' || preg_match('/unconfirmed|unknown|possibly|not visible|no brand|unbranded|n\/a/i', $brand)) $brand = 'Unbranded';
        $type = trim((string) ($ident['product_type'] ?? ''));
        $model = trim((string) ($ident['model'] ?? ''));
        $title = $p->get_name();
        $subtitle = trim(wp_strip_all_tags((string) ($listing['short_description'] ?? $p->get_short_description())));
        $summary = trim((string) ($listing['condition_summary'] ?? ''));
        $full = (string) ($listing['full_description'] ?? $p->get_description());
        $full = preg_replace('#<p><em>Draft created automatically.*?</p>#s', '', $full);
        $paras = array_filter(array_map('trim', preg_split('/\n\s*\n|<\/p>\s*<p>|<br\s*\/?>\s*<br\s*\/?>/i', wp_strip_all_tags(str_replace(array('</p>', '<br>', '<br/>', '<br />'), "\n\n", $full)))));
        $img = wp_get_attachment_url((int) $p->get_image_id());

        $tile = function ($big, $small) use ($e) {
            // Wrapping boxes (not a fixed 4-column table) so phones show 2 per row instead of overflowing the screen.
            return '<div style="flex:1 1 130px;box-sizing:border-box;min-width:0;background:#fff;border:1px solid #dde3ec;border-top:4px solid ' . self::NAVY . ';padding:12px 8px;text-align:center;"><div style="font-size:' . (mb_strlen($big) > 12 ? '16' : '22') . 'px;line-height:1.25;font-weight:700;color:' . self::NAVY . ';overflow-wrap:anywhere;">' . $e($big) . '</div><div style="font-size:11px;text-transform:uppercase;color:#667085;margin-top:4px;">' . $e($small) . '</div></div>';
        };
        $section = function ($t) { return '<div style="background:' . self::NAVY . ';color:#fff;padding:12px 16px;font-size:19px;font-weight:700;">' . esc_html($t) . '</div>'; };
        $row = function ($k, $v) use ($e) { return '<tr><td style="padding:9px 10px;background:#f3f5f9;border:1px solid #dfe4ec;font-weight:700;width:42%;vertical-align:top;overflow-wrap:anywhere;">' . $e($k) . '</td><td style="padding:9px 10px;border:1px solid #dfe4ec;vertical-align:top;overflow-wrap:anywhere;">' . $e($v) . '</td></tr>'; };

        $badge = mb_strtoupper($cond_label . ($qty > 1 ? ' • ' . $qty . ' Available' : ''));
        $h = '<div style="max-width:1100px;width:100%;box-sizing:border-box;margin:0 auto;background:#fff;box-shadow:0 0 0 1px #d9dee7;font-family:Arial,Helvetica,sans-serif;font-size:15px;color:#172033;line-height:1.55;overflow-wrap:break-word;word-wrap:break-word;">';
        $h .= '<div style="background:' . self::NAVY . ';padding:18px 14px;text-align:center;"><img src="' . esc_url(self::LOGO) . '" alt="SAS Specialist Auction Services" style="display:block;max-width:180px;width:60%;height:auto;margin:0 auto 10px;border:0;"><div style="color:#fff;font-size:13px;letter-spacing:2.2px;text-transform:uppercase;font-weight:700;">Specialist Auction Services</div><div style="color:#cbd5f0;font-size:13px;margin-top:4px;">Specialist • Commercial • Industrial • Bespoke Assets</div></div>';
        if (sas_price_excludes_vat((float) (get_post_meta($p->get_id(), '_sas_ebay_price', true) ?: $p->get_regular_price()))) {
            $h .= '<div data-sas-vat-notice="1" style="background:#fff7e6;border:2px solid #b7791f;color:#5c3d0a;padding:12px 14px;margin:0;font-size:14px;line-height:1.55;text-align:center;"><strong style="font-size:16px;">PRICE EXCLUDES VAT</strong><br>VAT at 20% will be added to the price shown.</div>';
        } else {
            $h .= '<div data-sas-vat-notice="1" style="background:#eef6ee;border:2px solid #2e7d32;color:#173d19;padding:12px 14px;margin:0;font-size:14px;line-height:1.55;text-align:center;"><strong style="font-size:16px;">PRICE INCLUDES VAT</strong><br>The price shown is the price you pay. No VAT is added at checkout.</div>';
        }
        $h .= '<div style="padding:24px 16px 20px;text-align:center;border-bottom:1px solid #dfe4ec;"><div style="display:inline-block;background:#edf2ff;color:' . self::NAVY . ';padding:7px 12px;border-radius:999px;font-size:12px;font-weight:700;letter-spacing:1px;margin-bottom:16px;">' . $e($badge) . '</div><h1 style="margin:0 auto;color:' . self::NAVY . ';font-size:clamp(22px,6vw,32px);line-height:1.2;max-width:900px;overflow-wrap:anywhere;">' . $e($title) . '</h1>' . ($subtitle ? '<p style="margin:12px auto 0;max-width:900px;font-size:16px;color:#4d5870;">' . $e($subtitle) . '</p>' : '') . '</div>';
        $h .= '<div style="padding:14px 12px;background:#f7f8fb;"><div style="display:flex;flex-wrap:wrap;gap:8px;">'
            . $tile($cond_label, 'Condition') . $tile((string) $qty, $qty > 1 ? 'Available' : 'Quantity') . $tile($brand, 'Brand') . $tile($model !== '' && mb_strlen($model) <= 18 ? $model : ($type !== '' ? (mb_strlen($type) > 18 ? 'See details' : $type) : 'See details'), $model !== '' && mb_strlen($model) <= 18 ? 'Model' : 'Type')
            . '</div></div>';
        if ($type !== '' || $summary !== '') {
            $h .= '<div style="padding:20px 16px 6px;"><div style="background:' . self::NAVY . ';color:#fff;padding:16px;">' . ($type ? '<div style="font-size:19px;font-weight:700;margin-bottom:7px;">' . $e(ucfirst($type)) . '</div>' : '') . ($summary ? '<div style="font-size:15px;color:#e8ecf7;">' . $e($summary) . '</div>' : '') . '</div></div>';
        }
        if ($paras) {
            $h .= '<div style="padding:6px 16px 20px;">';
            foreach (array_slice($paras, 0, 8) as $para) $h .= '<p>' . $e($para) . '</p>';
            $h .= '</div>';
        }
        $rows = '';
        $seen = array();
        $add = function ($k, $v) use (&$rows, &$seen, $row) {
            $key = mb_strtolower(trim((string) $k));
            $val = mb_strtolower(trim((string) $v));
            if ($key === '' || $val === '' || isset($seen['k:' . $key]) || ($key !== 'model' && isset($seen['v:' . $val]) && in_array($key, array('part / reference', 'mpn'), true))) return;
            $seen['k:' . $key] = 1; $seen['v:' . $val] = 1;
            $rows .= $row($k, $v);
        };
        $add('Brand', $brand);
        if ($model !== '') $add('Model', $model);
        if (!empty($ident['mpn_reference'])) $add('Part / reference', $ident['mpn_reference']);
        foreach ($specs as $sp) {
            if (!is_array($sp) || empty($sp['name']) || !isset($sp['value']) || $sp['value'] === '' || ($sp['certainty'] ?? '') === 'needs_review') continue;
            if (preg_match('/^(condition|brand)$/i', trim($sp['name']))) continue;
            $add($sp['name'], $sp['value']);
        }
        $add('Condition', $cond_label);
        $add('Quantity available', (string) $qty);
        $h .= $section('Key Details') . '<div style="padding:16px;"><table cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;table-layout:fixed;">' . $rows . '</table></div>';
        // No product image in the description: eBay shows the listing photos itself, and an image served from the
        // shop's own domain counts as an external website reference under eBay's off-eBay sales policy.
        $h .= $section('Collection / Delivery') . '<div style="padding:12px 16px 16px;"><p>Dispatched from County Durham by tracked courier at the postage cost shown.</p><p>Collection in person is available by prior appointment after purchase. Please message us through eBay Messages to arrange.</p></div>';
        $important = $cond_code === 'FOR_PARTS_OR_NOT_WORKING'
            ? 'This item is untested and is sold for parts or repair, with no guarantee that it works. Please review the photos carefully. The buyer is responsible for confirming size, compatibility and fitment before purchase.'
            : 'Please review all photos carefully. The buyer is responsible for confirming size, compatibility and fitment before purchase. Please contact us through eBay Messages if you require any additional information.';
        $h .= '<div style="background:#f5f7fb;padding:18px 16px;border-top:1px solid #dfe4ec;border-bottom:1px solid #dfe4ec;"><div style="font-size:18px;color:' . self::NAVY . ';font-weight:700;margin-bottom:8px;">Important Information</div><div style="font-size:14px;color:#4d5870;">' . esc_html($important) . '</div></div>';
        $h .= '<div style="background:#071747;color:#fff;padding:22px 16px;text-align:center;"><div style="font-size:22px;font-weight:700;margin-bottom:8px;">Questions Welcome</div><div style="max-width:820px;margin:0 auto;color:#d7def2;font-size:15px;">Please contact us through eBay Messages. Sensible offers considered.</div></div>';
        $h .= '<div style="background:' . self::NAVY . ';color:#cdd5ed;padding:14px 20px;text-align:center;font-size:12px;">Specialist Auction Services • Specialist, Commercial &amp; Industrial Assets</div></div>';
        return $h;
    }

    /** Remove anything eBay treats as off-eBay contact details: web addresses, emails, phone numbers, UK postcodes. */
    public static function safe_text(string $t): string {
        $t = preg_replace('#\b(?:https?://|www\.)\S+#i', '', $t);
        $t = preg_replace('#\b[\w.+-]+@[\w-]+\.[\w.]+\b#', '', $t);
        $t = preg_replace('#\b[a-z0-9-]+\.(?:com|co\.uk|uk|net|org|shop|store|io)\b#i', '', $t);
        $t = preg_replace('#(?<!\d)(?:\+44\s?|0)\d{2,4}[\s-]?\d{3,4}[\s-]?\d{3,4}(?!\d)#', '', $t);
        $t = preg_replace('#\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b#', '', $t);
        // Drop the AI's internal certainty notes, e.g. "(operator-stated, not verified from photos)".
        $t = preg_replace('/\s*\((?:[^()]*\b(?:operator[- ]stated|not verified|unverified|unconfirmed|needs review|to be confirmed)\b[^()]*)\)/i', '', $t);
        $t = preg_replace('/\s*\boperator[- ]stated\b,?/i', '', $t);
        $t = str_replace(array('()', ' ,', ' .'), array('', ',', '.'), $t);
        return trim(preg_replace('/\s{2,}/', ' ', $t));
    }

    /* ---------- admin: preview + bulk refresh ---------- */
    public static function preview(): void {
        $pid = absint($_GET['product_id'] ?? 0);
        if (!$pid || !current_user_can('edit_post', $pid)) wp_die('Not allowed.');
        nocache_headers();
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>eBay preview</title></head><body style="margin:0;padding:20px;background:#eef1f6">' . self::render($pid) . '</body></html>';
        exit;
    }

    public static function admin_refresh(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_ebay_refresh_drafts');
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 300, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'), array('key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS'))));
        $n = 0;
        foreach ($ids as $pid) {
            wp_schedule_single_event(time() + 3 + $n * 6, 'sas_ebay_refresh_draft', array((int) $pid));
            update_post_meta($pid, '_sas_template_status', 'queued');
            $n++;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'sas-ebay-review-queue', 'sas_tpl_queued' => $n), admin_url('admin.php')));
        exit;
    }

    public static function refresh_one($pid): void {
        $pid = (int) $pid;
        if (!class_exists('SAS_Ebay_Connector')) return;
        $r = SAS_Ebay_Connector::create_or_update_draft($pid); // on a live offer this revises the live listing
        update_post_meta($pid, '_sas_template_status', is_wp_error($r) ? 'error: ' . $r->get_error_message() : 'applied ' . current_time('mysql'));
    }
}
SAS_Ebay_Template::init();

/* Keep eBay and the website together: when an intake product goes live on eBay, publish it on the website too. */
function sas_ebay_sync_site_status($meta_id, $post_id, $meta_key, $value) {
    if ($meta_key !== '_sas_ebay_status' || $value !== 'published' || get_post_type($post_id) !== 'product') return;
    if (get_post_status($post_id) !== 'publish') wp_update_post(array('ID' => (int) $post_id, 'post_status' => 'publish'));
}
add_action('added_post_meta', 'sas_ebay_sync_site_status', 10, 4);
add_action('updated_post_meta', 'sas_ebay_sync_site_status', 10, 4);

/* One-time (31 Dec 2026): put back "published" on live listings that a template refresh had marked as draft,
   and resend titles that contain "&" so eBay shows "&" instead of "&amp;". Runs on any page load, via WP cron. */
add_action('init', function () {
    if (get_option('sas_tpl_mobile_20270101')) return;
    update_option('sas_tpl_mobile_20270101', array('time' => current_time('mysql'), 'state' => 'started'), false);
    $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
        'meta_query' => array(array('key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS'))));
    $restored = 0; $queued = 0;
    foreach ($ids as $pid) {
        if (get_post_meta($pid, '_sas_ebay_listing_id', true) && get_post_meta($pid, '_sas_ebay_status', true) === 'draft') { update_post_meta($pid, '_sas_ebay_status', 'published'); $restored++; }
        if (get_post_meta($pid, '_sas_intake_item_id', true)) { // resend every intake listing: mobile-friendly template + plain "&" titles
            wp_schedule_single_event(time() + 10 + $queued * 8, 'sas_ebay_refresh_draft', array((int) $pid));
            update_post_meta($pid, '_sas_template_status', 'queued');
            $queued++;
        }
    }
    update_option('sas_tpl_mobile_20270101', array('time' => current_time('mysql'), 'restored' => $restored, 'queued' => $queued), false);
}, 99);

/* One-time: publish on the website every product already live on eBay. */
add_action('admin_init', function () {
    if (get_option('sas_site_sync_20261231') || !current_user_can('manage_woocommerce')) return;
    $ids = get_posts(array('post_type' => 'product', 'post_status' => array('draft', 'pending', 'private'), 'posts_per_page' => -1, 'fields' => 'ids',
        'meta_query' => array(array('key' => '_sas_ebay_status', 'value' => 'published'))));
    $n = 0;
    foreach ($ids as $id) { wp_update_post(array('ID' => (int) $id, 'post_status' => 'publish')); $n++; }
    update_option('sas_site_sync_20261231', array('time' => current_time('mysql'), 'published' => $n), false);
});

/* One-time (1 Jan 2027): Marc confirmed the window regulators (#1095) came off a 2007 Land Rover Defender 110 Puma TDCi. */
add_action('init', function () {
    if (get_option('sas_fix_1095b_20270101')) return;
    update_option('sas_fix_1095b_20270101', array('time' => current_time('mysql'), 'state' => 'started'), false);
    $pid = 1095;
    if (get_post_type($pid) !== 'product' || stripos((string) get_post_field('post_title', $pid), 'regulator') === false) {
        update_option('sas_fix_1095b_20270101', array('time' => current_time('mysql'), 'state' => 'skipped: product not found'), false);
        return;
    }
    wp_update_post(array('ID' => $pid, 'post_title' => 'Land Rover Defender 110 Puma TDCi 2007 Window Regulators Pair Driver & Passenger'));
    $a = json_decode((string) get_post_meta($pid, '_sas_ebay_aspects_json', true), true);
    if (!is_array($a)) $a = array();
    $a['Compatible Make'] = array('Land Rover');
    $a['Compatible Model'] = array('Defender 110 Puma TDCi');
    $a['Donor Vehicle'] = array('2007 Land Rover Defender 110 Puma TDCi');
    $a['Type'] = array('Manual Window Regulator');
    update_post_meta($pid, '_sas_ebay_aspects_json', wp_json_encode($a));
    $r = get_post_meta($pid, '_sas_ai_result', true);
    if (is_array($r)) {
        $r['specifications'] = is_array($r['specifications'] ?? null) ? $r['specifications'] : array();
        $r['specifications'] = array_values(array_filter($r['specifications'], function ($sp) { return !is_array($sp) || !in_array($sp['name'] ?? '', array('Fits', 'Removed from'), true); }));
        array_unshift($r['specifications'], array('name' => 'Removed from', 'value' => '2007 Land Rover Defender 110 Puma TDCi', 'certainty' => 'confirmed'));
        array_unshift($r['specifications'], array('name' => 'Fits', 'value' => 'Land Rover Defender 110 Puma TDCi', 'certainty' => 'confirmed'));
        $r['identification'] = is_array($r['identification'] ?? null) ? $r['identification'] : array();
        $r['identification']['model'] = 'Defender 110 Puma';
        update_post_meta($pid, '_sas_ai_result', $r);
    }
    wp_schedule_single_event(time() + 30, 'sas_ebay_refresh_draft', array($pid));
    update_option('sas_fix_1095b_20270101', array('time' => current_time('mysql'), 'state' => 'done, eBay resend queued'), false);
}, 100);

/* One-time (1 Jan 2027): #1095 description still said fitment was unconfirmed; Marc confirmed 2007 Defender 110 Puma TDCi. */
function sas_fix_1095_text($t) {
    $t = (string) $t;
    $t = preg_replace('/described as Land Rover driver and passenger side/i', 'removed from a 2007 Land Rover Defender 110 Puma TDCi, driver and passenger side', $t);
    $t = preg_replace('/The Land Rover model, years of fitment and part numbers have not been confirmed\.\s*/i', 'Removed from a 2007 Land Rover Defender 110 Puma TDCi. Part numbers have not been checked, so ', $t);
    $t = preg_replace('/Model fitment is unconfirmed, so please compare with your original parts\./i', 'Removed from a 2007 Land Rover Defender 110 Puma TDCi; please compare with your original parts.', $t);
    $t = str_replace('so Please compare', 'so please compare', $t);
    return $t;
}
add_action('init', function () {
    if (get_option('sas_fix_1095c_20270101')) return;
    update_option('sas_fix_1095c_20270101', array('time' => current_time('mysql'), 'state' => 'started'), false);
    $pid = 1095;
    if (get_post_type($pid) !== 'product') return;
    $p = get_post($pid);
    wp_update_post(array('ID' => $pid, 'post_content' => sas_fix_1095_text($p->post_content), 'post_excerpt' => sas_fix_1095_text($p->post_excerpt)));
    $r = get_post_meta($pid, '_sas_ai_result', true);
    if (is_array($r) && is_array($r['listing'] ?? null)) {
        foreach (array('short_description', 'full_description', 'condition_summary') as $k) if (isset($r['listing'][$k])) $r['listing'][$k] = sas_fix_1095_text($r['listing'][$k]);
        update_post_meta($pid, '_sas_ai_result', $r);
    }
    wp_schedule_single_event(time() + 30, 'sas_ebay_refresh_draft', array($pid));
    update_option('sas_fix_1095c_20270101', array('time' => current_time('mysql'), 'state' => 'done'), false);
}, 101);

/* One-time (1 Jan 2027, Marc approved): remove the repeated "Removed from..." sentence in #1095's summary, then resend
   every intake listing so the AI certainty notes ("operator-stated, not verified...") disappear from eBay descriptions. */
add_action('init', function () {
    if (get_option('sas_tidy_20270101b')) return;
    update_option('sas_tidy_20270101b', array('time' => current_time('mysql'), 'state' => 'started'), false);
    $dup = ' Removed from a 2007 Land Rover Defender 110 Puma TDCi; please compare with your original parts.';
    if (get_post_type(1095) === 'product') {
        $p = get_post(1095);
        wp_update_post(array('ID' => 1095, 'post_excerpt' => str_replace($dup, ' Please compare with your original parts.', (string) $p->post_excerpt)));
        $r = get_post_meta(1095, '_sas_ai_result', true);
        if (is_array($r) && isset($r['listing']['short_description'])) { $r['listing']['short_description'] = str_replace($dup, ' Please compare with your original parts.', $r['listing']['short_description']); update_post_meta(1095, '_sas_ai_result', $r); }
    }
    $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
        'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'), array('key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS'))));
    $n = 0;
    foreach ($ids as $pid) { wp_schedule_single_event(time() + 20 + $n * 8, 'sas_ebay_refresh_draft', array((int) $pid)); update_post_meta($pid, '_sas_template_status', 'queued'); $n++; }
    update_option('sas_tidy_20270101b', array('time' => current_time('mysql'), 'queued' => $n), false);
}, 102);

/* One-time (1 Jan 2027, Marc asked): #1095 shows "Used – Good" to match its description. eBay's own condition stays
   "Used" because this vehicle-parts category has only one used grade. */
add_action('init', function () {
    if (get_option('sas_fix_1095d_20270101')) return;
    update_option('sas_fix_1095d_20270101', array('time' => current_time('mysql')), false);
    if (get_post_type(1095) !== 'product') return;
    update_post_meta(1095, '_sas_condition_label', 'Used – Good');
    wp_schedule_single_event(time() + 15, 'sas_ebay_refresh_draft', array(1095));
}, 103);

/* One-time (1 Jan 2027, Marc approved): clean AI notes/off-eBay wording from existing intake products on the website,
   set the condition badge from the intake choice, add vehicle fitment where stated, then resend every intake listing. */
add_action('init', function () {
    if (get_option('sas_quality_20270101') || !function_exists('sas_clean_ai_result')) return;
    update_option('sas_quality_20270101', array('time' => current_time('mysql'), 'state' => 'started'), false);
    $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
        'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'))));
    $n = 0;
    foreach ($ids as $pid) {
        $p = get_post($pid);
        $content = implode("\n\n", array_map('sas_clean_listing_text', preg_split('/\n\s*\n/', wp_strip_all_tags(str_replace(array('</p>', '<br>', '<br />'), "\n\n", (string) $p->post_content)))));
        wp_update_post(array('ID' => $pid, 'post_content' => wpautop($content), 'post_excerpt' => sas_clean_listing_text(wp_strip_all_tags((string) $p->post_excerpt)), 'post_title' => sas_clean_listing_text((string) $p->post_title)));
        $r = get_post_meta($pid, '_sas_ai_result', true);
        if (is_array($r)) update_post_meta($pid, '_sas_ai_result', sas_clean_ai_result($r));
        $item = absint(get_post_meta($pid, '_sas_intake_item_id', true));
        $cl = $item && class_exists('SAS_Listing_Quality') ? SAS_Listing_Quality::condition_label((string) get_post_meta($item, '_sas_intake_condition', true)) : '';
        if ($cl !== '' && !get_post_meta($pid, '_sas_condition_label', true)) update_post_meta($pid, '_sas_condition_label', $cl);
        if (get_post_meta($pid, '_sas_ebay_offer_id', true)) {
            wp_schedule_single_event(time() + 20 + $n * 10, 'sas_quality_resend', array((int) $pid));
            update_post_meta($pid, '_sas_template_status', 'queued');
            $n++;
        }
    }
    update_option('sas_quality_20270101', array('time' => current_time('mysql'), 'queued' => $n), false);
}, 104);
add_action('sas_quality_resend', function ($pid) {
    $pid = (int) $pid;
    SAS_Ebay_Template::refresh_one($pid);
    if (class_exists('SAS_Listing_Quality')) {
        $fit = SAS_Listing_Quality::apply_fitment($pid);
        update_post_meta($pid, '_sas_fitment_result', is_wp_error($fit) ? $fit->get_error_message() : ($fit ?: 'not a vehicle part / none stated'));
    }
});
