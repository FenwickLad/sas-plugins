<?php
/**
 * Plugin Name: SAS Commerce Control Centre
 * Description: Unified operations dashboard for Product Scout, suppliers, eBay listings, stock/price alerts, fulfilment, purchase orders and estimated profitability.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Commerce_Control_Centre' ) ) {
final class SAS_Commerce_Control_Centre {
    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 3 );
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            'SAS Commerce Control Centre',
            'Commerce Control Centre',
            'manage_woocommerce',
            'sas-commerce-control-centre',
            array( __CLASS__, 'render' )
        );
    }

    private static function count_posts_by_meta( $post_type, $key, $value = null ) {
        $args = array(
            'post_type' => $post_type,
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
        );
        if ( $key ) {
            if ( is_array( $value ) ) {
                $args['meta_query'] = array( array( 'key' => $key, 'value' => $value, 'compare' => 'IN' ) );
            } elseif ( $value !== null ) {
                $args['meta_query'] = array( array( 'key' => $key, 'value' => $value ) );
            } else {
                $args['meta_query'] = array( array( 'key' => $key, 'compare' => 'EXISTS' ) );
            }
        }
        $q = new WP_Query( $args );
        return (int) $q->found_posts;
    }

    private static function recent_posts( $post_type, $limit = 8, $meta_key = '', $meta_values = array() ) {
        $args = array(
            'post_type' => $post_type,
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'orderby' => 'modified',
            'order' => 'DESC',
        );
        if ( $meta_key && ! empty( $meta_values ) ) {
            $args['meta_query'] = array( array( 'key' => $meta_key, 'value' => $meta_values, 'compare' => 'IN' ) );
        }
        $q = new WP_Query( $args );
        return $q->posts;
    }

    private static function money( $value ) {
        return is_numeric( $value ) ? '£' . number_format( (float) $value, 2 ) : '—';
    }

    private static function product_profit_snapshot() {
        $products = get_posts( array(
            'post_type' => 'product',
            'post_status' => array( 'publish','draft','private','pending' ),
            'posts_per_page' => 500,
            'fields' => 'ids',
            'meta_query' => array( array( 'key' => '_sas_scout_supplier_id', 'compare' => 'EXISTS' ) ),
        ) );
        $count = 0; $profit = 0; $margin_sum = 0; $margin_count = 0;
        foreach ( $products as $pid ) {
            $product = wc_get_product( $pid );
            if ( ! $product ) { continue; }
            $price = get_post_meta( $pid, '_sas_ebay_price', true );
            if ( ! is_numeric( $price ) || (float) $price <= 0 ) { $price = $product->get_regular_price(); }
            if ( ! is_numeric( $price ) || (float) $price <= 0 ) { continue; }
            $cost = get_post_meta( $pid, '_sas_supplier_live_cost', true );
            if ( ! is_numeric( $cost ) ) { $cost = get_post_meta( $pid, '_sas_scout_supplier_cost', true ); }
            $postage = get_post_meta( $pid, '_sas_scout_supplier_postage', true );
            $cost = is_numeric( $cost ) ? (float) $cost : 0;
            $postage = is_numeric( $postage ) ? (float) $postage : 0;
            $monitor = get_option( 'sas_stock_price_monitor_settings', array() );
            $fee_pct = is_array( $monitor ) && isset( $monitor['fee_pct'] ) ? (float) $monitor['fee_pct'] : 15;
            $price = (float) $price;
            $unit_profit = $price - $cost - $postage - ( $price * $fee_pct / 100 );
            $profit += $unit_profit;
            $margin_sum += $price > 0 ? ( $unit_profit / $price ) * 100 : 0;
            $margin_count++;
            $count++;
        }
        return array(
            'count' => $count,
            'unit_profit_pool' => $profit,
            'avg_margin' => $margin_count ? $margin_sum / $margin_count : 0,
        );
    }

    private static function flagged_products() {
        $posts = get_posts( array(
            'post_type' => 'product',
            'post_status' => array( 'publish','draft','private','pending' ),
            'posts_per_page' => 200,
            'meta_query' => array( array( 'key' => '_sas_supplier_monitor_flags', 'compare' => 'EXISTS' ) ),
        ) );
        return array_values( array_filter( $posts, function( $p ) {
            $flags = get_post_meta( $p->ID, '_sas_supplier_monitor_flags', true );
            return is_array( $flags ) && ! empty( $flags );
        } ) );
    }

    private static function supplier_counts() {
        $out = array( 'total'=>0,'active'=>0,'paused'=>0,'blocked'=>0,'dropship'=>0 );
        $suppliers = get_posts( array( 'post_type'=>'sas_supplier','post_status'=>'publish','posts_per_page'=>500 ) );
        foreach ( $suppliers as $s ) {
            $out['total']++;
            $status = (string) get_post_meta( $s->ID, '_sas_supplier_status', true );
            if ( isset( $out[$status] ) ) { $out[$status]++; }
            if ( get_post_meta( $s->ID, '_sas_supplier_dropship_allowed', true ) ) { $out['dropship']++; }
        }
        return $out;
    }

    private static function status_badge( $text ) {
        return '<span class="sas-ccc-badge">' . esc_html( $text ? $text : 'unknown' ) . '</span>';
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }

        $candidate_total = self::count_posts_by_meta( 'sas_scout_item', '', null );
        $candidate_review = self::count_posts_by_meta( 'sas_scout_item', '_sas_scout_status', 'review' );
        $candidate_approved = self::count_posts_by_meta( 'sas_scout_item', '_sas_scout_status', 'approved' );
        $candidate_drafted = self::count_posts_by_meta( 'sas_scout_item', '_sas_scout_status', 'drafted' );
        $suppliers = self::supplier_counts();
        $fulfil_open = self::count_posts_by_meta( 'sas_fulfil_order', '_sas_fulfil_status', array( 'new','purchase_approved','supplier_ordered','on_hold','dispatched' ) );
        $purchase_pending = self::count_posts_by_meta( 'sas_supplier_order', '_sas_spq_status', array( 'pending_approval','approved','sent_to_supplier','ordered','on_hold' ) );
        $flagged = self::flagged_products();
        $profit = self::product_profit_snapshot();

        $recent_candidates = self::recent_posts( 'sas_scout_item', 6 );
        $recent_fulfil = self::recent_posts( 'sas_fulfil_order', 6 );
        $recent_purchases = self::recent_posts( 'sas_supplier_order', 6 );

        $last_scout = get_option( 'sas_scout_ai_last_run', array() );
        $last_monitor = get_option( 'sas_stock_price_monitor_last_run', array() );
        $last_fulfil = get_option( 'sas_fulfil_last_sync', array() );
        $last_link = get_option( 'sas_supplier_linking_last_run', array() );
        ?>
        <div class="wrap sas-ccc-wrap">
        <style>
        .sas-ccc-wrap{--navy:#071747;--blue:#0b1f5e;--gold:#b58a2a;--line:#dbe2ee;--bg:#f3f6fb;--muted:#667085}.sas-ccc-wrap h1,.sas-ccc-wrap h2{color:var(--navy)}
        .sas-ccc-hero{background:linear-gradient(135deg,#071747,#0b1f5e);color:#fff;border-radius:16px;padding:22px 24px;margin:16px 0}.sas-ccc-hero h1{color:#fff;margin:0 0 6px}.sas-ccc-hero p{margin:0;color:#d7def2}
        .sas-ccc-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(155px,1fr));gap:12px;margin:16px 0}.sas-ccc-kpi{background:#fff;border:1px solid var(--line);border-top:4px solid var(--blue);border-radius:12px;padding:15px;box-shadow:0 8px 20px rgba(7,23,71,.05)}.sas-ccc-kpi strong{display:block;font-size:25px;color:var(--navy)}.sas-ccc-kpi span{font-size:11px;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.4px}
        .sas-ccc-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.sas-ccc-card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;box-shadow:0 8px 22px rgba(7,23,71,.05)}.sas-ccc-card h2{margin-top:0}.sas-ccc-list{margin:0;padding:0;list-style:none}.sas-ccc-list li{padding:10px 0;border-bottom:1px solid #edf0f5}.sas-ccc-list li:last-child{border-bottom:0}.sas-ccc-badge{display:inline-block;padding:4px 7px;border-radius:999px;background:#eef2ff;color:var(--blue);font-size:10px;font-weight:800;text-transform:uppercase}.sas-ccc-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}.sas-ccc-alert{border-left:4px solid var(--gold)}.sas-ccc-danger{border-left:4px solid #b42318}.sas-ccc-ok{border-left:4px solid #137333}.sas-ccc-meta{font-size:12px;color:var(--muted);margin-top:5px}.sas-ccc-system{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.sas-ccc-system div{background:var(--bg);padding:10px;border-radius:9px;font-size:12px}.sas-ccc-system b{display:block;color:var(--navy);margin-bottom:3px}@media(max-width:900px){.sas-ccc-grid{grid-template-columns:1fr}.sas-ccc-system{grid-template-columns:repeat(2,1fr)}}@media(max-width:520px){.sas-ccc-system{grid-template-columns:1fr}}
        </style>

        <div class="sas-ccc-hero"><h1>SAS Commerce Control Centre</h1><p>One screen for research, suppliers, listings, stock protection, orders, fulfilment and purchasing.</p></div>

        <div class="sas-ccc-kpis">
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($candidate_total); ?></strong><span>Scout candidates</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($candidate_review); ?></strong><span>Needs review</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($candidate_approved); ?></strong><span>Approved</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($candidate_drafted); ?></strong><span>eBay drafted</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($suppliers['active']); ?></strong><span>Active suppliers</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html(count($flagged)); ?></strong><span>Stock/price alerts</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($fulfil_open); ?></strong><span>Open fulfilment</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html($purchase_pending); ?></strong><span>Purchase queue</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html(self::money($profit['unit_profit_pool'])); ?></strong><span>Est. unit profit pool</span></div>
            <div class="sas-ccc-kpi"><strong><?php echo esc_html(number_format($profit['avg_margin'],1)); ?>%</strong><span>Avg projected margin</span></div>
        </div>

        <div class="sas-ccc-grid">
            <div class="sas-ccc-card"><h2>Product Scout</h2><ul class="sas-ccc-list">
            <?php if(!$recent_candidates): ?><li>No candidates yet.</li><?php endif; ?>
            <?php foreach($recent_candidates as $c): $status=(string)get_post_meta($c->ID,'_sas_scout_status',true); ?><li><strong><?php echo esc_html($c->post_title); ?></strong> <?php echo self::status_badge($status); ?><div class="sas-ccc-meta">Supplier: <?php echo esc_html(get_post_meta($c->ID,'_sas_scout_supplier_name',true)?:'Unassigned'); ?> · Suggested: <?php echo esc_html(self::money(get_post_meta($c->ID,'_sas_scout_suggested_price',true))); ?></div></li><?php endforeach; ?>
            </ul><div class="sas-ccc-actions"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=sas-product-scout')); ?>">Open Product Scout</a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=sas-product-scout-ai')); ?>">Run AI Research</a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=sas-scout-listing-builder')); ?>">Listing Builder</a></div></div>

            <div class="sas-ccc-card"><h2>Suppliers</h2><p><strong><?php echo esc_html($suppliers['total']); ?></strong> registered · <strong><?php echo esc_html($suppliers['active']); ?></strong> active · <strong><?php echo esc_html($suppliers['dropship']); ?></strong> dropship-approved.</p><?php if($suppliers['paused']||$suppliers['blocked']): ?><div class="sas-ccc-alert" style="padding:10px;background:#fff8e7">Paused: <?php echo esc_html($suppliers['paused']); ?> · Blocked: <?php echo esc_html($suppliers['blocked']); ?></div><?php endif; ?><div class="sas-ccc-actions"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=sas-supplier-manager')); ?>">Supplier Manager</a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=sas-supplier-linking')); ?>">Supplier Linking</a></div></div>

            <div class="sas-ccc-card <?php echo $flagged?'sas-ccc-danger':'sas-ccc-ok'; ?>"><h2>Stock & Price Protection</h2><p><?php echo $flagged ? '<strong>'.esc_html(count($flagged)).'</strong> products need review.' : 'No stock or price alerts are currently open.'; ?></p><?php if($flagged): ?><ul class="sas-ccc-list"><?php foreach(array_slice($flagged,0,6) as $p): $flags=get_post_meta($p->ID,'_sas_supplier_monitor_flags',true); ?><li><strong><?php echo esc_html($p->post_title); ?></strong><div class="sas-ccc-meta"><?php echo esc_html(implode(', ',array_map(function($x){return str_replace('_',' ',$x);},(array)$flags))); ?></div></li><?php endforeach; ?></ul><?php endif; ?><div class="sas-ccc-actions"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=sas-stock-price-monitor')); ?>">Stock & Price Monitor</a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=sas-ebay-stock-price-safety')); ?>">eBay Safety Queue</a></div></div>

            <div class="sas-ccc-card"><h2>eBay Fulfilment</h2><ul class="sas-ccc-list"><?php if(!$recent_fulfil): ?><li>No fulfilment orders yet.</li><?php endif; ?><?php foreach($recent_fulfil as $o): $status=(string)get_post_meta($o->ID,'_sas_fulfil_status',true); ?><li><strong>Order <?php echo esc_html(get_post_meta($o->ID,'_sas_ebay_order_id',true)); ?></strong> <?php echo self::status_badge($status); ?><div class="sas-ccc-meta">Created: <?php echo esc_html(get_post_meta($o->ID,'_sas_ebay_order_created',true)); ?></div></li><?php endforeach; ?></ul><div class="sas-ccc-actions"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=sas-ebay-fulfilment')); ?>">Fulfilment Queue</a></div></div>

            <div class="sas-ccc-card"><h2>Supplier Purchases</h2><ul class="sas-ccc-list"><?php if(!$recent_purchases): ?><li>No purchase instructions yet.</li><?php endif; ?><?php foreach($recent_purchases as $p): $status=(string)get_post_meta($p->ID,'_sas_spq_status',true); ?><li><strong><?php echo esc_html($p->post_title); ?></strong> <?php echo self::status_badge($status); ?><div class="sas-ccc-meta">Supplier: <?php $sid=absint(get_post_meta($p->ID,'_sas_spq_supplier_id',true)); echo esc_html($sid?get_the_title($sid):'Unknown'); ?></div></li><?php endforeach; ?></ul><div class="sas-ccc-actions"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=sas-supplier-purchase-queue')); ?>">Purchase Queue</a></div></div>

            <div class="sas-ccc-card"><h2>System Activity</h2><div class="sas-ccc-system"><div><b>AI Scout</b><?php echo esc_html(!empty($last_scout['time'])?$last_scout['time']:'Not run'); ?></div><div><b>Stock Monitor</b><?php echo esc_html(!empty($last_monitor['time'])?$last_monitor['time']:'Not run'); ?></div><div><b>eBay Orders</b><?php echo esc_html(!empty($last_fulfil['time'])?$last_fulfil['time']:'Not synced'); ?></div><div><b>Supplier Linking</b><?php echo esc_html(!empty($last_link['time'])?$last_link['time']:'Not run'); ?></div></div><p class="sas-ccc-meta">This dashboard is operational visibility only; publishing, supplier ordering and destructive eBay actions remain behind their existing approval controls.</p></div>
        </div>
        </div>
        <?php
    }
}
SAS_Commerce_Control_Centre::init();
}
