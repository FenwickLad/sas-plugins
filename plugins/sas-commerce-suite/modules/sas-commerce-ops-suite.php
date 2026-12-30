<?php
/**
 * Plugin Name: SAS Commerce Ops Suite
 * Description: Alerts, realised-profit reporting, supplier feed mapping, returns/cancellations workflow, eBay event intake, and system health for SAS Commerce.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'SAS_Commerce_Ops_Suite' ) ) {
final class SAS_Commerce_Ops_Suite {
    const ALERT_POST = 'sas_ops_alert';
    const RETURN_POST = 'sas_return_case';

    public static function init() {
        add_action( 'init', array( __CLASS__, 'register_types' ) );
        add_action( 'admin_menu', array( __CLASS__, 'menus' ), 60 );
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
        add_action( 'admin_post_sas_ops_scan_alerts', array( __CLASS__, 'scan_alerts_action' ) );
        add_action( 'admin_post_sas_ops_alert_ack', array( __CLASS__, 'ack_alert' ) );
        add_action( 'admin_post_sas_ops_save_feed_map', array( __CLASS__, 'save_feed_map' ) );
        add_action( 'admin_post_sas_ops_create_return', array( __CLASS__, 'create_return' ) );
        add_action( 'admin_post_sas_ops_return_status', array( __CLASS__, 'return_status' ) );
        add_action( 'sas_stock_price_monitor_cron', array( __CLASS__, 'scan_alerts' ), 50 );
        add_action( 'sas_ebay_fulfil_sync_cron', array( __CLASS__, 'scan_alerts' ), 50 );
    }

    public static function register_types() {
        foreach ( array(
            self::ALERT_POST => array( 'name'=>'SAS Alerts','singular_name'=>'SAS Alert' ),
            self::RETURN_POST => array( 'name'=>'SAS Returns','singular_name'=>'SAS Return' ),
        ) as $type => $labels ) {
            register_post_type( $type, array( 'labels'=>$labels, 'public'=>false, 'show_ui'=>false, 'supports'=>array('title','custom-fields') ) );
        }
    }

    public static function menus() {
        add_submenu_page( 'woocommerce', 'SAS Alerts Centre', 'Alerts Centre', 'manage_woocommerce', 'sas-alerts-centre', array(__CLASS__,'render_alerts') );
        add_submenu_page( 'woocommerce', 'SAS Profit & Performance', 'Profit & Performance', 'manage_woocommerce', 'sas-profit-performance', array(__CLASS__,'render_profit') );
        add_submenu_page( 'woocommerce', 'SAS Supplier Feed Mapping', 'Supplier Feed Mapping', 'manage_woocommerce', 'sas-supplier-feed-mapping', array(__CLASS__,'render_feed_mapping') );
        add_submenu_page( 'woocommerce', 'SAS Returns & Cancellations', 'Returns & Cancellations', 'manage_woocommerce', 'sas-returns-cancellations', array(__CLASS__,'render_returns') );
        add_submenu_page( 'woocommerce', 'SAS System Health', 'System Health', 'manage_woocommerce', 'sas-system-health', array(__CLASS__,'render_health') );
    }

    public static function routes() {
        register_rest_route( 'sas-ebay/v1', '/events', array(
            array( 'methods'=>WP_REST_Server::READABLE, 'callback'=>array(__CLASS__,'ebay_event_challenge'), 'permission_callback'=>'__return_true' ),
            array( 'methods'=>WP_REST_Server::CREATABLE, 'callback'=>array(__CLASS__,'ebay_event_receive'), 'permission_callback'=>'__return_true' ),
        ) );
    }

    private static function mk_alert( $key, $severity, $title, $message, $object_id = 0 ) {
        $existing = get_posts( array( 'post_type'=>self::ALERT_POST,'post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids','meta_query'=>array(array('key'=>'_sas_alert_key','value'=>$key),array('key'=>'_sas_alert_status','value'=>'open')) ) );
        if ( $existing ) { return (int)$existing[0]; }
        $id = wp_insert_post( array( 'post_type'=>self::ALERT_POST,'post_status'=>'publish','post_title'=>$title ) );
        if ( !$id || is_wp_error($id) ) { return 0; }
        update_post_meta($id,'_sas_alert_key',$key); update_post_meta($id,'_sas_alert_severity',$severity); update_post_meta($id,'_sas_alert_message',$message); update_post_meta($id,'_sas_alert_status','open'); update_post_meta($id,'_sas_alert_object_id',$object_id); update_post_meta($id,'_sas_alert_created_at',current_time('mysql'));
        return $id;
    }

    public static function scan_alerts() {
        $flagged = get_posts( array('post_type'=>'product','post_status'=>array('publish','draft','private','pending'),'posts_per_page'=>300,'fields'=>'ids','meta_query'=>array(array('key'=>'_sas_supplier_monitor_flags','compare'=>'EXISTS'))) );
        foreach($flagged as $pid){ $flags=get_post_meta($pid,'_sas_supplier_monitor_flags',true); if(!is_array($flags)||!$flags)continue; if(in_array('out_of_stock',$flags,true)) self::mk_alert('oos-'.$pid,'critical','Supplier out of stock: '.get_the_title($pid),'Supplier stock is zero. Review WooCommerce and eBay listing immediately.',$pid); if(in_array('price_review',$flags,true)) self::mk_alert('price-'.$pid,'warning','Price review: '.get_the_title($pid),'Supplier cost/price movement requires margin review.',$pid); }
        $suppliers=get_posts(array('post_type'=>'sas_supplier','post_status'=>'publish','posts_per_page'=>300,'fields'=>'ids')); foreach($suppliers as $sid){$status=(string)get_post_meta($sid,'_sas_supplier_status',true); if($status==='blocked')self::mk_alert('supplier-blocked-'.$sid,'critical','Supplier blocked: '.get_the_title($sid),'Linked products should not be fulfilled from this supplier.',$sid);}
        $err=get_option('sas_spm_last_error',array()); if(is_array($err)&&!empty($err['message'])) self::mk_alert('stock-monitor-error','critical','Stock monitor error',(string)$err['message']);
        $err=get_option('sas_fulfil_last_error',array()); if(is_array($err)&&!empty($err['message'])) self::mk_alert('fulfil-sync-error','critical','eBay order sync error',(string)$err['message']);
        $err=get_option('sas_scout_ai_last_error',array()); if(is_array($err)&&!empty($err['message'])) self::mk_alert('scout-ai-error','warning','Product Scout AI error',(string)$err['message']);
        return true;
    }

    public static function scan_alerts_action(){ if(!current_user_can('manage_woocommerce'))wp_die('Not allowed.'); check_admin_referer('sas_ops_scan_alerts'); self::scan_alerts(); wp_safe_redirect(admin_url('admin.php?page=sas-alerts-centre')); exit; }
    public static function ack_alert(){ if(!current_user_can('manage_woocommerce'))wp_die('Not allowed.'); $id=absint($_GET['alert_id']??0); check_admin_referer('sas_ops_alert_ack_'.$id); if(get_post_type($id)===self::ALERT_POST){update_post_meta($id,'_sas_alert_status','acknowledged');update_post_meta($id,'_sas_alert_ack_at',current_time('mysql'));} wp_safe_redirect(admin_url('admin.php?page=sas-alerts-centre')); exit; }

    public static function ebay_event_challenge( WP_REST_Request $r ) {
        $challenge=(string)$r->get_param('challenge_code');
        if($challenge==='') return new WP_Error('sas_no_challenge','Missing challenge_code',array('status'=>400));
        $token=(string)get_option('sas_ebay_verification_token','');
        $endpoint=rest_url('sas-ebay/v1/events');
        return rest_ensure_response(array('challengeResponse'=>hash('sha256',$challenge.$token.$endpoint)));
    }
    public static function ebay_event_receive( WP_REST_Request $r ) {
        $payload=$r->get_json_params(); if(!is_array($payload))$payload=array('raw'=>$r->get_body());
        $events=get_option('sas_ebay_event_log',array()); if(!is_array($events))$events=array();
        array_unshift($events,array('time'=>current_time('mysql'),'payload'=>$payload)); $events=array_slice($events,0,100); update_option('sas_ebay_event_log',$events,false);
        $topic=''; if(isset($payload['metadata']['topic']))$topic=(string)$payload['metadata']['topic']; elseif(isset($payload['topic']))$topic=(string)$payload['topic'];
        if($topic) self::mk_alert('ebay-event-'.md5(wp_json_encode($payload)),'info','eBay event: '.$topic,'A new eBay event was received and logged.');
        return rest_ensure_response(array('ok'=>true));
    }

    public static function save_feed_map(){ if(!current_user_can('manage_woocommerce'))wp_die('Not allowed.'); $sid=absint($_POST['supplier_id']??0); check_admin_referer('sas_ops_feed_map_'.$sid); if(get_post_type($sid)!=='sas_supplier')wp_die('Invalid supplier.'); $map=array(); foreach(array('sku','stock','cost','title','ean','mpn') as $k){$map[$k]=sanitize_key(wp_unslash($_POST[$k]??''));} update_post_meta($sid,'_sas_supplier_feed_map',$map); wp_safe_redirect(admin_url('admin.php?page=sas-supplier-feed-mapping#supplier-'.$sid)); exit; }

    public static function create_return(){ if(!current_user_can('manage_woocommerce'))wp_die('Not allowed.'); check_admin_referer('sas_ops_create_return'); $order=sanitize_text_field(wp_unslash($_POST['ebay_order_id']??'')); if($order==='')wp_die('Order ID required.'); $id=wp_insert_post(array('post_type'=>self::RETURN_POST,'post_status'=>'publish','post_title'=>'Return/Cancel - '.$order)); update_post_meta($id,'_sas_return_order_id',$order); update_post_meta($id,'_sas_return_type',sanitize_key($_POST['case_type']??'return')); update_post_meta($id,'_sas_return_reason',sanitize_textarea_field(wp_unslash($_POST['reason']??''))); update_post_meta($id,'_sas_return_status','open'); update_post_meta($id,'_sas_return_created_at',current_time('mysql')); wp_safe_redirect(admin_url('admin.php?page=sas-returns-cancellations#case-'.$id)); exit; }
    public static function return_status(){ if(!current_user_can('manage_woocommerce'))wp_die('Not allowed.'); $id=absint($_GET['case_id']??0); $status=sanitize_key($_GET['status']??''); check_admin_referer('sas_ops_return_status_'.$id.'_'.$status); if(get_post_type($id)===self::RETURN_POST&&in_array($status,array('open','supplier_contacted','refund_pending','resolved','cancelled'),true)){update_post_meta($id,'_sas_return_status',$status);update_post_meta($id,'_sas_return_status_at',current_time('mysql'));} wp_safe_redirect(admin_url('admin.php?page=sas-returns-cancellations#case-'.$id)); exit; }

    private static function order_profit_rows() {
        $orders=get_posts(array('post_type'=>'sas_fulfil_order','post_status'=>'publish','posts_per_page'=>300)); $rows=array();
        foreach($orders as $o){$pricing=get_post_meta($o->ID,'_sas_ebay_pricing_summary',true);$revenue=is_array($pricing)&&isset($pricing['total']['value'])&&is_numeric($pricing['total']['value'])?(float)$pricing['total']['value']:0;$lines=get_post_meta($o->ID,'_sas_ebay_line_items',true);$cost=0;$postage=0;foreach((array)$lines as $line){$qty=max(1,(int)($line['quantity']??1));$c=$line['supplier_cost']??'';$p=$line['supplier_postage']??'';if(is_numeric($c))$cost+=(float)$c*$qty;if(is_numeric($p))$postage+=(float)$p*$qty;} $monitor=get_option('sas_stock_price_monitor_settings',array());$fee_pct=is_array($monitor)&&isset($monitor['fee_pct'])?(float)$monitor['fee_pct']:15;$fees=$revenue*$fee_pct/100;$profit=$revenue-$cost-$postage-$fees;$rows[]=array('order'=>(string)get_post_meta($o->ID,'_sas_ebay_order_id',true),'revenue'=>$revenue,'cost'=>$cost,'postage'=>$postage,'fees'=>$fees,'profit'=>$profit,'status'=>(string)get_post_meta($o->ID,'_sas_fulfil_status',true));} return $rows;
    }

    public static function render_alerts(){ self::scan_alerts(); $alerts=get_posts(array('post_type'=>self::ALERT_POST,'post_status'=>'publish','posts_per_page'=>100,'orderby'=>'date','order'=>'DESC')); ?><div class="wrap"><h1>SAS Alerts Centre</h1><p><a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ops_scan_alerts'),'sas_ops_scan_alerts'));?>">Scan Now</a></p><table class="widefat striped"><thead><tr><th>Severity</th><th>Alert</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($alerts as $a):$st=(string)get_post_meta($a->ID,'_sas_alert_status',true);?><tr><td><?php echo esc_html(get_post_meta($a->ID,'_sas_alert_severity',true));?></td><td><strong><?php echo esc_html($a->post_title);?></strong><br><?php echo esc_html(get_post_meta($a->ID,'_sas_alert_message',true));?></td><td><?php echo esc_html($st);?></td><td><?php if($st==='open'):?><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ops_alert_ack&alert_id='.$a->ID),'sas_ops_alert_ack_'.$a->ID));?>">Acknowledge</a><?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php }

    public static function render_profit(){ $rows=self::order_profit_rows();$rev=0;$profit=0;foreach($rows as $r){$rev+=$r['revenue'];$profit+=$r['profit'];} ?><div class="wrap"><h1>SAS Profit & Performance</h1><p>Estimated realised order profitability using imported eBay revenue, stored supplier cost/postage and configured estimated eBay fee percentage. VAT/refunds are not yet deducted unless reflected in source values.</p><h2>Total revenue: £<?php echo esc_html(number_format($rev,2));?> · Estimated profit: £<?php echo esc_html(number_format($profit,2));?></h2><table class="widefat striped"><thead><tr><th>Order</th><th>Revenue</th><th>Supplier cost</th><th>Postage</th><th>Est. fees</th><th>Est. profit</th><th>Status</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?php echo esc_html($r['order']);?></td><td>£<?php echo esc_html(number_format($r['revenue'],2));?></td><td>£<?php echo esc_html(number_format($r['cost'],2));?></td><td>£<?php echo esc_html(number_format($r['postage'],2));?></td><td>£<?php echo esc_html(number_format($r['fees'],2));?></td><td><strong>£<?php echo esc_html(number_format($r['profit'],2));?></strong></td><td><?php echo esc_html($r['status']);?></td></tr><?php endforeach;?></tbody></table></div><?php }

    public static function render_feed_mapping(){ $suppliers=get_posts(array('post_type'=>'sas_supplier','post_status'=>'publish','posts_per_page'=>300)); ?><div class="wrap"><h1>SAS Supplier Feed Mapping</h1><p>Map non-standard supplier feed column names to SAS fields. These mappings are stored ready for supplier-specific adapters.</p><?php foreach($suppliers as $s):$map=get_post_meta($s->ID,'_sas_supplier_feed_map',true);if(!is_array($map))$map=array();?><div id="supplier-<?php echo esc_attr($s->ID);?>" style="background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:16px;margin:14px 0"><h2><?php echo esc_html($s->post_title);?></h2><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><?php wp_nonce_field('sas_ops_feed_map_'.$s->ID);?><input type="hidden" name="action" value="sas_ops_save_feed_map"><input type="hidden" name="supplier_id" value="<?php echo esc_attr($s->ID);?>"><table class="form-table"><tbody><?php foreach(array('sku'=>'SKU','stock'=>'Stock quantity','cost'=>'Supplier cost','title'=>'Product title','ean'=>'EAN/GTIN','mpn'=>'MPN') as $k=>$label):?><tr><th><?php echo esc_html($label);?></th><td><input name="<?php echo esc_attr($k);?>" value="<?php echo esc_attr($map[$k]??'');?>" placeholder="supplier_column_name"></td></tr><?php endforeach;?></tbody></table><?php submit_button('Save Mapping');?></form></div><?php endforeach;?></div><?php }

    public static function render_returns(){ $cases=get_posts(array('post_type'=>self::RETURN_POST,'post_status'=>'publish','posts_per_page'=>100,'orderby'=>'date','order'=>'DESC'));?><div class="wrap"><h1>SAS Returns & Cancellations</h1><div style="background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:16px"><h2>Open Case</h2><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><?php wp_nonce_field('sas_ops_create_return');?><input type="hidden" name="action" value="sas_ops_create_return"><p><input required name="ebay_order_id" placeholder="eBay order ID"> <select name="case_type"><option value="return">Return</option><option value="cancellation">Cancellation</option><option value="refund">Refund</option></select></p><p><textarea name="reason" rows="3" class="large-text" placeholder="Reason / notes"></textarea></p><?php submit_button('Create Case');?></form></div><?php foreach($cases as $c):$st=(string)get_post_meta($c->ID,'_sas_return_status',true);?><div id="case-<?php echo esc_attr($c->ID);?>" style="background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:16px;margin:14px 0"><h2><?php echo esc_html($c->post_title);?></h2><p>Status: <strong><?php echo esc_html($st);?></strong><br><?php echo nl2br(esc_html(get_post_meta($c->ID,'_sas_return_reason',true)));?></p><?php foreach(array('supplier_contacted'=>'Supplier Contacted','refund_pending'=>'Refund Pending','resolved'=>'Resolved','cancelled'=>'Cancelled') as $s=>$label):?><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_ops_return_status&case_id='.$c->ID.'&status='.$s),'sas_ops_return_status_'.$c->ID.'_'.$s));?>"><?php echo esc_html($label);?></a> <?php endforeach;?></div><?php endforeach;?></div><?php }

    public static function render_health(){ $checks=array();$checks['Connector']='Loaded';$checks['WooCommerce']=class_exists('WooCommerce')?'OK':'Missing';$checks['OpenAI key']=get_option('sas_openai_api_key','')!==''?'Configured':'Missing';$checks['eBay refresh token']=get_option('sas_ebay_refresh_token','')!==''?'Configured':'Missing';$checks['Postmark token']=get_option('sas_postmark_server_token','')!==''?'Configured':'Missing';$checks['Stock monitor cron']=wp_next_scheduled('sas_stock_price_monitor_cron')?date_i18n('Y-m-d H:i:s',wp_next_scheduled('sas_stock_price_monitor_cron')):'Not scheduled';$checks['Fulfilment sync cron']=wp_next_scheduled('sas_ebay_fulfil_sync_cron')?date_i18n('Y-m-d H:i:s',wp_next_scheduled('sas_ebay_fulfil_sync_cron')):'Not scheduled';$checks['Scout cron']=wp_next_scheduled('sas_scout_ai_run_cron')?date_i18n('Y-m-d H:i:s',wp_next_scheduled('sas_scout_ai_run_cron')):'Not scheduled';$checks['Imagick']=class_exists('Imagick')?'Available':'Unavailable';$events=get_option('sas_ebay_event_log',array());?><div class="wrap"><h1>SAS System Health</h1><table class="widefat striped"><tbody><?php foreach($checks as $k=>$v):?><tr><th style="width:240px"><?php echo esc_html($k);?></th><td><?php echo esc_html($v);?></td></tr><?php endforeach;?></tbody></table><h2>eBay Event Intake</h2><p>Endpoint: <code><?php echo esc_html(rest_url('sas-ebay/v1/events'));?></code></p><p>Events logged: <?php echo esc_html(is_array($events)?count($events):0);?></p><p>This endpoint is installed for event intake/challenge handling; eBay developer-console subscription still needs to point relevant notifications at it.</p></div><?php }
}
SAS_Commerce_Ops_Suite::init();
}
