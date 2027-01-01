<?php
/**
 * SAS Prepare for eBay.
 * Takes an AI-researched draft product and fills in everything eBay needs:
 * category, condition, item specifics, packed weight/size, postage (estimate + markup)
 * and creates the unpublished eBay draft offer. Nothing is published.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class SAS_Ebay_Prepare {
    const HOOK = 'sas_ebay_prepare_product';

    /** Estimated drop-off courier prices (inc VAT) by packed weight, used until live Shipping Finder quotes are available. */
    const TARIFF = array(2 => 6.95, 5 => 9.95, 10 => 11.95, 15 => 13.95, 20 => 15.95, 30 => 21.95);
    // Pallet2Ship cheapest half pallet DH2 -> London (long-haul worst case), inc VAT, Jan 2027. Override with option sas_pallet_base_cost.
    const PALLET_ESTIMATE = 123.65;

    public static function init(): void {
        add_action(self::HOOK, array(__CLASS__, 'run'), 10, 1);
        add_action('admin_post_sas_ebay_prepare', array(__CLASS__, 'admin_one'));
        add_action('admin_post_sas_ebay_prepare_today', array(__CLASS__, 'admin_today'));
    }

    public static function schedule(int $product_id, int $delay = 10): void {
        if (!wp_next_scheduled(self::HOOK, array($product_id))) {
            wp_schedule_single_event(time() + $delay, self::HOOK, array($product_id));
        }
        update_post_meta($product_id, '_sas_prep_status', 'queued');
    }

    /* ---------- admin actions ---------- */
    public static function admin_one(): void {
        $pid = absint($_GET['product_id'] ?? 0);
        if (!$pid || !current_user_can('edit_post', $pid)) wp_die('Not allowed.');
        check_admin_referer('sas_ebay_prepare_' . $pid);
        self::schedule($pid, 2);
        wp_safe_redirect(add_query_arg(array('page' => 'sas-intake-queue', 'sas_prep_queued' => 1), admin_url('admin.php')));
        exit;
    }

    public static function admin_today(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_ebay_prepare_today');
        $date = sanitize_text_field($_GET['date'] ?? current_time('Y-m-d'));
        $items = get_posts(array(
            'post_type' => 'sas_intake_item', 'post_status' => 'publish', 'posts_per_page' => 200, 'fields' => 'ids',
            'date_query' => array(array('after' => $date . ' 00:00:00', 'before' => $date . ' 23:59:59', 'inclusive' => true)),
        ));
        $n = 0;
        foreach ($items as $item_id) {
            $pid = absint(get_post_meta($item_id, '_sas_intake_product_id', true));
            if (!$pid || get_post_type($pid) !== 'product') continue;
            if (get_post_meta($item_id, '_sas_intake_status', true) !== 'ai_ready') continue;
            if (get_post_meta($pid, '_sas_ebay_status', true) === 'published') continue;
            self::schedule($pid, 5 + $n * 25); // spread out so each runs in its own request
            $n++;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'sas-intake-queue', 'sas_prep_queued' => $n), admin_url('admin.php')));
        exit;
    }

    /* ---------- the work ---------- */
    public static function run($product_id): void {
        $product_id = (int) $product_id;
        $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
        if (!$product) return;
        if (get_post_meta($product_id, '_sas_ebay_status', true) === 'published') return;
        if (get_transient('sas_prep_lock_' . $product_id)) return;
        set_transient('sas_prep_lock_' . $product_id, 1, 300);
        update_post_meta($product_id, '_sas_prep_status', 'running');
        $log = array();
        $warn = array();

        try {
            $item_id = absint(get_post_meta($product_id, '_sas_intake_item_id', true));
            $result = get_post_meta($product_id, '_sas_ai_result', true);
            if (!is_array($result)) $result = array();

            // 1. Category: Claude chooses from several rounds of eBay suggestions and rates its confidence.
            $category = (string) get_post_meta($product_id, '_sas_ebay_category_id', true);
            $category_name = '';
            if ($category === '' && class_exists('SAS_Listing_Quality')) {
                $pick = SAS_Listing_Quality::pick_category($product_id, $result);
                if (is_wp_error($pick)) {
                    $warn[] = 'Category: ' . $pick->get_error_message();
                } else {
                    list($category, $category_name, $conf, $why) = $pick;
                    update_post_meta($product_id, '_sas_ebay_category_id', $category);
                    update_post_meta($product_id, '_sas_ebay_category_name', $category_name);
                    update_post_meta($product_id, '_sas_ebay_category_confidence', $conf);
                    update_post_meta($product_id, '_sas_ebay_category_reason', $why);
                    if ($conf !== 'high') $warn[] = 'Category needs a check (' . $conf . ' confidence): ' . $category_name;
                }
            } elseif ($category === '' && function_exists('sas_ebay_suggest_categories_for_product')) {
                $sug = sas_ebay_suggest_categories_for_product($product_id);
                if (!is_wp_error($sug) && !empty($sug[0]['category']['categoryId'])) {
                    $category = (string) $sug[0]['category']['categoryId'];
                    update_post_meta($product_id, '_sas_ebay_category_id', $category);
                }
            }
            $required = array();
            if ($category !== '' && function_exists('sas_ebay_required_aspects_summary')) {
                $req = sas_ebay_required_aspects_summary($category);
                if (!is_wp_error($req)) {
                    $required = $req;
                    update_post_meta($product_id, '_sas_ebay_required_aspects', $req);
                }
            }
            $log[] = 'Category ' . ($category ?: 'none') . ($category_name ? ' (' . $category_name . ')' : '');

            // 2. Condition from the intake choice.
            $cond_in = $item_id ? (string) get_post_meta($item_id, '_sas_intake_condition', true) : '';
            $map = array(
                'New / unused' => 'NEW_OTHER', 'Excellent used condition' => 'USED_EXCELLENT', 'Good used condition' => 'USED_GOOD',
                'Used with cosmetic wear' => 'USED_ACCEPTABLE', 'Untested' => 'FOR_PARTS_OR_NOT_WORKING', 'For parts / repair' => 'FOR_PARTS_OR_NOT_WORKING',
            );
            $cond = $map[$cond_in] ?? 'USED_GOOD';
            update_post_meta($product_id, '_sas_ebay_condition', $cond);
            if (class_exists('SAS_Listing_Quality') && ($cl = SAS_Listing_Quality::condition_label($cond_in)) !== '') update_post_meta($product_id, '_sas_condition_label', $cl);
            if (class_exists('SAS_Ebay_Template')) { $fixed = SAS_Ebay_Template::fix_condition($product_id); if ($fixed) $cond = $fixed; }
            $log[] = 'Condition ' . $cond;

            // 3 + 4. Item specifics and packed size from Claude.
            $ai = self::ask_claude($product, $result, $required, $cond_in, $item_id);
            if (is_wp_error($ai)) {
                $warn[] = 'AI: ' . $ai->get_error_message();
                $ai = array();
            }
            $aspects = self::clean_aspects($ai['aspects'] ?? array(), $required, $result);
            update_post_meta($product_id, '_sas_ebay_aspects_json', wp_json_encode($aspects));
            $log[] = count($aspects) . ' item specifics';

            $ship = is_array($ai['shipping'] ?? null) ? $ai['shipping'] : array();
            $kg = (float) ($ship['packed_weight_kg'] ?? 0);
            $dims = array((float) ($ship['length_cm'] ?? 0), (float) ($ship['width_cm'] ?? 0), (float) ($ship['height_cm'] ?? 0));
            if ($kg > 0) $product->set_weight(wc_format_decimal($kg, 2));
            if ($dims[0] > 0) { $product->set_length(wc_format_decimal($dims[0], 0)); $product->set_width(wc_format_decimal($dims[1], 0)); $product->set_height(wc_format_decimal($dims[2], 0)); }
            $product->save();
            $longest = max($dims);
            $pallet = (($ship['method'] ?? '') === 'pallet') || $kg > 30 || $longest > 150;

            // 5. Postage: estimate + markup (confirm with Shipping Finder once API keys are in).
            $markup = class_exists('SAS_Shipping_Finder') ? SAS_Shipping_Finder::markup() : 25.0;
            if ($pallet) {
                // Pallet2Ship cheapest (TPN Economy) DH2 -> London, inc VAT, Jan 2027: quarter/half £123.65, full £127.87.
                $rates = wp_parse_args((array) get_option('sas_pallet_rates', array()), array('half' => self::PALLET_ESTIMATE, 'full' => 127.87));
                $tall = max($dims[2], 0);
                $tier = ($kg > 600 || $tall > 110) ? 'full' : 'half';
                $cost = (float) $rates[$tier];
                update_post_meta($product_id, '_sas_pallet_tier', $tier);
                update_post_meta($product_id, '_sas_pallet', 1);
                if (function_exists('sas_elg_fulfilment_policies')) {
                    foreach (sas_elg_fulfilment_policies() as $pid => $p) {
                        if (stripos($p['name'], 'pallet') !== false) { update_post_meta($product_id, '_sas_ebay_fulfillment_policy_id', $pid); break; }
                    }
                }
                $log[] = 'Pallet item: SAS Pallet Delivery ' . ($tier === 'full' ? 'full pallet' : 'up to half pallet') . ' rate applied (UK mainland).';
            } else {
                $cost = 0;
                foreach (self::TARIFF as $max => $price) { if ($kg <= $max) { $cost = $price; break; } }
                if (!$cost) { $t = self::TARIFF; $cost = end($t); }
                if ($longest > 100) $cost += 10; // oversize
                if ($kg <= 0) $warn[] = 'No packed weight estimate: postage assumed up to 2 kg.';
            }
            $charge = ceil($cost * (1 + $markup / 100) * 100) / 100;
            if (get_post_meta($product_id, '_sas_ebay_shipping_cost', true) === '' || get_post_meta($product_id, '_sas_prep_postage_estimated', true)) {
                update_post_meta($product_id, '_sas_ebay_shipping_mode', 'set_per_item');
                update_post_meta($product_id, '_sas_ebay_shipping_cost', number_format($charge, 2, '.', ''));
                update_post_meta($product_id, '_sas_prep_postage_estimated', 1);
            }
            $log[] = ($pallet ? 'Pallet' : 'Parcel') . ' ' . ($kg ? $kg . ' kg' : '?') . ', postage £' . number_format($charge, 2) . ' (est.)';

            // 6. Validate, then create the unpublished eBay draft offer.
            if (function_exists('sas_ebay_validate_product_aspects')) {
                $v = sas_ebay_validate_product_aspects($product_id);
                if (empty($v['ok']) && !empty($v['missing'])) $warn[] = 'Missing item specifics: ' . implode(', ', $v['missing']);
            }
            if ($product->get_price() === '' && get_post_meta($product_id, '_sas_ebay_price', true) === '') {
                $warn[] = 'No price yet, so no eBay draft was created.';
            } elseif (class_exists('SAS_Ebay_Connector')) {
                $r = SAS_Ebay_Connector::create_or_update_draft($product_id);
                if (is_wp_error($r)) $warn[] = 'eBay draft: ' . $r->get_error_message();
                else $log[] = 'eBay draft offer ' . ($r['offerId'] ?? '');
                if (!is_wp_error($r) && class_exists('SAS_Listing_Quality')) {
                    $fit = SAS_Listing_Quality::apply_fitment($product_id);
                    if (is_wp_error($fit)) $warn[] = $fit->get_error_message(); elseif ($fit !== '') $log[] = $fit;
                }
            }

            update_post_meta($product_id, '_sas_prep_status', $warn ? 'needs_review' : 'ready');
        } catch (Throwable $e) {
            $warn[] = 'Error: ' . $e->getMessage();
            update_post_meta($product_id, '_sas_prep_status', 'error');
        }
        update_post_meta($product_id, '_sas_prep_log', array('time' => current_time('mysql'), 'done' => $log, 'warnings' => $warn));
        delete_transient('sas_prep_lock_' . $product_id);
    }

    private static function ask_claude($product, array $result, array $required, string $condition, int $item_id) {
        $key = trim((string) get_option('sas_anthropic_api_key', ''));
        if ($key === '') return new WP_Error('sas_prep_nokey', 'No Claude API key saved.');
        $model = trim((string) get_option('sas_intake_claude_model', '')) ?: 'claude-sonnet-5-6';
        $req = array();
        foreach ($required as $a) {
            $req[] = array('name' => $a['name'], 'required' => !empty($a['required']), 'selection_only' => ($a['mode'] ?? '') === 'SELECTION_ONLY', 'allowed_values' => $a['values'] ?? array());
        }
        $prompt = "You prepare eBay UK listings for Specialist Auction Services.\n\n"
            . "Product title: " . $product->get_name() . "\n"
            . "Description: " . mb_substr(wp_strip_all_tags($product->get_description()), 0, 1500) . "\n"
            . "Condition: " . ($condition ?: 'not stated') . "\n"
            . "Quantity: " . max(1, (int) $product->get_stock_quantity()) . "\n"
            . "AI research (identification and specifications): " . wp_json_encode(array('identification' => $result['identification'] ?? null, 'specifications' => $result['specifications'] ?? null)) . "\n"
            . "eBay item specifics for the chosen category: " . wp_json_encode($req) . "\n\n"
            . "Return ONLY JSON: {\"aspects\":{\"Name\":[\"value\"]},\"shipping\":{\"packed_weight_kg\":0,\"length_cm\":0,\"width_cm\":0,\"height_cm\":0,\"method\":\"parcel|pallet\",\"notes\":\"\"}}\n"
            . "Rules: fill every required item specific and as many recommended ones as the evidence supports. For selection_only specifics use one of allowed_values exactly. "
            . "Never invent model numbers or specifications: if the brand is unknown use \"Unbranded\"; if MPN is unknown use \"Does Not Apply\". Values must be short (under 65 characters). "
            . "Shipping is for ONE unit as it would be packed for a courier: estimate packed weight and box size from the item type, photo and specifications, erring slightly high. "
            . "Use method pallet only if the item would not reasonably go by parcel courier (over 30 kg, or longest side over 150 cm, or fragile bulky machinery).";
        $content = array();
        $thumb = (int) $product->get_image_id();
        if ($thumb) {
            $url = wp_get_attachment_url($thumb);
            if ($url && strpos($url, 'https://') === 0) $content[] = array('type' => 'image', 'source' => array('type' => 'url', 'url' => $url));
        }
        $content[] = array('type' => 'text', 'text' => $prompt);
        $res = wp_remote_post('https://api.anthropic.com/v1/messages', array(
            'timeout' => 90,
            'headers' => array('x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'),
            'body' => wp_json_encode(array('model' => $model, 'max_tokens' => 2000, 'messages' => array(array('role' => 'user', 'content' => $content)))),
        ));
        if (is_wp_error($res)) return $res;
        $body = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200) return new WP_Error('sas_prep_api', $body['error']['message'] ?? ('HTTP ' . wp_remote_retrieve_response_code($res)));
        $text = '';
        foreach ((array) ($body['content'] ?? array()) as $c) if (($c['type'] ?? '') === 'text') $text .= $c['text'];
        if (preg_match('/\{.*\}/s', $text, $m)) $text = $m[0];
        $json = json_decode($text, true);
        return is_array($json) ? $json : new WP_Error('sas_prep_json', 'Could not read the AI reply.');
    }

    private static function clean_aspects($aspects, array $required, array $result): array {
        $out = array();
        if (is_array($aspects)) {
            foreach ($aspects as $name => $vals) {
                $name = trim(wp_strip_all_tags((string) $name));
                if ($name === '' || mb_strlen($name) > 65) continue;
                $vals = array_values(array_filter(array_map(function ($v) { return mb_substr(trim(wp_strip_all_tags((string) $v)), 0, 65); }, (array) $vals)));
                if ($vals) $out[$name] = array_slice($vals, 0, 5);
            }
        }
        // Safe defaults eBay accepts when nothing is known.
        $names = array_map(function ($a) { return $a['name']; }, $required);
        foreach (array('Brand' => 'Unbranded', 'MPN' => 'Does Not Apply') as $n => $default) {
            if (in_array($n, $names, true) && empty($out[$n])) {
                $ident = $result['identification'] ?? array();
                $v = $n === 'Brand' ? (string) ($ident['brand'] ?? '') : (string) ($ident['mpn_reference'] ?? '');
                $out[$n] = array(($v !== '' && !preg_match('/unconfirmed|unknown|possibly|not visible|n\/a/i', $v)) ? mb_substr($v, 0, 65) : $default);
            }
        }
        return $out;
    }

    /** Status block for Intake Queue cards. */
    public static function panel(int $product_id): string {
        if (!$product_id) return '';
        $status = (string) get_post_meta($product_id, '_sas_prep_status', true);
        $log = get_post_meta($product_id, '_sas_prep_log', true);
        $labels = array('' => 'Not prepared', 'queued' => 'Queued…', 'running' => 'Preparing…', 'ready' => 'Ready to publish', 'needs_review' => 'Prepared – check notes', 'error' => 'Error');
        $colour = array('ready' => '#137333', 'needs_review' => '#b06000', 'error' => '#c5221f');
        $h = '<div style="margin-top:8px;padding:10px;border-radius:8px;background:#fff8ec;border:1px solid #f1dfbf"><strong>eBay:</strong> <span style="color:' . ($colour[$status] ?? '#475467') . '">' . esc_html($labels[$status] ?? $status) . '</span>';
        if (is_array($log)) {
            if (!empty($log['done'])) $h .= '<br><small>' . esc_html(implode(' · ', $log['done'])) . '</small>';
            foreach ((array) ($log['warnings'] ?? array()) as $w) $h .= '<br><small style="color:#b06000">⚠ ' . esc_html($w) . '</small>';
        }
        if (class_exists('SAS_Ebay_Template') && $status) {
            $h .= '<br><a class="button button-small" style="margin-top:6px" target="_blank" href="' . esc_url(admin_url('admin-post.php?action=sas_ebay_template_preview&product_id=' . $product_id)) . '">Preview eBay listing</a>';
        }
        if (!in_array($status, array('queued', 'running'), true) && get_post_meta($product_id, '_sas_ebay_status', true) !== 'published') {
            $h .= '<br><a class="button button-small" style="margin-top:6px" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_prepare&product_id=' . $product_id), 'sas_ebay_prepare_' . $product_id)) . '">' . ($status ? 'Prepare again' : 'Prepare for eBay') . '</a>';
        }
        return $h . '</div>';
    }
}
SAS_Ebay_Prepare::init();
