<?php
/**
 * Plugin Name: SAS eBay Fulfilment Queue
 * Description: Imports eBay orders into a supplier fulfilment queue and supports controlled supplier ordering and tracking updates.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class SAS_Ebay_Fulfilment_Queue {
    const POST_TYPE = 'sas_fulfil_order';

    public static function init() {
        add_action( 'init', array( __CLASS__, 'register_post_type' ) );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_post_sas_fulfil_sync', array( __CLASS__, 'handle_sync' ) );
        add_action( 'admin_post_sas_fulfil_save', array( __CLASS__, 'handle_save' ) );
        add_action( 'admin_post_sas_fulfil_action', array( __CLASS__, 'handle_action' ) );
        add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
        add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
        add_action( 'sas_ebay_fulfil_sync_cron', array( __CLASS__, 'cron_sync' ) );
    }

    public static function register_post_type() {
        register_post_type( self::POST_TYPE, array(
            'labels' => array( 'name' => 'SAS Fulfilment Orders', 'singular_name' => 'SAS Fulfilment Order' ),
            'public' => false,
            'show_ui' => false,
            'supports' => array( 'title', 'custom-fields' ),
        ) );
    }

    public static function menu() {
        add_submenu_page( 'woocommerce', 'SAS eBay Fulfilment Queue', 'eBay Fulfilment Queue', 'manage_woocommerce', 'sas-ebay-fulfilment', array( __CLASS__, 'render' ) );
    }

    public static function cron_schedules( $schedules ) {
        if ( ! isset( $schedules['sas_15_minutes'] ) ) {
            $schedules['sas_15_minutes'] = array( 'interval' => 900, 'display' => 'Every 15 minutes' );
        }
        return $schedules;
    }

    public static function ensure_schedule() {
        if ( ! wp_next_scheduled( 'sas_ebay_fulfil_sync_cron' ) ) {
            wp_schedule_event( time() + 300, 'sas_15_minutes', 'sas_ebay_fulfil_sync_cron' );
        }
    }

    private static function token() {
        $token = (string) get_option( 'sas_ebay_access_token', '' );
        $created = (int) get_option( 'sas_ebay_access_token_created_at', 0 );
        $expires = (int) get_option( 'sas_ebay_access_token_expires_in', 0 );
        if ( $token && $created && $expires && time() < ( $created + $expires - 300 ) ) return $token;

        $client = (string) get_option( 'sas_ebay_client_id', '' );
        $secret = (string) get_option( 'sas_ebay_client_secret', '' );
        $refresh = (string) get_option( 'sas_ebay_refresh_token', '' );
        if ( ! $client || ! $secret || ! $refresh ) return new WP_Error( 'sas_fulfil_no_oauth', 'Missing eBay OAuth credentials.' );

        $r = wp_remote_post( 'https://api.ebay.com/identity/v1/oauth2/token', array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $client . ':' . $secret ),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ),
            'body' => http_build_query( array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh ) ),
        ) );
        if ( is_wp_error( $r ) ) return $r;
        $code = wp_remote_retrieve_response_code( $r );
        $body = json_decode( wp_remote_retrieve_body( $r ), true );
        if ( $code < 200 || $code >= 300 || empty( $body['access_token'] ) ) {
            return new WP_Error( 'sas_fulfil_refresh_failed', $body['error_description'] ?? ( 'eBay token refresh HTTP ' . $code ) );
        }
        update_option( 'sas_ebay_access_token', $body['access_token'], false );
        update_option( 'sas_ebay_access_token_created_at', time(), false );
        update_option( 'sas_ebay_access_token_expires_in', (int) ( $body['expires_in'] ?? 7200 ), false );
        return $body['access_token'];
    }

    private static function api( $method, $path, $body = null ) {
        $token = self::token();
        if ( is_wp_error( $token ) ) return $token;
        $args = array(
            'method' => $method,
            'timeout' => 60,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-EBAY-C-MARKETPLACE-ID' => 'EBAY_GB',
            ),
        );
        if ( $body !== null ) $args['body'] = wp_json_encode( $body );
        $r = wp_remote_request( 'https://api.ebay.com' . $path, $args );
        if ( is_wp_error( $r ) ) return $r;
        $code = wp_remote_retrieve_response_code( $r );
        $raw = wp_remote_retrieve_body( $r );
        $data = $raw !== '' ? json_decode( $raw, true ) : array();
        if ( $code < 200 || $code >= 300 ) {
            $msg = $data['errors'][0]['longMessage'] ?? $data['errors'][0]['message'] ?? ( 'eBay API HTTP ' . $code );
            return new WP_Error( 'sas_fulfil_ebay_api', $msg );
        }
        return is_array( $data ) ? $data : array();
    }

    private static function find_order_post( $order_id ) {
        $q = new WP_Query( array(
            'post_type' => self::POST_TYPE,
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => array( array( 'key' => '_sas_ebay_order_id', 'value' => $order_id ) ),
        ) );
        return ! empty( $q->posts[0] ) ? (int) $q->posts[0] : 0;
    }

    private static function supplier_context( $line ) {
        $sku = (string) ( $line['sku'] ?? '' );
        $product_id = $sku && function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( $sku ) : 0;
        return array(
            'sku' => $sku,
            'product_id' => $product_id,
            'candidate_id' => $product_id ? absint( get_post_meta( $product_id, '_sas_scout_candidate_id', true ) ) : 0,
            'supplier_name' => $product_id ? (string) get_post_meta( $product_id, '_sas_scout_supplier_name', true ) : '',
            'supplier_url' => $product_id ? (string) get_post_meta( $product_id, '_sas_scout_supplier_url', true ) : '',
            'supplier_cost' => $product_id ? (string) get_post_meta( $product_id, '_sas_scout_supplier_cost', true ) : '',
            'supplier_postage' => $product_id ? (string) get_post_meta( $product_id, '_sas_scout_supplier_postage', true ) : '',
            'supplier_terms' => $product_id ? (string) get_post_meta( $product_id, '_sas_scout_supplier_terms', true ) : '',
        );
    }

    private static function save_order( $order ) {
        $order_id = sanitize_text_field( $order['orderId'] ?? '' );
        if ( $order_id === '' ) return 0;
        $post_id = self::find_order_post( $order_id );
        if ( ! $post_id ) {
            $post_id = wp_insert_post( array(
                'post_type' => self::POST_TYPE,
                'post_status' => 'publish',
                'post_title' => 'eBay Order ' . $order_id,
            ), true );
            if ( is_wp_error( $post_id ) ) return 0;
            update_post_meta( $post_id, '_sas_fulfil_status', 'new' );
        }

        $lines = array();
        foreach ( (array) ( $order['lineItems'] ?? array() ) as $line ) {
            $ctx = self::supplier_context( $line );
            $ctx['lineItemId'] = sanitize_text_field( $line['lineItemId'] ?? '' );
            $ctx['title'] = sanitize_text_field( $line['title'] ?? '' );
            $ctx['quantity'] = absint( $line['quantity'] ?? 1 );
            $ctx['lineItemCost'] = $line['lineItemCost']['value'] ?? '';
            $lines[] = $ctx;
        }

        update_post_meta( $post_id, '_sas_ebay_order_id', $order_id );
        update_post_meta( $post_id, '_sas_ebay_order_created', sanitize_text_field( $order['creationDate'] ?? '' ) );
        update_post_meta( $post_id, '_sas_ebay_order_status', sanitize_text_field( $order['orderFulfillmentStatus'] ?? '' ) );
        update_post_meta( $post_id, '_sas_ebay_payment_status', sanitize_text_field( $order['orderPaymentStatus'] ?? '' ) );
        update_post_meta( $post_id, '_sas_ebay_line_items', $lines );
        update_post_meta( $post_id, '_sas_ebay_ship_to', $order['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] ?? array() );
        update_post_meta( $post_id, '_sas_ebay_pricing_summary', $order['pricingSummary'] ?? array() );
        update_post_meta( $post_id, '_sas_ebay_raw_order', $order );
        update_post_meta( $post_id, '_sas_fulfil_last_synced', current_time( 'mysql' ) );
        return $post_id;
    }

    public static function sync_orders() {
        $from = gmdate( 'Y-m-d\TH:i:s.000\Z', time() - 30 * DAY_IN_SECONDS );
        $filter = rawurlencode( 'creationdate:[' . $from . '..]' );
        $data = self::api( 'GET', '/sell/fulfillment/v1/order?limit=100&filter=' . $filter );
        if ( is_wp_error( $data ) ) return $data;
        $count = 0;
        foreach ( (array) ( $data['orders'] ?? array() ) as $order ) if ( self::save_order( $order ) ) $count++;
        update_option( 'sas_fulfil_last_sync', array( 'time' => current_time( 'mysql' ), 'count' => $count ), false );
        return array( 'ok' => true, 'count' => $count );
    }

    public static function cron_sync() {
        $r = self::sync_orders();
        if ( is_wp_error( $r ) ) update_option( 'sas_fulfil_last_error', array( 'time' => current_time( 'mysql' ), 'message' => $r->get_error_message() ), false );
        else delete_option( 'sas_fulfil_last_error' );
    }

    public static function handle_sync() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_fulfil_sync' );
        $r = self::sync_orders();
        update_option( 'sas_fulfil_notice', is_wp_error( $r ) ? array( 'type' => 'error', 'message' => $r->get_error_message(), 'time' => time() ) : array( 'type' => 'success', 'message' => 'eBay orders synced: ' . $r['count'], 'time' => time() ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ebay-fulfilment' ) );
        exit;
    }

    public static function handle_save() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        $id = absint( $_POST['fulfil_id'] ?? 0 );
        check_admin_referer( 'sas_fulfil_save_' . $id );
        if ( ! $id || get_post_type( $id ) !== self::POST_TYPE ) wp_die( 'Invalid order.' );
        $map = array( 'supplier_order_ref' => 'text', 'tracking_number' => 'text', 'carrier' => 'text', 'fulfil_notes' => 'textarea' );
        foreach ( $map as $key => $type ) {
            if ( ! isset( $_POST[$key] ) ) continue;
            $raw = wp_unslash( $_POST[$key] );
            $value = $type === 'textarea' ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );
            update_post_meta( $id, '_sas_' . $key, $value );
        }
        update_option( 'sas_fulfil_notice', array( 'type' => 'success', 'message' => 'Fulfilment details saved.', 'time' => time() ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ebay-fulfilment#order-' . $id ) );
        exit;
    }

    private static function mark( $id, $status ) {
        update_post_meta( $id, '_sas_fulfil_status', $status );
        update_post_meta( $id, '_sas_fulfil_status_changed_at', current_time( 'mysql' ) );
    }

    private static function push_tracking( $id ) {
        $order_id = (string) get_post_meta( $id, '_sas_ebay_order_id', true );
        $tracking = trim( (string) get_post_meta( $id, '_sas_tracking_number', true ) );
        $carrier = trim( (string) get_post_meta( $id, '_sas_carrier', true ) );
        $lines = get_post_meta( $id, '_sas_ebay_line_items', true );
        if ( ! $order_id || ! $tracking || ! $carrier ) return new WP_Error( 'sas_fulfil_tracking_missing', 'Carrier and tracking number are required.' );

        $line_items = array();
        foreach ( (array) $lines as $line ) {
            if ( empty( $line['lineItemId'] ) ) continue;
            $line_items[] = array( 'lineItemId' => $line['lineItemId'], 'quantity' => max( 1, (int) ( $line['quantity'] ?? 1 ) ) );
        }
        $body = array( 'shippingCarrierCode' => $carrier, 'trackingNumber' => $tracking, 'lineItems' => $line_items );
        $r = self::api( 'POST', '/sell/fulfillment/v1/order/' . rawurlencode( $order_id ) . '/shipping_fulfillment', $body );
        if ( is_wp_error( $r ) ) return $r;
        self::mark( $id, 'dispatched' );
        update_post_meta( $id, '_sas_tracking_pushed_at', current_time( 'mysql' ) );
        return true;
    }

    public static function handle_action() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        $id = absint( $_GET['fulfil_id'] ?? 0 );
        $action = sanitize_key( $_GET['do'] ?? '' );
        check_admin_referer( 'sas_fulfil_action_' . $id . '_' . $action );
        if ( ! $id || get_post_type( $id ) !== self::POST_TYPE ) wp_die( 'Invalid order.' );

        $type = 'success';
        $message = 'Updated.';
        if ( $action === 'approve' ) { self::mark( $id, 'purchase_approved' ); $message = 'Supplier purchase approved.'; }
        elseif ( $action === 'ordered' ) { self::mark( $id, 'supplier_ordered' ); $message = 'Marked as ordered from supplier.'; }
        elseif ( $action === 'hold' ) { self::mark( $id, 'on_hold' ); $message = 'Order placed on hold.'; }
        elseif ( $action === 'tracking' ) {
            $r = self::push_tracking( $id );
            if ( is_wp_error( $r ) ) { $type = 'error'; $message = $r->get_error_message(); }
            else $message = 'Tracking pushed to eBay.';
        }
        elseif ( $action === 'complete' ) { self::mark( $id, 'complete' ); $message = 'Fulfilment marked complete.'; }

        update_option( 'sas_fulfil_notice', array( 'type' => $type, 'message' => $message, 'time' => time() ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ebay-fulfilment#order-' . $id ) );
        exit;
    }

    private static function orders() {
        $q = new WP_Query( array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 100, 'orderby' => 'date', 'order' => 'DESC' ) );
        return $q->posts;
    }

    private static function total_text( $summary ) {
        $v = $summary['total']['value'] ?? '';
        $c = $summary['total']['currency'] ?? 'GBP';
        if ( ! is_numeric( $v ) ) return '—';
        return ( $c === 'GBP' ? '£' : $c . ' ' ) . number_format( (float) $v, 2 );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $orders = self::orders();
        $notice = get_option( 'sas_fulfil_notice', array() );
        $last = get_option( 'sas_fulfil_last_sync', array() );
        ?>
        <div class="wrap"><h1>SAS eBay Fulfilment Queue</h1><p>eBay orders are imported into a controlled supplier-order queue. Supplier purchases remain approval-based; tracking can be pushed back to eBay after dispatch.</p>
        <?php if ( is_array($notice) && !empty($notice['message']) && time()-(int)($notice['time']??0)<180 ) : ?><div class="notice <?php echo ($notice['type']??'')==='error'?'notice-error':'notice-success'; ?>"><p><?php echo esc_html($notice['message']); ?></p></div><?php update_option('sas_fulfil_notice',array(),false); endif; ?>
        <p><a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_fulfil_sync'),'sas_fulfil_sync')); ?>">Sync eBay Orders Now</a><?php if(!empty($last['time'])): ?> <span style="margin-left:10px;color:#667085">Last sync: <?php echo esc_html($last['time']); ?> · <?php echo esc_html($last['count']??0); ?> orders</span><?php endif; ?></p>
        <style>.sas-fulfil-grid{display:grid;gap:16px}.sas-fulfil-card{background:#fff;border:1px solid #dbe2ee;border-radius:14px;padding:18px;box-shadow:0 8px 24px rgba(7,23,71,.05)}.sas-fulfil-head{display:flex;justify-content:space-between;gap:14px}.sas-fulfil-status{display:inline-block;padding:5px 8px;border-radius:999px;background:#eef2ff;color:#0b1f5e;font-size:11px;font-weight:800;text-transform:uppercase}.sas-fulfil-lines{margin:14px 0;border-top:1px solid #e5e9f0}.sas-fulfil-line{padding:12px 0;border-bottom:1px solid #e5e9f0}.sas-fulfil-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}.sas-fulfil-fields{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.sas-fulfil-fields label{display:block;font-size:12px;font-weight:700;margin-bottom:4px}.sas-fulfil-fields input,.sas-fulfil-fields textarea{width:100%}@media(max-width:760px){.sas-fulfil-fields{grid-template-columns:1fr}.sas-fulfil-head{flex-direction:column}}</style>
        <?php if ( !$orders ) : ?><div class="notice notice-info"><p>No eBay orders have been imported yet.</p></div><?php else : ?><div class="sas-fulfil-grid">
        <?php foreach ( $orders as $o ) :
            $id=$o->ID; $status=(string)get_post_meta($id,'_sas_fulfil_status',true); $order_id=(string)get_post_meta($id,'_sas_ebay_order_id',true);
            $lines=get_post_meta($id,'_sas_ebay_line_items',true); $ship=get_post_meta($id,'_sas_ebay_ship_to',true); $pricing=get_post_meta($id,'_sas_ebay_pricing_summary',true);
            ?>
            <div class="sas-fulfil-card" id="order-<?php echo esc_attr($id); ?>"><div class="sas-fulfil-head"><div><span class="sas-fulfil-status"><?php echo esc_html($status?:'new'); ?></span><h2 style="margin:8px 0 4px">eBay Order <?php echo esc_html($order_id); ?></h2><div style="font-size:13px;color:#667085">Created: <?php echo esc_html(get_post_meta($id,'_sas_ebay_order_created',true)); ?> · Total: <?php echo esc_html(self::total_text(is_array($pricing)?$pricing:array())); ?></div></div><div style="font-size:13px"><strong>Ship to:</strong><br><?php echo esc_html($ship['fullName']??''); ?><br><?php echo esc_html($ship['contactAddress']['addressLine1']??''); ?><br><?php echo esc_html(trim(($ship['contactAddress']['city']??'').' '.($ship['contactAddress']['postalCode']??''))); ?></div></div>
            <div class="sas-fulfil-lines"><?php foreach ( (array)$lines as $line ) : ?><div class="sas-fulfil-line"><strong><?php echo esc_html($line['title']??''); ?></strong> × <?php echo esc_html($line['quantity']??1); ?><br><span style="font-size:13px;color:#667085">SKU: <?php echo esc_html($line['sku']??'—'); ?> · Supplier: <?php echo esc_html($line['supplier_name']??'Not matched'); ?><?php if(!empty($line['supplier_url'])): ?> · <a target="_blank" rel="noopener" href="<?php echo esc_url($line['supplier_url']); ?>">Open supplier</a><?php endif; ?></span></div><?php endforeach; ?></div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('sas_fulfil_save_'.$id); ?><input type="hidden" name="action" value="sas_fulfil_save"><input type="hidden" name="fulfil_id" value="<?php echo esc_attr($id); ?>"><div class="sas-fulfil-fields"><div><label>Supplier order reference</label><input type="text" name="supplier_order_ref" value="<?php echo esc_attr(get_post_meta($id,'_sas_supplier_order_ref',true)); ?>"></div><div><label>Carrier</label><input type="text" name="carrier" value="<?php echo esc_attr(get_post_meta($id,'_sas_carrier',true)); ?>"></div><div><label>Tracking number</label><input type="text" name="tracking_number" value="<?php echo esc_attr(get_post_meta($id,'_sas_tracking_number',true)); ?>"></div><div style="grid-column:1/-1"><label>Fulfilment notes</label><textarea rows="3" name="fulfil_notes"><?php echo esc_textarea(get_post_meta($id,'_sas_fulfil_notes',true)); ?></textarea></div></div><?php submit_button('Save Fulfilment Details','secondary','submit',false); ?></form>
            <div class="sas-fulfil-actions"><?php foreach(array('approve'=>'Approve Supplier Purchase','ordered'=>'Mark Supplier Ordered','hold'=>'Put On Hold','tracking'=>'Push Tracking to eBay','complete'=>'Mark Complete') as $a=>$label): ?><a class="button <?php echo $a==='approve'?'button-primary':''; ?>" <?php echo $a==='tracking'?'onclick="return confirm(\'Push the saved tracking information to eBay?\')"':''; ?> href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_fulfil_action&fulfil_id='.$id.'&do='.$a),'sas_fulfil_action_'.$id.'_'.$a)); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?></div></div>
        <?php endforeach; ?></div><?php endif; ?></div>
        <?php
    }
}

SAS_Ebay_Fulfilment_Queue::init();
