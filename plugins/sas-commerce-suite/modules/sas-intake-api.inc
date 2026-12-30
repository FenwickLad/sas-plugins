<?php
/**
 * Plugin Name: SAS Intake API
 * Description: Mobile-first authenticated intake API for creating SAS stock-intake records, uploading photos, and creating WooCommerce draft products.
 * Version: 0.1.1
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class SAS_Intake_API {
    const NS = 'sas-intake/v1';
    const OPT_KEY = 'sas_intake_api_key';

    public static function init() {
        add_action( 'init', array( __CLASS__, 'register_post_type' ) );
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
        add_action( 'admin_post_sas_intake_rotate_key', array( __CLASS__, 'rotate_key' ) );
        add_action( 'admin_post_sas_intake_create_test_item', array( __CLASS__, 'create_test_item' ) );
    }

    public static function register_post_type() {
        register_post_type( 'sas_intake_item', array(
            'labels' => array(
                'name' => 'SAS Intake',
                'singular_name' => 'SAS Intake Item',
            ),
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false,
            'supports' => array( 'title', 'editor', 'author', 'custom-fields' ),
            'capability_type' => 'post',
            'map_meta_cap' => true,
        ) );
    }

    private static function generate_key() {
        try {
            return 'sas_' . bin2hex( random_bytes( 24 ) );
        } catch ( Throwable $e ) {
            return 'sas_' . hash( 'sha256', uniqid( (string) mt_rand(), true ) . microtime( true ) );
        }
    }

    private static function ensure_key() {
        $key = get_option( self::OPT_KEY, '' );
        if ( ! is_string( $key ) || strlen( $key ) < 32 ) {
            $key = self::generate_key();
            update_option( self::OPT_KEY, $key, false );
        }
        return $key;
    }

    private static function current_key() {
        return (string) self::ensure_key();
    }

    public static function permission( WP_REST_Request $request ) {
        $provided = (string) $request->get_header( 'x-sas-intake-key' );
        if ( $provided === '' ) {
            $auth = (string) $request->get_header( 'authorization' );
            if ( stripos( $auth, 'Bearer ' ) === 0 ) $provided = trim( substr( $auth, 7 ) );
        }
        $expected = self::current_key();
        if ( $provided === '' || $expected === '' || ! hash_equals( $expected, $provided ) ) {
            return new WP_Error( 'sas_intake_unauthorized', 'Invalid or missing SAS Intake API key.', array( 'status' => 401 ) );
        }
        return true;
    }

    public static function register_routes() {
        register_rest_route( self::NS, '/status', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array( __CLASS__, 'status' ),
            'permission_callback' => array( __CLASS__, 'permission' ),
        ) );

        register_rest_route( self::NS, '/media', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array( __CLASS__, 'upload_media' ),
            'permission_callback' => array( __CLASS__, 'permission' ),
        ) );

        register_rest_route( self::NS, '/items', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'list_items' ),
                'permission_callback' => array( __CLASS__, 'permission' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'create_item' ),
                'permission_callback' => array( __CLASS__, 'permission' ),
            ),
        ) );

        register_rest_route( self::NS, '/items/(?P<id>\d+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array( __CLASS__, 'get_item' ),
            'permission_callback' => array( __CLASS__, 'permission' ),
        ) );

        register_rest_route( self::NS, '/items/(?P<id>\d+)/create-product', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array( __CLASS__, 'create_product_from_item' ),
            'permission_callback' => array( __CLASS__, 'permission' ),
        ) );
    }

    public static function status() {
        return rest_ensure_response( array(
            'ok' => true,
            'service' => 'SAS Intake API',
            'version' => '0.1.1',
            'woocommerce' => class_exists( 'WooCommerce' ),
            'media_upload' => true,
            'identify_only' => true,
            'draft_product_creation' => class_exists( 'WooCommerce' ),
            'server_time' => current_time( 'mysql' ),
        ) );
    }

    public static function upload_media( WP_REST_Request $request ) {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $files = $request->get_file_params();
        if ( empty( $files ) ) {
            return new WP_Error( 'sas_intake_no_files', 'No files were uploaded.', array( 'status' => 400 ) );
        }

        $normalised = array();
        foreach ( $files as $file ) {
            if ( isset( $file['name'] ) && is_array( $file['name'] ) ) {
                foreach ( $file['name'] as $i => $name ) {
                    $normalised[] = array(
                        'name' => $name,
                        'type' => $file['type'][$i] ?? '',
                        'tmp_name' => $file['tmp_name'][$i] ?? '',
                        'error' => $file['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $file['size'][$i] ?? 0,
                    );
                }
            } else {
                $normalised[] = $file;
            }
        }

        if ( count( $normalised ) > 10 ) {
            return new WP_Error( 'sas_intake_too_many_files', 'Maximum 10 photos per upload request.', array( 'status' => 400 ) );
        }

        $allowed = array( 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif' );
        $results = array();

        foreach ( $normalised as $index => $file ) {
            if ( ! empty( $file['error'] ) ) {
                $results[] = array( 'ok' => false, 'name' => $file['name'] ?? '', 'error' => 'Upload error code ' . intval( $file['error'] ) );
                continue;
            }
            if ( ! empty( $file['size'] ) && intval( $file['size'] ) > 20 * 1024 * 1024 ) {
                $results[] = array( 'ok' => false, 'name' => $file['name'] ?? '', 'error' => 'File exceeds 20 MB.' );
                continue;
            }
            $type = $file['type'] ?? '';
            if ( $type && ! in_array( $type, $allowed, true ) ) {
                $results[] = array( 'ok' => false, 'name' => $file['name'] ?? '', 'error' => 'Unsupported image type.' );
                continue;
            }

            $field_name = 'sas_intake_upload_' . $index;
            $_FILES[$field_name] = $file;
            $attachment_id = media_handle_upload( $field_name, 0, array(
                'post_title' => sanitize_text_field( pathinfo( $file['name'] ?? 'SAS Intake Photo', PATHINFO_FILENAME ) ),
                'post_content' => '',
                'post_status' => 'inherit',
            ) );
            unset( $_FILES[$field_name] );

            if ( is_wp_error( $attachment_id ) ) {
                $results[] = array( 'ok' => false, 'name' => $file['name'] ?? '', 'error' => $attachment_id->get_error_message() );
                continue;
            }
            update_post_meta( $attachment_id, '_sas_intake_original', 1 );
            $results[] = array(
                'ok' => true,
                'attachment_id' => $attachment_id,
                'url' => wp_get_attachment_url( $attachment_id ),
                'name' => basename( get_attached_file( $attachment_id ) ),
            );
        }

        return rest_ensure_response( array( 'files' => $results ) );
    }

    private static function sanitise_attachment_ids( $ids ) {
        if ( ! is_array( $ids ) ) return array();
        $out = array();
        foreach ( $ids as $id ) {
            $id = absint( $id );
            if ( $id && get_post_type( $id ) === 'attachment' ) $out[] = $id;
        }
        return array_values( array_unique( $out ) );
    }

    private static function derived_title( $title_hint, $notes ) {
        $title_hint = trim( sanitize_text_field( $title_hint ) );
        if ( $title_hint !== '' ) return mb_substr( $title_hint, 0, 120 );
        $notes = trim( wp_strip_all_tags( (string) $notes ) );
        if ( $notes !== '' ) {
            $parts = preg_split( '/[\r\n\.]+/', $notes );
            $first = is_array( $parts ) && isset( $parts[0] ) ? $parts[0] : $notes;
            return mb_substr( trim( $first ), 0, 100 );
        }
        return 'SAS Intake Item ' . current_time( 'Y-m-d H:i' );
    }

    public static function create_item( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        if ( ! is_array( $data ) || empty( $data ) ) $data = $request->get_params();

        $mode = sanitize_key( $data['mode'] ?? 'create_draft' );
        if ( ! in_array( $mode, array( 'identify_only', 'create_draft' ), true ) ) $mode = 'create_draft';

        $notes = isset( $data['notes'] ) ? sanitize_textarea_field( $data['notes'] ) : '';
        $title_hint = isset( $data['title_hint'] ) ? sanitize_text_field( $data['title_hint'] ) : '';
        $condition = isset( $data['condition'] ) ? sanitize_text_field( $data['condition'] ) : '';
        $location = isset( $data['location'] ) ? sanitize_text_field( $data['location'] ) : 'Stella Gill Industrial Estate, Chester-le-Street DH2 2RH';
        $sale_type = isset( $data['sale_type'] ) ? sanitize_key( $data['sale_type'] ) : 'buy_it_now';
        $quantity = isset( $data['quantity'] ) ? min( 9999, max( 1, absint( $data['quantity'] ) ) ) : 1;
        $attachment_ids = self::sanitise_attachment_ids( $data['attachment_ids'] ?? array() );

        if ( $notes === '' && $title_hint === '' && empty( $attachment_ids ) ) {
            return new WP_Error( 'sas_intake_empty_item', 'Provide at least notes, a title hint, or one photo.', array( 'status' => 400 ) );
        }

        $title = self::derived_title( $title_hint, $notes );
        $item_id = wp_insert_post( array(
            'post_type' => 'sas_intake_item',
            'post_status' => 'publish',
            'post_title' => $title,
            'post_content' => $notes,
        ), true );
        if ( is_wp_error( $item_id ) ) return $item_id;

        update_post_meta( $item_id, '_sas_intake_mode', $mode );
        update_post_meta( $item_id, '_sas_intake_status', 'captured' );
        update_post_meta( $item_id, '_sas_intake_condition', $condition );
        update_post_meta( $item_id, '_sas_intake_location', $location );
        update_post_meta( $item_id, '_sas_intake_sale_type', $sale_type );
        update_post_meta( $item_id, '_sas_intake_quantity', $quantity );
        update_post_meta( $item_id, '_sas_intake_attachment_ids', $attachment_ids );
        update_post_meta( $item_id, '_sas_intake_source', 'mobile_api' );
        update_post_meta( $item_id, '_sas_intake_captured_at', current_time( 'mysql' ) );

        $product = null;
        if ( $mode === 'create_draft' ) {
            $product = self::build_product( $item_id );
            if ( is_wp_error( $product ) ) {
                update_post_meta( $item_id, '_sas_intake_status', 'captured_product_error' );
                update_post_meta( $item_id, '_sas_intake_last_error', $product->get_error_message() );
                return new WP_Error( 'sas_intake_product_failed', 'Intake item was saved, but draft product creation failed: ' . $product->get_error_message(), array( 'status' => 500, 'item_id' => $item_id ) );
            }
        }

        return rest_ensure_response( array(
            'ok' => true,
            'item_id' => $item_id,
            'mode' => $mode,
            'status' => get_post_meta( $item_id, '_sas_intake_status', true ),
            'product_id' => is_array( $product ) ? ( $product['product_id'] ?? null ) : null,
            'edit_url' => is_array( $product ) && ! empty( $product['product_id'] ) ? get_edit_post_link( $product['product_id'], 'raw' ) : null,
        ) );
    }

    private static function build_product( $item_id ) {
        if ( ! class_exists( 'WooCommerce' ) ) return new WP_Error( 'sas_intake_no_woocommerce', 'WooCommerce is not available.' );

        $item = get_post( $item_id );
        if ( ! $item || $item->post_type !== 'sas_intake_item' ) return new WP_Error( 'sas_intake_missing', 'Intake item not found.' );

        $existing = absint( get_post_meta( $item_id, '_sas_intake_product_id', true ) );
        if ( $existing && get_post_type( $existing ) === 'product' ) {
            return array( 'product_id' => $existing, 'existing' => true );
        }

        $condition = (string) get_post_meta( $item_id, '_sas_intake_condition', true );
        $location = (string) get_post_meta( $item_id, '_sas_intake_location', true );
        $sale_type = (string) get_post_meta( $item_id, '_sas_intake_sale_type', true );
        $attachments = self::sanitise_attachment_ids( get_post_meta( $item_id, '_sas_intake_attachment_ids', true ) );

        $description_parts = array();
        if ( trim( $item->post_content ) !== '' ) $description_parts[] = '<p>' . nl2br( esc_html( $item->post_content ) ) . '</p>';
        if ( $condition !== '' ) $description_parts[] = '<p><strong>Condition notes:</strong> ' . esc_html( $condition ) . '</p>';
        if ( $location !== '' ) $description_parts[] = '<p><strong>Location:</strong> ' . esc_html( $location ) . '</p>';
        $description_parts[] = '<p><em>Draft created automatically from SAS Intake. Identification, specifications, pricing and final copy require review.</em></p>';

        $product_id = wp_insert_post( array(
            'post_type' => 'product',
            'post_status' => 'draft',
            'post_title' => $item->post_title,
            'post_content' => implode( "\n", $description_parts ),
            'post_excerpt' => $item->post_content ? mb_substr( wp_strip_all_tags( $item->post_content ), 0, 300 ) : '',
        ), true );
        if ( is_wp_error( $product_id ) ) return $product_id;

        wp_set_object_terms( $product_id, 'simple', 'product_type' );
        update_post_meta( $product_id, '_sas_intake_item_id', $item_id );
        update_post_meta( $product_id, '_sas_intake_review_required', 1 );
        update_post_meta( $product_id, '_sas_sale_type_preference', $sale_type );
        $qty = max( 1, absint( get_post_meta( $item_id, '_sas_intake_quantity', true ) ) ?: 1 );
        update_post_meta( $product_id, '_stock_status', 'instock' );
        update_post_meta( $product_id, '_manage_stock', 'yes' ); // track stock so each sale (site or eBay) counts down
        update_post_meta( $product_id, '_stock', $qty );

        if ( ! empty( $attachments ) ) {
            set_post_thumbnail( $product_id, $attachments[0] );
            if ( count( $attachments ) > 1 ) {
                update_post_meta( $product_id, '_product_image_gallery', implode( ',', array_slice( $attachments, 1 ) ) );
            }
            foreach ( $attachments as $attachment_id ) wp_update_post( array( 'ID' => $attachment_id, 'post_parent' => $product_id ) );
        }

        update_post_meta( $item_id, '_sas_intake_product_id', $product_id );
        update_post_meta( $item_id, '_sas_intake_status', 'draft_product_created' );
        update_post_meta( $item_id, '_sas_intake_product_created_at', current_time( 'mysql' ) );

        return array( 'product_id' => $product_id, 'existing' => false );
    }

    public static function create_product_from_item( WP_REST_Request $request ) {
        $item_id = absint( $request['id'] );
        $result = self::build_product( $item_id );
        if ( is_wp_error( $result ) ) return $result;
        return rest_ensure_response( array( 'ok' => true ) + $result );
    }

    private static function item_payload( $item_id ) {
        $post = get_post( $item_id );
        if ( ! $post || $post->post_type !== 'sas_intake_item' ) return null;
        $attachments = self::sanitise_attachment_ids( get_post_meta( $item_id, '_sas_intake_attachment_ids', true ) );
        $images = array();
        foreach ( $attachments as $attachment_id ) {
            $images[] = array( 'attachment_id' => $attachment_id, 'url' => wp_get_attachment_url( $attachment_id ) );
        }
        return array(
            'item_id' => $item_id,
            'title' => get_the_title( $item_id ),
            'notes' => $post->post_content,
            'mode' => get_post_meta( $item_id, '_sas_intake_mode', true ),
            'status' => get_post_meta( $item_id, '_sas_intake_status', true ),
            'condition' => get_post_meta( $item_id, '_sas_intake_condition', true ),
            'location' => get_post_meta( $item_id, '_sas_intake_location', true ),
            'sale_type' => get_post_meta( $item_id, '_sas_intake_sale_type', true ),
            'product_id' => absint( get_post_meta( $item_id, '_sas_intake_product_id', true ) ),
            'images' => $images,
            'captured_at' => get_post_meta( $item_id, '_sas_intake_captured_at', true ),
        );
    }

    public static function get_item( WP_REST_Request $request ) {
        $payload = self::item_payload( absint( $request['id'] ) );
        if ( ! $payload ) return new WP_Error( 'sas_intake_not_found', 'Intake item not found.', array( 'status' => 404 ) );
        return rest_ensure_response( $payload );
    }

    public static function list_items( WP_REST_Request $request ) {
        $date = sanitize_text_field( $request->get_param( 'date' ) ?: current_time( 'Y-m-d' ) );
        $status = sanitize_key( $request->get_param( 'status' ) ?: '' );
        $limit = min( 100, max( 1, absint( $request->get_param( 'limit' ) ?: 50 ) ) );

        $args = array(
            'post_type' => 'sas_intake_item',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'orderby' => 'date',
            'order' => 'DESC',
            'date_query' => array( array( 'after' => $date . ' 00:00:00', 'before' => $date . ' 23:59:59', 'inclusive' => true ) ),
        );
        if ( $status ) $args['meta_query'] = array( array( 'key' => '_sas_intake_status', 'value' => $status ) );

        $query = new WP_Query( $args );
        $items = array();
        foreach ( $query->posts as $post ) {
            $payload = self::item_payload( $post->ID );
            if ( $payload ) $items[] = $payload;
        }
        return rest_ensure_response( array( 'date' => $date, 'count' => count( $items ), 'items' => $items ) );
    }

    public static function admin_menu() {
        add_submenu_page( 'woocommerce', 'SAS Intake API', 'SAS Intake API', 'manage_woocommerce', 'sas-intake-api', array( __CLASS__, 'render_admin' ) );
        add_submenu_page( 'woocommerce', 'SAS Intake Queue', 'Intake Queue', 'manage_woocommerce', 'sas-intake-queue', array( __CLASS__, 'render_queue' ) );
    }

    public static function rotate_key() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_intake_rotate_key' );
        $key = self::generate_key();
        update_option( self::OPT_KEY, $key, false );
        update_option( 'sas_intake_api_key_last_rotated', current_time( 'mysql' ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-intake-api&rotated=1' ) );
        exit;
    }

    public static function create_test_item() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_intake_create_test_item' );
        $request = new WP_REST_Request( 'POST', '/' . self::NS . '/items' );
        $request->set_header( 'x-sas-intake-key', self::current_key() );
        $request->set_body_params( array(
            'mode' => 'identify_only',
            'title_hint' => 'SAS Intake API Test Item',
            'notes' => 'Test intake record created from WordPress admin. Safe to delete.',
        ) );
        self::create_item( $request );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-intake-api&tested=1' ) );
        exit;
    }

    public static function render_admin() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $key = self::current_key();
        $status_url = rest_url( self::NS . '/status' );
        $media_url = rest_url( self::NS . '/media' );
        $items_url = rest_url( self::NS . '/items' );
        ?>
        <div class="wrap">
            <h1>SAS Intake API</h1>
            <p>Authenticated mobile intake service for SAS. This API is intended for the Android/PWA uploader and is separate from the normal WordPress admin REST endpoints.</p>
            <?php if ( isset($_GET['rotated']) ) : ?><div class="notice notice-success"><p>API key rotated. Update any connected app before its next request.</p></div><?php endif; ?>
            <?php if ( isset($_GET['tested']) ) : ?><div class="notice notice-success"><p>Test intake item created.</p></div><?php endif; ?>
            <table class="widefat striped" style="max-width:1000px;margin:20px 0"><tbody>
                <tr><th style="width:220px">Status endpoint</th><td><code><?php echo esc_html( $status_url ); ?></code></td></tr>
                <tr><th>Photo upload endpoint</th><td><code><?php echo esc_html( $media_url ); ?></code></td></tr>
                <tr><th>Items endpoint</th><td><code><?php echo esc_html( $items_url ); ?></code></td></tr>
                <tr><th>Authentication header</th><td><code>X-SAS-Intake-Key</code> or <code>Authorization: Bearer &lt;key&gt;</code></td></tr>
                <tr><th>API key</th><td><input id="sas-intake-key" type="password" readonly value="<?php echo esc_attr( $key ); ?>" class="regular-text" style="width:520px;max-width:100%"> <button type="button" class="button" onclick="var f=document.getElementById('sas-intake-key'); f.type=f.type==='password'?'text':'password'; this.textContent=f.type==='password'?'Show':'Hide';">Show</button><p class="description">Treat this like a password. The future mobile app will store it securely on the device.</p></td></tr>
                <tr><th>Last key rotation</th><td><?php echo esc_html( get_option( 'sas_intake_api_key_last_rotated', 'Initial key' ) ); ?></td></tr>
            </tbody></table>
            <p>
                <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=sas_intake_rotate_key'), 'sas_intake_rotate_key' ) ); ?>" onclick="return confirm('Rotate the Intake API key? Existing apps will stop working until updated.')">Rotate API Key</a>
                <a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=sas_intake_create_test_item'), 'sas_intake_create_test_item' ) ); ?>">Create Safe Test Intake Item</a>
            </p>
        </div>
        <?php
    }

    public static function render_queue() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $request = new WP_REST_Request( 'GET', '/' . self::NS . '/items' );
        $request->set_param( 'date', current_time( 'Y-m-d' ) );
        $response = self::list_items( $request );
        $data = $response instanceof WP_REST_Response ? $response->get_data() : array();
        $items = $data['items'] ?? array();
        ?>
        <div class="wrap"><h1>SAS Intake Queue</h1><p>Items captured today through the SAS Intake API.<?php if ( class_exists( 'SAS_Ebay_Prepare' ) ) : ?> <a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_prepare_today' ), 'sas_ebay_prepare_today' ) ); ?>">Prepare all today's drafts for eBay</a><?php endif; ?></p><?php if ( isset( $_GET['sas_prep_queued'] ) ) echo '<div class="notice notice-success"><p>' . (int) $_GET['sas_prep_queued'] . ' item(s) queued for eBay preparation. They are done one at a time (about 30 seconds each); refresh this page to follow progress. Nothing is published.</p></div>'; ?><?php if ( isset( $_GET['sas_hint_added'] ) ) echo '<div class="notice notice-success"><p>Correction saved. The item is being researched again and will be re-prepared for eBay in about a minute.</p></div>'; ?><?php if ( isset( $_GET['sas_prices_applied'] ) ) echo $_GET['sas_prices_applied'] ? '<div class="notice notice-success"><p>Suggested prices applied to the draft product.</p></div>' : '<div class="notice notice-warning"><p>No researched price to apply for that item.</p></div>'; ?>
        <style>.sas-intake-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:18px}.sas-intake-card{background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:18px;box-shadow:0 8px 24px rgba(7,23,71,.06)}.sas-intake-card img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:8px;background:#f3f6fb}.sas-intake-card h2{font-size:18px;margin:12px 0 6px}.sas-intake-meta{font-size:13px;color:#475467;line-height:1.7}</style>
        <?php if ( !$items ) : ?><div class="notice notice-info"><p>No intake items captured today.</p></div><?php else : ?><div class="sas-intake-grid">
        <?php foreach($items as $item): $first=$item['images'][0]['url']??''; ?>
            <article class="sas-intake-card"><?php if($first): ?><img src="<?php echo esc_url($first); ?>" alt=""><?php endif; ?><h2><?php echo esc_html($item['title']); ?></h2><div class="sas-intake-meta">Mode: <?php echo esc_html($item['mode']); ?><br>Quantity: <?php echo (int) ( get_post_meta( (int) $item['item_id'], '_sas_intake_quantity', true ) ?: 1 ); ?><br>Status: <?php echo esc_html($item['status']); ?><br><?php if(!empty($item['product_id'])): ?>Product: <a href="<?php echo esc_url(get_edit_post_link($item['product_id'],'raw')); ?>">#<?php echo esc_html($item['product_id']); ?></a><?php endif; ?></div><?php if ( class_exists( 'SAS_Intake_AI_Processor' ) ) echo SAS_Intake_AI_Processor::pricing_panel( (int) $item['item_id'], (int) ( $item['product_id'] ?? 0 ) ); if ( class_exists( 'SAS_Ebay_Prepare' ) && ! empty( $item['product_id'] ) && $item['status'] === 'ai_ready' ) echo SAS_Ebay_Prepare::panel( (int) $item['product_id'] ); ?></article>
        <?php endforeach; ?></div><?php endif; ?></div>
        <?php
    }
}

SAS_Intake_API::init();
