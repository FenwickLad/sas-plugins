<?php
/**
 * Plugin Name: SAS eBay Review Queue
 * Description: Adds validated eBay item-specific checks and a daily draft review queue for WooCommerce products.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Validate stored eBay item specifics against the selected category metadata.
 */
function sas_ebay_validate_product_aspects( $product_id ) {
    $category_id = (string) get_post_meta( $product_id, '_sas_ebay_category_id', true );
    if ( ! $category_id ) {
        return array(
            'ok' => false,
            'missing' => array(),
            'invalid' => array(),
            'warnings' => array( 'No eBay category selected.' ),
            'required_count' => 0,
        );
    }

    $requirements = get_post_meta( $product_id, '_sas_ebay_required_aspects', true );
    if ( ! is_array( $requirements ) || empty( $requirements ) ) {
        if ( function_exists( 'sas_ebay_required_aspects_summary' ) ) {
            $requirements = sas_ebay_required_aspects_summary( $category_id );
            if ( ! is_wp_error( $requirements ) ) {
                update_post_meta( $product_id, '_sas_ebay_required_aspects', $requirements );
            }
        }
    }

    if ( is_wp_error( $requirements ) || ! is_array( $requirements ) ) {
        return array(
            'ok' => false,
            'missing' => array(),
            'invalid' => array(),
            'warnings' => array( is_wp_error( $requirements ) ? $requirements->get_error_message() : 'Could not load eBay item-specific requirements.' ),
            'required_count' => 0,
        );
    }

    $json = (string) get_post_meta( $product_id, '_sas_ebay_aspects_json', true );
    $aspects = json_decode( $json, true );
    if ( ! is_array( $aspects ) ) $aspects = array();

    $normalised = array();
    foreach ( $aspects as $name => $values ) {
        $key = mb_strtolower( trim( wp_strip_all_tags( (string) $name ) ) );
        if ( $key === '' ) continue;
        if ( ! is_array( $values ) ) $values = array( $values );
        $vals = array_values( array_filter( array_map( function( $v ) {
            return trim( wp_strip_all_tags( (string) $v ) );
        }, $values ) ) );
        $normalised[$key] = $vals;
    }

    $missing = array();
    $invalid = array();
    $required_count = 0;

    foreach ( $requirements as $row ) {
        $name = (string) ( $row['name'] ?? '' );
        if ( $name === '' ) continue;
        $required = ! empty( $row['required'] );
        if ( $required ) $required_count++;
        $key = mb_strtolower( trim( $name ) );
        $values = $normalised[$key] ?? array();

        if ( $required && empty( $values ) ) {
            $missing[] = $name;
            continue;
        }

        $allowed = $row['values'] ?? array();
        if ( ! empty( $allowed ) && ! empty( $values ) ) {
            $allowed_lc = array_map( 'mb_strtolower', $allowed );
            foreach ( $values as $value ) {
                if ( ! in_array( mb_strtolower( $value ), $allowed_lc, true ) ) {
                    // Do not hard-fail free-text aspects; flag only as a warning candidate.
                    $invalid[] = array( 'name' => $name, 'value' => $value );
                }
            }
        }
    }

    $result = array(
        'ok' => empty( $missing ),
        'missing' => $missing,
        'invalid' => $invalid,
        'warnings' => array(),
        'required_count' => $required_count,
    );

    update_post_meta( $product_id, '_sas_ebay_aspect_validation', $result );
    update_post_meta( $product_id, '_sas_ebay_aspect_validation_at', current_time( 'mysql' ) );
    return $result;
}

/**
 * Block live publication when required eBay specifics are missing.
 */
add_action( 'admin_post_sas_ebay_publish_offer', function () {
    $product_id = absint( $_GET['product_id'] ?? 0 );
    if ( ! $product_id ) return;

    $validation = sas_ebay_validate_product_aspects( $product_id );
    if ( empty( $validation['ok'] ) ) {
        $missing = $validation['missing'] ?? array();
        $message = $missing
            ? 'Cannot publish to eBay yet. Missing required item specifics: ' . implode( ', ', $missing ) . '.'
            : 'Cannot publish to eBay yet. Please resolve the item-specific validation warnings.';
        update_option( 'sas_ebay_admin_notice', array(
            'message' => $message,
            'type' => 'error',
            'time' => time(),
        ), false );
        wp_safe_redirect( get_edit_post_link( $product_id, 'raw' ) );
        exit;
    }
}, 2 );

/**
 * Also validate aspects whenever a draft is created/updated.
 */
add_action( 'admin_post_sas_ebay_create_draft', function () {
    $product_id = absint( $_GET['product_id'] ?? 0 );
    if ( $product_id ) sas_ebay_validate_product_aspects( $product_id );
}, 2 );

add_action( 'admin_menu', function () {
    add_submenu_page(
        'woocommerce',
        'SAS eBay Review Queue',
        'eBay Review Queue',
        'manage_woocommerce',
        'sas-ebay-review-queue',
        'sas_ebay_render_review_queue'
    );
}, 30 );

function sas_ebay_review_queue_products() {
    $today = current_time( 'Y-m-d' );
    $query = new WP_Query( array(
        'post_type' => 'product',
        'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
        'posts_per_page' => 100,
        'orderby' => 'modified',
        'order' => 'DESC',
        'date_query' => array(
            array(
                'after' => $today . ' 00:00:00',
                'inclusive' => true,
                'column' => 'post_modified',
            ),
        ),
        'meta_query' => array(
            'relation' => 'OR',
            array( 'key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS' ),
            array( 'key' => '_sas_ebay_category_id', 'compare' => 'EXISTS' ),
            array( 'key' => '_sas_ebay_status', 'compare' => 'EXISTS' ),
        ),
    ) );
    // Also show every eBay draft still waiting to be published, whatever day it was made.
    $waiting = new WP_Query( array(
        'post_type' => 'product',
        'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
        'posts_per_page' => 300,
        'orderby' => 'modified',
        'order' => 'DESC',
        'meta_query' => array(
            'relation' => 'AND',
            array( 'key' => '_sas_ebay_offer_id', 'compare' => 'EXISTS' ),
            array( 'relation' => 'OR',
                array( 'key' => '_sas_ebay_status', 'compare' => 'NOT EXISTS' ),
                array( 'key' => '_sas_ebay_status', 'value' => 'published', 'compare' => '!=' ),
            ),
        ),
    ) );
    $seen = array();
    $out = array();
    foreach ( array_merge( $waiting->posts, $query->posts ) as $post ) {
        if ( isset( $seen[ $post->ID ] ) ) continue;
        $seen[ $post->ID ] = 1;
        $out[] = $post;
    }
    return $out;
}

function sas_ebay_status_badge( $status ) {
    $map = array(
        'published' => array( '#137333', '#e6f4ea', 'Published' ),
        'draft' => array( '#8a5a00', '#fff4d6', 'eBay Draft' ),
        'withdrawn' => array( '#5f6368', '#f1f3f4', 'Withdrawn' ),
        'not sent' => array( '#5f6368', '#f1f3f4', 'Not sent' ),
    );
    $item = $map[$status] ?? $map['not sent'];
    return '<span style="display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;font-weight:700;color:' . esc_attr($item[0]) . ';background:' . esc_attr($item[1]) . '">' . esc_html($item[2]) . '</span>';
}

function sas_ebay_render_review_queue() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) return;
    $products = sas_ebay_review_queue_products();
    ?>
    <div class="wrap">
        <h1>SAS eBay Review Queue</h1>
        <p>All eBay drafts waiting to be published, plus eBay products changed today. Review category, price, postage, required item specifics and publication status here.</p>
        <style>
            .sas-ebay-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:18px;margin-top:20px}
            .sas-ebay-card{background:#fff;border:1px solid #dbe2ee;border-radius:12px;overflow:hidden;box-shadow:0 8px 24px rgba(7,23,71,.06)}
            .sas-ebay-card__img{aspect-ratio:4/3;background:#f3f6fb;display:flex;align-items:center;justify-content:center;overflow:hidden}
            .sas-ebay-card__img img{width:100%;height:100%;object-fit:cover}
            .sas-ebay-card__body{padding:18px}
            .sas-ebay-card h2{font-size:18px;line-height:1.3;margin:0 0 8px}
            .sas-ebay-meta{display:grid;grid-template-columns:120px 1fr;gap:6px 10px;font-size:13px;margin:14px 0}
            .sas-ebay-meta dt{font-weight:700;color:#475467}.sas-ebay-meta dd{margin:0}
            .sas-ebay-warning{margin:12px 0;padding:10px 12px;border-left:4px solid #b42318;background:#fff1f0;color:#7a271a;font-size:13px}
            .sas-ebay-ok{margin:12px 0;padding:10px 12px;border-left:4px solid #137333;background:#ecfdf3;color:#116329;font-size:13px}
            .sas-ebay-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
        </style>
        <?php if ( ! $products ) : ?>
            <div class="notice notice-info"><p>No eBay drafts are waiting and no eBay products have been changed today.</p></div>
        <?php else : ?>
            <div class="sas-ebay-grid">
            <?php foreach ( $products as $post ) :
                $product = wc_get_product( $post->ID );
                if ( ! $product ) continue;
                $status = (string) get_post_meta( $post->ID, '_sas_ebay_status', true );
                if ( $status === '' ) $status = 'not sent';
                $offer_id = (string) get_post_meta( $post->ID, '_sas_ebay_offer_id', true );
                $listing_id = (string) get_post_meta( $post->ID, '_sas_ebay_listing_id', true );
                $category_id = (string) get_post_meta( $post->ID, '_sas_ebay_category_id', true );
                $price = (string) get_post_meta( $post->ID, '_sas_ebay_price', true );
                if ( $price === '' ) $price = (string) $product->get_price();
                $shipping_mode = (string) get_post_meta( $post->ID, '_sas_ebay_shipping_mode', true );
                $shipping_cost = get_post_meta( $post->ID, '_sas_ebay_shipping_cost', true );
                $validation = sas_ebay_validate_product_aspects( $post->ID );
                $thumb = get_the_post_thumbnail_url( $post->ID, 'medium' );
                ?>
                <article class="sas-ebay-card">
                    <div class="sas-ebay-card__img"><?php echo $thumb ? '<img src="' . esc_url($thumb) . '" alt="">' : '<span>No image</span>'; ?></div>
                    <div class="sas-ebay-card__body">
                        <?php echo sas_ebay_status_badge( $status ); ?>
                        <h2><?php echo esc_html( $product->get_name() ); ?></h2>
                        <dl class="sas-ebay-meta">
                            <dt>WooCommerce</dt><dd>#<?php echo esc_html( $post->ID ); ?></dd>
                            <dt>Category ID</dt><dd><?php echo $category_id ? '<code>' . esc_html($category_id) . '</code>' : 'Not selected'; ?></dd>
                            <dt>eBay price</dt><dd><?php echo $price !== '' ? '£' . esc_html( number_format( (float)$price, 2 ) ) : 'Not set'; ?></dd>
                            <dt>Postage</dt><dd><?php echo $shipping_mode === 'free' ? 'Free postage' : ( $shipping_cost !== '' ? '£' . esc_html(number_format((float)$shipping_cost,2)) : 'Not set' ); ?></dd>
                            <dt>Offer ID</dt><dd><?php echo $offer_id ? '<code>' . esc_html($offer_id) . '</code>' : 'None'; ?></dd>
                            <?php if ( $listing_id ) : ?><dt>Listing ID</dt><dd><code><?php echo esc_html($listing_id); ?></code></dd><?php endif; ?>
                        </dl>

                        <?php if ( empty( $validation['ok'] ) ) : ?>
                            <div class="sas-ebay-warning"><strong>Needs attention.</strong><?php if ( !empty($validation['missing']) ) echo '<br>Missing: ' . esc_html( implode(', ', $validation['missing']) ); ?></div>
                        <?php else : ?>
                            <div class="sas-ebay-ok"><strong>Required item specifics complete.</strong></div>
                        <?php endif; ?>

                        <div class="sas-ebay-actions">
                            <a class="button" href="<?php echo esc_url( get_edit_post_link( $post->ID, 'raw' ) ); ?>">Edit Product</a>
                            <a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_create_draft&product_id=' . $post->ID ), 'sas_ebay_create_draft_' . $post->ID ) ); ?>">Update eBay Draft</a>
                            <?php if ( $offer_id && $status !== 'published' && !empty($validation['ok']) ) : ?>
                                <a class="button" onclick="return confirm('Publish this listing live on eBay?')" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_publish_offer&product_id=' . $post->ID ), 'sas_ebay_publish_offer_' . $post->ID ) ); ?>">Publish Live</a>
                            <?php endif; ?>
                            <?php if ( $offer_id && $status === 'published' ) : ?>
                                <a class="button" onclick="return confirm('Withdraw this eBay listing?')" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_withdraw_offer&product_id=' . $post->ID ), 'sas_ebay_withdraw_offer_' . $post->ID ) ); ?>">Withdraw</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
