<?php
/**
 * SAS Category Check (WooCommerce → SAS Category Check).
 * Lists every active eBay listing with its current category and eBay's own
 * category suggestions for the title, so wrong categories stand out.
 * Read-only: it changes nothing on eBay.
 */
if (!defined('ABSPATH')) exit;

final class SAS_Ebay_Category_Check {
    const OPT = 'sas_ebay_category_check';

    public static function init() {
        add_action('admin_menu', function () {
            add_submenu_page('woocommerce', 'SAS Category Check', 'SAS Category Check', 'manage_woocommerce', 'sas-category-check', array(__CLASS__, 'page'));
        }, 61);
        add_action('admin_post_sas_category_check_run', array(__CLASS__, 'run'));
    }

    private static function trading($call, $inner) {
        $token = SAS_Ebay_Connector::get_access_token();
        if (is_wp_error($token)) return $token;
        $xml = '<?xml version="1.0" encoding="utf-8"?><' . $call . 'Request xmlns="urn:ebay:apis:eBLBaseComponents">' . $inner . '</' . $call . 'Request>';
        $r = wp_remote_post('https://api.ebay.com/ws/api.dll', array('timeout' => 40, 'headers' => array(
            'X-EBAY-API-SITEID' => '3', 'X-EBAY-API-COMPATIBILITY-LEVEL' => '1349', 'X-EBAY-API-CALL-NAME' => $call,
            'X-EBAY-API-IAF-TOKEN' => $token, 'Content-Type' => 'text/xml'), 'body' => $xml));
        if (is_wp_error($r)) return $r;
        $sx = @simplexml_load_string(wp_remote_retrieve_body($r));
        if (!$sx) return new WP_Error('sas_trading', $call . ': unreadable reply (HTTP ' . wp_remote_retrieve_response_code($r) . ')');
        if ((string) $sx->Ack === 'Failure') return new WP_Error('sas_trading', $call . ': ' . (string) $sx->Errors->LongMessage);
        return $sx;
    }

    private static function active_items() {
        $items = array();
        for ($page = 1; $page <= 5; $page++) {
            $sx = self::trading('GetMyeBaySelling', '<ActiveList><Include>true</Include><Pagination><EntriesPerPage>200</EntriesPerPage><PageNumber>' . $page . '</PageNumber></Pagination></ActiveList><DetailLevel>ReturnAll</DetailLevel>');
            if (is_wp_error($sx)) return $sx;
            if (!isset($sx->ActiveList->ItemArray->Item)) break;
            foreach ($sx->ActiveList->ItemArray->Item as $it) $items[(string) $it->ItemID] = (string) $it->Title;
            $pages = (int) $sx->ActiveList->PaginationResult->TotalNumberOfPages;
            if ($page >= $pages) break;
        }
        return $items;
    }

    private static function product_for_listing($item_id) {
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids',
            'meta_query' => array(array('key' => '_sas_ebay_listing_id', 'value' => $item_id))));
        return $ids ? (int) $ids[0] : 0;
    }

    public static function run() {
        if (!current_user_can('manage_woocommerce')) wp_die('Not allowed.');
        check_admin_referer('sas_category_check_run');
        @set_time_limit(600);
        $items = self::active_items();
        if (is_wp_error($items)) { update_option(self::OPT, array('time' => current_time('mysql'), 'error' => $items->get_error_message(), 'rows' => array()), false); wp_safe_redirect(admin_url('admin.php?page=sas-category-check')); exit; }
        $tree = sas_ebay_taxonomy_tree_id();
        $rows = array();
        foreach ($items as $id => $title) {
            $row = array('item' => $id, 'title' => $title, 'product' => self::product_for_listing($id), 'cat_id' => '', 'cat' => '', 'sugs' => array(), 'verdict' => '');
            $sx = self::trading('GetItem', '<ItemID>' . esc_html($id) . '</ItemID><DetailLevel>ItemReturnAttributes</DetailLevel><IncludeItemSpecifics>false</IncludeItemSpecifics>');
            if (!is_wp_error($sx)) { $row['cat_id'] = (string) $sx->Item->PrimaryCategory->CategoryID; $row['cat'] = (string) $sx->Item->PrimaryCategory->CategoryName; }
            else $row['cat'] = 'Error: ' . $sx->get_error_message();
            if (!is_wp_error($tree)) {
                $res = sas_ebay_taxonomy_get('category_tree/' . rawurlencode($tree) . '/get_category_suggestions', array('q' => mb_substr($title, 0, 300)));
                if (!is_wp_error($res)) foreach (array_slice($res['categorySuggestions'] ?? array(), 0, 5) as $s) {
                    $path = array();
                    foreach (array_reverse($s['categoryTreeNodeAncestors'] ?? array()) as $a) $path[] = $a['categoryName'];
                    $path[] = $s['category']['categoryName'];
                    $row['sugs'][] = array('id' => (string) $s['category']['categoryId'], 'path' => implode(' > ', $path));
                }
            }
            $pos = array_search($row['cat_id'], array_column($row['sugs'], 'id'), true);
            $row['verdict'] = $row['cat_id'] === '' ? 'Unknown' : ($pos === 0 ? 'Matches eBay\'s top suggestion' : ($pos !== false ? 'eBay suggestion #' . ($pos + 1) : 'Not in eBay\'s suggestions – check'));
            $rows[] = $row;
        }
        update_option(self::OPT, array('time' => current_time('mysql'), 'rows' => $rows), false);
        wp_safe_redirect(admin_url('admin.php?page=sas-category-check'));
        exit;
    }

    public static function page() {
        if (!current_user_can('manage_woocommerce')) return;
        $d = get_option(self::OPT, array());
        echo '<div class="wrap"><h1>SAS Category Check</h1><p>Compares each live eBay listing\'s category with eBay\'s own suggestions for its title. Read-only.</p><p><a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_category_check_run'), 'sas_category_check_run')) . '">Run check now</a> ';
        if (!empty($d['time'])) echo 'Last run: ' . esc_html($d['time']);
        echo '</p>';
        if (!empty($d['error'])) echo '<div class="notice notice-error"><p>' . esc_html($d['error']) . '</p></div>';
        if (!empty($d['rows'])) {
            echo '<table class="widefat striped" id="sas-cat-table"><thead><tr><th>Item</th><th>Title</th><th>Current category</th><th>Verdict</th><th>eBay suggestions</th></tr></thead><tbody>';
            foreach ($d['rows'] as $r) {
                $s = '';
                foreach ($r['sugs'] as $i => $g) $s .= ($i + 1) . '. ' . esc_html($g['path']) . ' [' . esc_html($g['id']) . ']<br>';
                echo '<tr data-item="' . esc_attr($r['item']) . '" data-cat="' . esc_attr($r['cat_id']) . '" data-product="' . (int) $r['product'] . '"><td>' . esc_html($r['item']) . ($r['product'] ? '<br>#' . (int) $r['product'] : '') . '</td><td>' . esc_html($r['title']) . '</td><td>' . esc_html(str_replace(':', ' > ', $r['cat'])) . ' [' . esc_html($r['cat_id']) . ']</td><td>' . esc_html($r['verdict']) . '</td><td style="font-size:12px">' . $s . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
}
SAS_Ebay_Category_Check::init();
