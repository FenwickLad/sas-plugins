<?php
/**
 * SAS Listing Quality (Jan 2027)
 * - sas_clean_listing_text(): strips the AI's certainty notes and eBay-risky "off-eBay" wording from buyer-facing text.
 * - AI category choice: Claude picks the best eBay category from several rounds of eBay suggestions and rates its
 *   confidence; anything not "high" is flagged for review.
 * - Vehicle fitment: for categories that support eBay parts compatibility, sends Make / Model / Year that the
 *   listing text actually states (nothing guessed).
 * - Condition label: the badge in the eBay description follows the condition chosen in the intake app.
 */
if (!defined('ABSPATH')) exit;

/** Buyer-facing clean-up used for the website and eBay. */
function sas_clean_listing_text($t) {
    $t = (string) $t;
    if ($t === '') return $t;
    // Certainty notes the research AI adds for the team, e.g. "(operator-stated, not verified from photos)".
    $t = preg_replace('/\s*\((?:[^()]*\b(?:operator[- ]stated|operator[- ]supplied|not verified|unverified|unconfirmed|needs review|to be confirmed|inferred|per operator)\b[^()]*)\)/i', '', $t);
    $t = preg_replace('/\s*\b(?:operator[- ]stated|per the operator|according to the operator)\b,?/i', '', $t);
    // Whole sentences that eBay reads as offering to deal outside eBay.
    $risky = '/(viewings? (?:welcome|recommended|by appointment|strongly)|inspect(?:ion)?[^.]{0,80}before (?:purchase|buying|bidding)|view(?:ing)?[^.]{0,60}before (?:purchase|buying|bidding)|by separate negotiation|available separately|quoted separately|at additional cost|call us|phone us|ring us|email us|visit our website|our website|whatsapp)/i';
    $parts = preg_split('/(?<=[.!?])\s+/', $t);
    $keep = array();
    foreach ($parts as $p) { if (!preg_match($risky, $p)) $keep[] = $p; }
    $t = implode(' ', $keep);
    $t = str_replace(array('()', ' ,', ' .', '  '), array('', ',', '.', ' '), $t);
    return trim($t);
}

/** Clean every buyer-facing string of an AI result (listing text, identification values, specifications). */
function sas_clean_ai_result(array $r): array {
    foreach (array('title', 'short_description', 'full_description', 'condition_summary') as $k) {
        if (isset($r['listing'][$k]) && is_string($r['listing'][$k])) {
            $r['listing'][$k] = $k === 'full_description'
                ? implode("\n\n", array_filter(array_map('sas_clean_listing_text', preg_split('/\n\s*\n/', $r['listing'][$k]))))
                : sas_clean_listing_text($r['listing'][$k]);
        }
    }
    foreach (array('brand', 'model', 'product_type', 'mpn_reference') as $k) {
        if (isset($r['identification'][$k]) && is_string($r['identification'][$k])) $r['identification'][$k] = sas_clean_listing_text($r['identification'][$k]);
    }
    if (isset($r['specifications']) && is_array($r['specifications'])) {
        foreach ($r['specifications'] as $i => $sp) {
            if (is_array($sp) && isset($sp['value']) && is_string($sp['value'])) $r['specifications'][$i]['value'] = sas_clean_listing_text($sp['value']);
        }
    }
    return $r;
}

final class SAS_Listing_Quality {
    const COND_LABELS = array(
        'New / unused' => 'New – Unused', 'Excellent used condition' => 'Used – Excellent', 'Good used condition' => 'Used – Good',
        'Used with cosmetic wear' => 'Used – Cosmetic Wear', 'Untested' => 'Untested', 'For parts / repair' => 'For Parts / Repair',
    );

    public static function condition_label(string $intake_condition): string {
        return self::COND_LABELS[$intake_condition] ?? '';
    }

    /* ---------------- Claude helper ---------------- */
    private static function claude(string $prompt, array $images = array(), int $max = 1500) {
        $key = trim((string) get_option('sas_anthropic_api_key', ''));
        if ($key === '') return new WP_Error('sas_lq_nokey', 'No Claude API key saved.');
        $model = trim((string) get_option('sas_intake_claude_model', '')) ?: 'claude-sonnet-5-6';
        $content = array();
        foreach ($images as $u) if ($u && strpos($u, 'https://') === 0) $content[] = array('type' => 'image', 'source' => array('type' => 'url', 'url' => $u));
        $content[] = array('type' => 'text', 'text' => $prompt);
        $res = wp_remote_post('https://api.anthropic.com/v1/messages', array(
            'timeout' => 90,
            'headers' => array('x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'),
            'body' => wp_json_encode(array('model' => $model, 'max_tokens' => $max, 'messages' => array(array('role' => 'user', 'content' => $content)))),
        ));
        if (is_wp_error($res)) return $res;
        $body = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200) return new WP_Error('sas_lq_api', $body['error']['message'] ?? ('HTTP ' . wp_remote_retrieve_response_code($res)));
        $text = '';
        foreach ((array) ($body['content'] ?? array()) as $c) if (($c['type'] ?? '') === 'text') $text .= $c['text'];
        if (preg_match('/\{.*\}/s', $text, $m)) $text = $m[0];
        $json = json_decode($text, true);
        return is_array($json) ? $json : new WP_Error('sas_lq_json', 'Could not read the AI reply.');
    }

    private static function suggestions(string $q): array {
        $q = trim(mb_substr(wp_strip_all_tags($q), 0, 300));
        if ($q === '' || !function_exists('sas_ebay_taxonomy_tree_id')) return array();
        $tree = sas_ebay_taxonomy_tree_id();
        if (is_wp_error($tree)) return array();
        $res = sas_ebay_taxonomy_get('category_tree/' . rawurlencode($tree) . '/get_category_suggestions', array('q' => $q));
        if (is_wp_error($res)) return array();
        $out = array();
        foreach (array_slice($res['categorySuggestions'] ?? array(), 0, 8) as $s) {
            $path = array();
            foreach (array_reverse($s['categoryTreeNodeAncestors'] ?? array()) as $a) $path[] = $a['categoryName'];
            $path[] = $s['category']['categoryName'];
            $out[(string) $s['category']['categoryId']] = implode(' > ', $path);
        }
        return $out;
    }

    /**
     * Pick a category. Returns array(id, path, confidence, reason) or WP_Error.
     * Candidates come from eBay suggestions for the title, the product type, and brand + type; Claude may ask for one
     * more search if none fit.
     */
    public static function pick_category(int $pid, array $result) {
        $p = wc_get_product($pid);
        if (!$p) return new WP_Error('sas_lq_product', 'Product not found.');
        $ident = is_array($result['identification'] ?? null) ? $result['identification'] : array();
        $type = (string) ($ident['product_type'] ?? '');
        $brand = (string) ($ident['brand'] ?? '');
        $cands = self::suggestions($p->get_name()) + self::suggestions($type) + self::suggestions(trim($brand . ' ' . $type));
        $desc = mb_substr(wp_strip_all_tags($p->get_short_description() . ' ' . $p->get_description()), 0, 900);
        $img = wp_get_attachment_url((int) $p->get_image_id());
        $ask = function (array $cands) use ($p, $type, $desc, $img) {
            $list = '';
            foreach ($cands as $id => $path) $list .= $id . ': ' . $path . "\n";
            $prompt = "Choose the best eBay UK category for this item, as an experienced eBay seller would.\n\n"
                . "Title: " . $p->get_name() . "\nItem type: " . $type . "\nDescription: " . $desc . "\n\n"
                . "Candidate categories (id: path):\n" . ($list ?: "(none)\n") . "\n"
                . "Pick the category a buyer would browse to find exactly this item. Reject candidates that only match a word "
                . "(for example a tyre rack is not poultry equipment; a hand dryer is not a space heater; welding wire is not a hand tool set). "
                . "If none of the candidates is right, set category_id to \"\" and give a better short eBay search phrase in search.\n"
                . "Return ONLY JSON: {\"category_id\":\"\",\"confidence\":\"high|medium|low\",\"reason\":\"one short sentence\",\"search\":\"\"}";
            return self::claude($prompt, $img ? array($img) : array(), 400);
        };
        $a = $ask($cands);
        if (is_wp_error($a)) return $a;
        if (empty($a['category_id']) && !empty($a['search'])) {
            $cands = self::suggestions((string) $a['search']) + $cands;
            $a = $ask($cands);
            if (is_wp_error($a)) return $a;
        }
        $id = preg_replace('/\D/', '', (string) ($a['category_id'] ?? ''));
        if ($id === '' || !isset($cands[$id])) {
            // Fall back to eBay's first suggestion, marked low confidence.
            $id = (string) array_key_first($cands);
            if ($id === '') return new WP_Error('sas_lq_nocat', 'No category found.');
            return array($id, $cands[$id], 'low', 'AI could not choose; eBay\'s first suggestion used.');
        }
        $conf = in_array($a['confidence'] ?? '', array('high', 'medium', 'low'), true) ? $a['confidence'] : 'medium';
        return array($id, $cands[$id], $conf, sanitize_text_field((string) ($a['reason'] ?? '')));
    }

    /* ---------------- Vehicle fitment ---------------- */
    private static function compat_properties(string $cat): array {
        $key = 'sas_compat_props_' . $cat;
        $c = get_transient($key);
        if (is_array($c)) return $c;
        $tree = sas_ebay_taxonomy_tree_id();
        if (is_wp_error($tree)) return array();
        $res = sas_ebay_taxonomy_get('category_tree/' . rawurlencode($tree) . '/get_compatibility_properties', array('category_id' => $cat));
        $names = array();
        if (!is_wp_error($res)) foreach ((array) ($res['compatibilityProperties'] ?? array()) as $cp) if (!empty($cp['name'])) $names[] = (string) $cp['name'];
        set_transient($key, $names, DAY_IN_SECONDS);
        return $names;
    }

    private static function compat_values(string $cat, string $prop, array $filter = array()): array {
        $tree = sas_ebay_taxonomy_tree_id();
        if (is_wp_error($tree)) return array();
        $args = array('category_id' => $cat, 'compatibility_property' => $prop);
        if ($filter) { $f = array(); foreach ($filter as $k => $v) $f[] = $k . ':' . $v; $args['filter'] = implode(',', $f); }
        $res = sas_ebay_taxonomy_get('category_tree/' . rawurlencode($tree) . '/get_compatibility_property_values', $args);
        $vals = array();
        if (!is_wp_error($res)) foreach ((array) ($res['compatibilityPropertyValues'] ?? array()) as $v) if (isset($v['value'])) $vals[] = (string) $v['value'];
        return $vals;
    }

    private static function match(string $want, array $vals): string {
        $w = mb_strtolower(trim($want));
        if ($w === '') return '';
        foreach ($vals as $v) if (mb_strtolower($v) === $w) return $v;
        foreach ($vals as $v) if (mb_strpos(mb_strtolower($v), $w) === 0) return $v;
        return '';
    }

    /** Returns a short log line, '' when not applicable, or WP_Error. */
    public static function apply_fitment(int $pid): string {
        $cat = (string) get_post_meta($pid, '_sas_ebay_category_id', true);
        if ($cat === '') return '';
        $props = self::compat_properties($cat);
        $make_prop = in_array('Car Make', $props, true) ? 'Car Make' : (in_array('Make', $props, true) ? 'Make' : '');
        if ($make_prop === '' || !in_array('Model', $props, true)) return '';
        $year_prop = in_array('Cars Year', $props, true) ? 'Cars Year' : (in_array('Year', $props, true) ? 'Year' : '');
        $type_prop = in_array('Cars Type', $props, true) ? 'Cars Type' : '';
        $p = wc_get_product($pid);
        if (!$p) return '';
        $item = absint(get_post_meta($pid, '_sas_intake_item_id', true));
        $notes = $item ? (string) get_post_field('post_content', $item) : '';
        $r = get_post_meta($pid, '_sas_ai_result', true);
        $prompt = "From the listing text below, extract the vehicle this part fits or was removed from. Use ONLY what the text states; "
            . "never guess. If no vehicle make is stated, return empty values.\n\n"
            . "Title: " . $p->get_name() . "\nDescription: " . mb_substr(wp_strip_all_tags($p->get_description()), 0, 1200) . "\nTeam notes: " . mb_substr($notes, 0, 600)
            . "\nSpecifications: " . wp_json_encode(is_array($r) ? ($r['specifications'] ?? array()) : array()) . "\n\n"
            . "Return ONLY JSON: {\"make\":\"\",\"model\":\"\",\"variant\":\"\",\"year_from\":0,\"year_to\":0}. model is the base model name (e.g. Defender, Discovery, Transit); "
            . "variant is any stated version or body length (e.g. 110, 90, TDCi). year_from/year_to are the years stated (the same year twice if only one is stated; 0 if none).";
        $a = self::claude($prompt, array(), 300);
        if (is_wp_error($a)) return $a;
        $make_want = (string) ($a['make'] ?? '');
        if ($make_want === '') { update_post_meta($pid, '_sas_fitment', 'none stated'); return ''; }
        $make = self::match($make_want, self::compat_values($cat, $make_prop));
        if ($make === '') return new WP_Error('sas_lq_make', 'Fitment: make "' . $make_want . '" not in eBay\'s list.');
        $model = self::match((string) ($a['model'] ?? ''), self::compat_values($cat, 'Model', array($make_prop => $make)));
        if ($model === '') return new WP_Error('sas_lq_model', 'Fitment: model "' . ($a['model'] ?? '') . '" not found for ' . $make . '.');
        $from = (int) ($a['year_from'] ?? 0); $to = (int) ($a['year_to'] ?? 0);
        if ($to < $from) $to = $from;
        if (!$year_prop || $from < 1900) { update_post_meta($pid, '_sas_fitment', 'needs a year'); return new WP_Error('sas_lq_year', 'Fitment: no year stated, so no vehicle list was sent (eBay UK needs the year).'); }
        $years = array();
        foreach (self::compat_values($cat, $year_prop, array($make_prop => $make, 'Model' => $model)) as $y) { $yi = (int) $y; if ($yi >= $from && $yi <= $to) $years[] = $y; }
        if (!$years) return new WP_Error('sas_lq_year', 'Fitment: eBay lists no ' . $make . ' ' . $model . ' for ' . $from . ($to > $from ? '–' . $to : '') . '.');
        // eBay UK shows fitment only for complete vehicles: expand each year through the remaining properties.
        $variant = trim((string) ($a['variant'] ?? ''));
        $levels = array_values(array_diff($props, array($make_prop, 'Model', $year_prop)));
        $rows = array();
        $expand = function (array $filter, array $left) use (&$expand, &$rows, $cat, $variant, $type_prop) {
            if (count($rows) >= 150) return;
            if (!$left) { $row = array(); foreach ($filter as $k => $v) $row[] = array('name' => $k, 'value' => $v); $rows[] = $row; return; }
            $prop = array_shift($left);
            $vals = self::compat_values($cat, $prop, $filter);
            if ($prop === $type_prop && $variant !== '') {
                $keep = array();
                foreach ($vals as $t) foreach (preg_split('/[\s,]+/', $variant) as $v) if ($v !== '' && stripos($t, $v) !== false) { $keep[] = $t; break; }
                if ($keep) $vals = $keep;
            }
            if (!$vals) { $expand($filter, $left); return; }
            foreach ($vals as $v) { $f = $filter; $f[$prop] = $v; $expand($f, $left); if (count($rows) >= 150) return; }
        };
        foreach ($years as $y) $expand(array($make_prop => $make, 'Model' => $model, $year_prop => $y), $levels);
        $types = array();
        foreach ($rows as $row) foreach ($row as $c) if ($c['name'] === $type_prop) $types[$c['value']] = 1;
        $body = array('compatibleProducts' => array_map(function ($props) { return array('compatibilityProperties' => $props); }, array_slice($rows, 0, 200)));
        $sku = $p->get_sku() ?: ('SAS-' . $pid);
        $token = SAS_Ebay_Connector::get_access_token();
        if (is_wp_error($token)) return $token;
        $res = wp_remote_request('https://api.ebay.com/sell/inventory/v1/inventory_item/' . rawurlencode($sku) . '/product_compatibility', array(
            'method' => 'PUT', 'timeout' => 40, 'body' => wp_json_encode($body),
            'headers' => array('Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Content-Language' => 'en-GB', 'Accept' => 'application/json'),
        ));
        if (is_wp_error($res)) return $res;
        $code = wp_remote_retrieve_response_code($res);
        if ($code >= 300) {
            $b = json_decode(wp_remote_retrieve_body($res), true);
            return new WP_Error('sas_lq_compat', 'Fitment not accepted by eBay: ' . ($b['errors'][0]['longMessage'] ?? $b['errors'][0]['message'] ?? 'HTTP ' . $code));
        }
        $offer = (string) get_post_meta($pid, '_sas_ebay_offer_id', true);
        if ($offer !== '' && get_post_meta($pid, '_sas_ebay_status', true) === 'published') {
            wp_remote_post('https://api.ebay.com/sell/inventory/v1/offer/' . rawurlencode($offer) . '/publish', array('timeout' => 40,
                'headers' => array('Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Content-Language' => 'en-GB', 'Accept' => 'application/json')));
        }
        $line = $make . ' ' . $model . ($types ? ' (' . implode(', ', array_keys($types)) . ')' : '') . ($from ? ' ' . $from . ($to > $from ? '–' . $to : '') : '') . ' – ' . count($rows) . ' row(s)';
        update_post_meta($pid, '_sas_fitment', $line);
        return 'Fitment ' . $line;
    }

    /** Re-run fitment for live intake listings (admin action). */
    public static function admin_refit(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_refit');
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_intake_item_id', 'compare' => 'EXISTS'), array('key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS'))));
        $n = 0;
        foreach ($ids as $pid) { wp_schedule_single_event(time() + 5 + $n * 6, 'sas_refit_one', array((int) $pid)); $n++; }
        wp_safe_redirect(admin_url('admin.php?page=sas-category-check&sas_refit=' . $n));
        exit;
    }

    /* ---------------- Review Queue hint ---------------- */
    public static function queue_notice(): void {
        if (($_GET['page'] ?? '') !== 'sas-ebay-review-queue' || !current_user_can('manage_woocommerce')) return;
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 200, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_ebay_category_confidence', 'value' => array('medium', 'low'), 'compare' => 'IN'))));
        $rows = array();
        foreach ($ids as $pid) {
            if (get_post_meta($pid, '_sas_ebay_status', true) === 'published') continue;
            $rows[] = '<li><a href="' . esc_url(get_edit_post_link($pid)) . '">#' . (int) $pid . ' ' . esc_html(get_the_title($pid)) . '</a>: '
                . esc_html((string) get_post_meta($pid, '_sas_ebay_category_name', true)) . ' <em>(' . esc_html((string) get_post_meta($pid, '_sas_ebay_category_confidence', true)) . ' confidence: '
                . esc_html((string) get_post_meta($pid, '_sas_ebay_category_reason', true)) . ')</em></li>';
        }
        if ($rows) echo '<div class="notice notice-warning"><p><strong>Check these categories before publishing</strong> (change them on WooCommerce → SAS Category Check):</p><ul style="margin-left:18px;list-style:disc">' . implode('', array_slice($rows, 0, 60)) . '</ul></div>';
    }
}
add_action('admin_notices', array('SAS_Listing_Quality', 'queue_notice'));
add_action('admin_post_sas_refit', array('SAS_Listing_Quality', 'admin_refit'));
add_action('sas_refit_one', function ($pid) {
    $fit = SAS_Listing_Quality::apply_fitment((int) $pid);
    update_post_meta((int) $pid, '_sas_fitment_result', is_wp_error($fit) ? $fit->get_error_message() : ($fit ?: 'not a vehicle part / none stated'));
});
