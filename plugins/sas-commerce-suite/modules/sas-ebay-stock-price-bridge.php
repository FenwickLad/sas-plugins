<?php
/**
 * Plugin Name: SAS eBay Stock & Price Bridge
 * Description: Bridges supplier stock/price monitoring to eBay with a review queue, safe repricing, and optional out-of-stock withdrawal. Auto actions are off by default.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Ebay_Stock_Price_Bridge' ) ) {
final class SAS_Ebay_Stock_Price_Bridge {
    const OPT = 'sas_ebay_sp_bridge_settings';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 47 );
        add_action( 'admin_post_sas_ebay_spb_save', array( __CLASS__, 'save_settings' ) );
        add_action( 'admin_post_sas_ebay_spb_action', array( __CLASS__, 'handle_action' ) );
        add_action( 'sas_stock_price_monitor_cron', array( __CLASS__, 'after_monitor_cron' ), 20 );
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            'SAS eBay Stock & Price Safety',
            'eBay Stock/Price Safety',
            'manage_woocommerce',
            'sas-ebay-stock-price-safety',
            array( __CLASS__, 'render' )
        );
    }

    private static function settings() {
        $defaults = array(
            'auto_withdraw_oos' => 0,
            'auto_reprice_live' => 0,
            'max_auto_price_increase_pct' => 12,
            'min_live_margin_pct' => 20,
            'require_dropship_approved' => 1,
            'require_supplier_active' => 1,
        );
        $saved = get_option( self::OPT, array() );
        return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
    }

    public static function save_settings() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
        check_admin_referer( 'sas_ebay_spb_save' );
        $s = array(
            'auto_withdraw_oos' => ! empty( $_POST['auto_withdraw_oos'] ) ? 1 : 0,
            'auto_reprice_live' => ! empty( $_POST['auto_reprice_live'] ) ? 1 : 0,
            'max_auto_price_increase_pct' => isset( $_POST['max_auto_price_increase_pct'] ) ? max( 0, min( 100, (float) $_POST['max_auto_price_increase_pct'] ) ) : 12,
            'min_live_margin_pct' => isset( $_POST['min_live_margin_pct'] ) ? max( 0, min( 90, (float) $_POST['min_live_margin_pct'] ) ) : 20,
            'require_dropship_approved' => ! empty( $_POST['require_dropship_approved'] ) ? 1 : 0,
            'require_supplier_active' => ! empty( $_POST['require_supplier_active'] ) ? 1 : 0,
        );
        update_option( self::OPT, $s, false );
        self::notice( 'success', 'eBay stock/price safety settings saved.' );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ebay-stock-price-safety' ) );
        exit;
    }

    private static function notice( $type, $message ) {
        update_option( 'sas_ebay_spb_notice', array( 'type' => $type, 'message' => $message, 'time' => time() ), false );
    }

    private static function flags( $product_id ) {
        $flags = get_post_meta( $product_id, '_sas_supplier_monitor_flags', true );
        return is_array( $flags ) ? $flags : array();
    }

    private static function ebay_status( $product_id ) {
        return (string) get_post_meta( $product_id, '_sas_ebay_status', true );
    }

    private static function is_live( $product_id ) {
        return self::ebay_status( $product_id ) === 'published' && (string) get_post_meta( $product_id, '_sas_ebay_offer_id', true ) !== '';
    }

    private static function supplier_ok( $product_id, $settings ) {
        $supplier_id = absint( get_post_meta( $product_id, '_sas_scout_supplier_id', true ) );
        if ( ! $supplier_id ) { return new WP_Error( 'sas_spb_supplier_missing', 'Product is not linked to a Supplier Manager record.' ); }
        if ( ! empty( $settings['require_supplier_active'] ) ) {
            $status = (string) get_post_meta( $supplier_id, '_sas_supplier_status', true );
            if ( $status !== 'active' ) { return new WP_Error( 'sas_spb_supplier_inactive', 'Supplier is not active.' ); }
        }
        if ( ! empty( $settings['require_dropship_approved'] ) ) {
            $allowed = (bool) get_post_meta( $supplier_id, '_sas_supplier_dropship_allowed', true );
            if ( ! $allowed ) { return new WP_Error( 'sas_spb_dropship_not_approved', 'Supplier dropshipping approval is not confirmed.' ); }
        }
        return true;
    }

    private static function current_ebay_price( $product_id ) {
        $price = get_post_meta( $product_id, '_sas_ebay_price', true );
        if ( is_numeric( $price ) && (float) $price > 0 ) { return (float) $price; }
        $product = wc_get_product( $product_id );
        return $product && is_numeric( $product->get_price() ) ? (float) $product->get_price() : 0;
    }

    private static function suggested_price( $product_id ) {
        $price = get_post_meta( $product_id, '_sas_supplier_suggested_price', true );
        return is_numeric( $price ) && (float) $price > 0 ? (float) $price : 0;
    }

    private static function projected_margin_pct( $product_id, $sell_price ) {
        $cost = get_post_meta( $product_id, '_sas_supplier_live_cost', true );
        if ( ! is_numeric( $cost ) ) { $cost = get_post_meta( $product_id, '_sas_scout_supplier_cost', true ); }
        $postage = get_post_meta( $product_id, '_sas_scout_supplier_postage', true );
        $cost = is_numeric( $cost ) ? (float) $cost : 0;
        $postage = is_numeric( $postage ) ? (float) $postage : 0;
        $monitor = get_option( 'sas_stock_price_monitor_settings', array() );
        $fee_pct = is_array( $monitor ) && isset( $monitor['fee_pct'] ) ? (float) $monitor['fee_pct'] : 15;
        if ( $sell_price <= 0 ) { return null; }
        $profit = $sell_price - $cost - $postage - ( $sell_price * $fee_pct / 100 );
        return ( $profit / $sell_price ) * 100;
    }

    private static function safety_check_reprice( $product_id, $automatic = false ) {
        $s = self::settings();
        $supplier = self::supplier_ok( $product_id, $s );
        if ( is_wp_error( $supplier ) ) { return $supplier; }
        $new = self::suggested_price( $product_id );
        if ( $new <= 0 ) { return new WP_Error( 'sas_spb_no_price', 'No valid protected suggested price exists.' ); }
        $margin = self::projected_margin_pct( $product_id, $new );
        if ( $margin !== null && $margin < (float) $s['min_live_margin_pct'] ) {
            return new WP_Error( 'sas_spb_margin_low', 'Suggested price would not meet the minimum live margin rule.' );
        }
        if ( $automatic ) {
            $old = self::current_ebay_price( $product_id );
            if ( $old > 0 && $new > $old ) {
                $increase = ( ( $new - $old ) / $old ) * 100;
                if ( $increase > (float) $s['max_auto_price_increase_pct'] ) {
                    return new WP_Error( 'sas_spb_increase_too_large', 'Price increase exceeds the automatic-change limit.' );
                }
            }
        }
        return true;
    }

    private static function reprice( $product_id, $automatic = false ) {
        if ( ! class_exists( 'SAS_Ebay_Connector' ) ) { return new WP_Error( 'sas_spb_connector_missing', 'SAS eBay Connector unavailable.' ); }
        if ( ! self::is_live( $product_id ) ) { return new WP_Error( 'sas_spb_not_live', 'This product is not currently marked as a live SAS eBay offer.' ); }
        $safe = self::safety_check_reprice( $product_id, $automatic );
        if ( is_wp_error( $safe ) ) { return $safe; }
        $new = self::suggested_price( $product_id );
        $old = self::current_ebay_price( $product_id );
        update_post_meta( $product_id, '_sas_ebay_price', number_format( $new, 2, '.', '' ) );
        $res = SAS_Ebay_Connector::create_or_update_draft( $product_id );
        if ( is_wp_error( $res ) ) {
            update_post_meta( $product_id, '_sas_ebay_price', number_format( $old, 2, '.', '' ) );
            return $res;
        }
        update_post_meta( $product_id, '_sas_ebay_status', 'published' );
        update_post_meta( $product_id, '_sas_ebay_supplier_repriced_at', current_time( 'mysql' ) );
        update_post_meta( $product_id, '_sas_ebay_supplier_previous_price', $old );
        update_post_meta( $product_id, '_sas_ebay_supplier_applied_price', $new );
        return true;
    }

    private static function withdraw_oos( $product_id, $automatic = false ) {
        if ( ! class_exists( 'SAS_Ebay_Connector' ) ) { return new WP_Error( 'sas_spb_connector_missing', 'SAS eBay Connector unavailable.' ); }
        if ( ! self::is_live( $product_id ) ) { return new WP_Error( 'sas_spb_not_live', 'This product is not currently marked as a live SAS eBay offer.' ); }
        $stock = get_post_meta( $product_id, '_sas_supplier_live_stock', true );
        if ( ! is_numeric( $stock ) || (float) $stock > 0 ) { return new WP_Error( 'sas_spb_not_oos', 'Supplier stock is not confirmed at zero.' ); }
        $res = SAS_Ebay_Connector::withdraw_offer( $product_id );
        if ( is_wp_error( $res ) ) { return $res; }
        update_post_meta( $product_id, '_sas_ebay_supplier_oos_withdrawn_at', current_time( 'mysql' ) );
        update_post_meta( $product_id, '_sas_ebay_supplier_oos_auto', $automatic ? 1 : 0 );
        return true;
    }

    public static function after_monitor_cron() {
        $s = self::settings();
        if ( empty( $s['auto_withdraw_oos'] ) && empty( $s['auto_reprice_live'] ) ) { return; }
        foreach ( self::queue_products() as $product_id ) {
            if ( ! self::is_live( $product_id ) ) { continue; }
            $flags = self::flags( $product_id );
            if ( ! empty( $s['auto_withdraw_oos'] ) && in_array( 'out_of_stock', $flags, true ) ) {
                $r = self::withdraw_oos( $product_id, true );
                self::log_auto_result( $product_id, 'withdraw_oos', $r );
                continue;
            }
            if ( ! empty( $s['auto_reprice_live'] ) && in_array( 'price_review', $flags, true ) ) {
                $r = self::reprice( $product_id, true );
                self::log_auto_result( $product_id, 'reprice', $r );
            }
        }
    }

    private static function log_auto_result( $product_id, $action, $result ) {
        update_post_meta( $product_id, '_sas_ebay_supplier_last_auto_action', array(
            'time' => current_time( 'mysql' ),
            'action' => $action,
            'ok' => ! is_wp_error( $result ),
            'message' => is_wp_error( $result ) ? $result->get_error_message() : 'OK',
        ) );
    }

    private static function queue_products() {
        $posts = get_posts( array(
            'post_type' => 'product',
            'post_status' => array( 'publish','draft','private','pending' ),
            'posts_per_page' => 300,
            'meta_query' => array( array( 'key' => '_sas_supplier_monitor_flags', 'compare' => 'EXISTS' ) ),
            'fields' => 'ids',
        ) );
        $out = array();
        foreach ( $posts as $id ) {
            $flags = self::flags( $id );
            if ( $flags && (string) get_post_meta( $id, '_sas_ebay_offer_id', true ) !== '' ) { $out[] = (int) $id; }
        }
        return $out;
    }

    public static function handle_action() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
        $product_id = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
        $do = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : '';
        check_admin_referer( 'sas_ebay_spb_' . $product_id . '_' . $do );
        if ( ! $product_id || get_post_type( $product_id ) !== 'product' ) { wp_die( 'Invalid product.' ); }

        if ( $do === 'reprice' ) { $r = self::reprice( $product_id, false ); }
        elseif ( $do === 'withdraw_oos' ) { $r = self::withdraw_oos( $product_id, false ); }
        elseif ( $do === 'update_draft' ) {
            $r = class_exists( 'SAS_Ebay_Connector' ) ? SAS_Ebay_Connector::create_or_update_draft( $product_id ) : new WP_Error( 'sas_spb_connector_missing', 'SAS eBay Connector unavailable.' );
        } elseif ( $do === 'ignore' ) {
            update_post_meta( $product_id, '_sas_ebay_supplier_ignored_flags', self::flags( $product_id ) );
            update_post_meta( $product_id, '_sas_ebay_supplier_ignored_at', current_time( 'mysql' ) );
            $r = true;
        } else { $r = new WP_Error( 'sas_spb_bad_action', 'Unknown action.' ); }

        self::notice( is_wp_error( $r ) ? 'error' : 'success', is_wp_error( $r ) ? $r->get_error_message() : 'eBay safety action completed.' );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ebay-stock-price-safety#product-' . $product_id ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        $s = self::settings();
        $notice = get_option( 'sas_ebay_spb_notice', array() );
        $queue = self::queue_products();
        $live_flagged = 0;
        foreach ( $queue as $pid ) { if ( self::is_live( $pid ) ) { $live_flagged++; } }
        ?>
        <div class="wrap"><h1>SAS eBay Stock & Price Safety</h1>
        <p>Connects supplier feed alerts to eBay. Manual review is the default. Optional automatic actions only operate on products managed by the SAS eBay Connector.</p>
        <?php if ( is_array($notice) && !empty($notice['message']) && time()-(int)($notice['time']??0)<180 ) : ?><div class="notice <?php echo ($notice['type']??'')==='error'?'notice-error':'notice-success'; ?>"><p><?php echo esc_html($notice['message']); ?></p></div><?php update_option('sas_ebay_spb_notice',array(),false); endif; ?>
        <style>.sas-spb-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin:18px 0}.sas-spb-kpi,.sas-spb-card{background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:16px}.sas-spb-kpi strong{display:block;font-size:26px;color:#071747}.sas-spb-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.sas-spb-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}.sas-spb-flag{display:inline-block;padding:4px 7px;border-radius:999px;background:#fff4d6;color:#6b4f00;font-size:11px;font-weight:700;margin-right:4px}.sas-spb-danger{border-left:4px solid #b42318}.sas-spb-safe{border-left:4px solid #137333}@media(max-width:800px){.sas-spb-grid{grid-template-columns:1fr 1fr}}@media(max-width:520px){.sas-spb-grid{grid-template-columns:1fr}}</style>
        <div class="sas-spb-kpis"><div class="sas-spb-kpi"><strong><?php echo esc_html(count($queue)); ?></strong>eBay-linked alerts</div><div class="sas-spb-kpi"><strong><?php echo esc_html($live_flagged); ?></strong>Live listings flagged</div><div class="sas-spb-kpi"><strong><?php echo !empty($s['auto_withdraw_oos'])?'ON':'OFF'; ?></strong>Auto OOS withdrawal</div><div class="sas-spb-kpi"><strong><?php echo !empty($s['auto_reprice_live'])?'ON':'OFF'; ?></strong>Auto live repricing</div></div>

        <div class="sas-spb-card"><h2>Safety Rules</h2><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('sas_ebay_spb_save'); ?><input type="hidden" name="action" value="sas_ebay_spb_save"><div class="sas-spb-grid"><div><label>Minimum live margin %</label><input type="number" step="0.1" name="min_live_margin_pct" value="<?php echo esc_attr($s['min_live_margin_pct']); ?>"></div><div><label>Maximum automatic price increase %</label><input type="number" step="0.1" name="max_auto_price_increase_pct" value="<?php echo esc_attr($s['max_auto_price_increase_pct']); ?>"></div></div><p><label><input type="checkbox" name="require_supplier_active" value="1" <?php checked(!empty($s['require_supplier_active'])); ?>> Require active Supplier Manager record</label> &nbsp; <label><input type="checkbox" name="require_dropship_approved" value="1" <?php checked(!empty($s['require_dropship_approved'])); ?>> Require dropship approval before live repricing</label></p><p><label><input type="checkbox" name="auto_withdraw_oos" value="1" <?php checked(!empty($s['auto_withdraw_oos'])); ?>> Automatically withdraw a live SAS eBay offer when supplier stock is confirmed zero</label><br><label><input type="checkbox" name="auto_reprice_live" value="1" <?php checked(!empty($s['auto_reprice_live'])); ?>> Automatically apply protected supplier-price changes to live SAS eBay offers within the safety limits</label></p><?php submit_button('Save eBay Safety Rules'); ?></form></div>

        <h2>eBay Stock / Price Review Queue</h2>
        <?php if(!$queue): ?><div class="notice notice-info"><p>No eBay-linked products currently need stock or price review.</p></div><?php endif; ?>
        <?php foreach($queue as $pid): $product=wc_get_product($pid); if(!$product) continue; $flags=self::flags($pid); $live=self::is_live($pid); $stock=get_post_meta($pid,'_sas_supplier_live_stock',true); $cost=get_post_meta($pid,'_sas_supplier_live_cost',true); $suggested=self::suggested_price($pid); $current=self::current_ebay_price($pid); $margin=$suggested>0?self::projected_margin_pct($pid,$suggested):null; ?>
        <div class="sas-spb-card <?php echo in_array('out_of_stock',$flags,true)?'sas-spb-danger':'sas-spb-safe'; ?>" id="product-<?php echo esc_attr($pid); ?>"><h2><?php echo esc_html($product->get_name()); ?></h2><p><strong>eBay status:</strong> <?php echo esc_html(self::ebay_status($pid)?:'unknown'); ?> · <strong>Offer:</strong> <code><?php echo esc_html(get_post_meta($pid,'_sas_ebay_offer_id',true)); ?></code></p><p><?php foreach($flags as $flag): ?><span class="sas-spb-flag"><?php echo esc_html(str_replace('_',' ',$flag)); ?></span><?php endforeach; ?></p><p><strong>Supplier stock:</strong> <?php echo esc_html($stock===''?'—':$stock); ?> · <strong>Supplier cost:</strong> <?php echo esc_html(is_numeric($cost)?'£'.number_format((float)$cost,2):'—'); ?><br><strong>Current eBay price:</strong> <?php echo esc_html($current>0?'£'.number_format($current,2):'—'); ?> · <strong>Protected suggested price:</strong> <?php echo esc_html($suggested>0?'£'.number_format($suggested,2):'—'); ?><?php if($margin!==null): ?> · <strong>Projected margin:</strong> <?php echo esc_html(number_format($margin,1).'%'); ?><?php endif; ?></p><div class="sas-spb-actions"><?php if($live&&in_array('price_review',$flags,true)&&$suggested>0): ?><a class="button button-primary" onclick="return confirm('Apply the protected suggested price to this live eBay offer?')" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_spb_action&product_id='.$pid.'&do=reprice'),'sas_ebay_spb_'.$pid.'_reprice')); ?>">Apply eBay Reprice</a><?php endif; ?><?php if($live&&in_array('out_of_stock',$flags,true)): ?><a class="button" onclick="return confirm('Withdraw this live eBay offer because supplier stock is zero?')" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_spb_action&product_id='.$pid.'&do=withdraw_oos'),'sas_ebay_spb_'.$pid.'_withdraw_oos')); ?>">Withdraw Out-of-Stock Offer</a><?php endif; ?><?php if(!$live): ?><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_spb_action&product_id='.$pid.'&do=update_draft'),'sas_ebay_spb_'.$pid.'_update_draft')); ?>">Update eBay Draft</a><?php endif; ?><a class="button" href="<?php echo esc_url(get_edit_post_link($pid,'raw')); ?>">Review Product</a><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ebay_spb_action&product_id='.$pid.'&do=ignore'),'sas_ebay_spb_'.$pid.'_ignore')); ?>">Acknowledge</a></div></div>
        <?php endforeach; ?></div>
        <?php
    }
}
SAS_Ebay_Stock_Price_Bridge::init();
}
