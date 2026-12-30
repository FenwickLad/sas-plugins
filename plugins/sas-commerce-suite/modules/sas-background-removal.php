<?php
/**
 * Plugin Name: SAS Background Removal
 * Description: Preserves original media and creates transparent-background derivatives for SAS Intake/Product images.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Background_Removal' ) ) {
final class SAS_Background_Removal {
    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 52 );
        add_action( 'admin_post_sas_bg_remove', array( __CLASS__, 'handle_remove' ) );
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
    }

    public static function menu() {
        add_submenu_page( 'woocommerce', 'SAS Background Removal', 'Background Removal', 'manage_woocommerce', 'sas-background-removal', array( __CLASS__, 'render' ) );
    }

    public static function routes() {
        register_rest_route( 'sas-intake/v1', '/media/(?P<id>\d+)/remove-background', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array( __CLASS__, 'rest_remove' ),
            'permission_callback' => function() { return current_user_can( 'manage_woocommerce' ); },
        ) );
    }

    private static function create_derivative( $attachment_id ) {
        $file = get_attached_file( $attachment_id );
        if ( ! $file || ! file_exists( $file ) ) { return new WP_Error( 'sas_bg_missing', 'Original media file not found.' ); }
        if ( ! class_exists( 'Imagick' ) ) { return new WP_Error( 'sas_bg_no_imagick', 'Imagick is required for the local background-removal engine.' ); }

        try {
            $img = new Imagick( $file );
            if ( method_exists( $img, 'setIteratorIndex' ) ) { $img->setIteratorIndex( 0 ); }
            $img->setImageFormat( 'png' );
            $img->setImageAlphaChannel( Imagick::ALPHACHANNEL_SET );
            $img->setOption( 'png:compression-level', '9' );
            // Local V1: make near-white backgrounds transparent. Originals are never changed.
            $white = new ImagickPixel( 'white' );
            $img->transparentPaintImage( $white, 0.0, 0.12 * Imagick::getQuantum(), false );

            $upload = wp_upload_dir();
            if ( ! empty( $upload['error'] ) ) { return new WP_Error( 'sas_bg_upload', $upload['error'] ); }
            $base = pathinfo( $file, PATHINFO_FILENAME );
            $target = trailingslashit( $upload['path'] ) . sanitize_file_name( $base . '-sas-bg-removed-' . time() . '.png' );
            $img->writeImage( $target );
            $img->clear();
            $img->destroy();

            $attachment = array(
                'post_mime_type' => 'image/png',
                'post_title' => sanitize_text_field( get_the_title( $attachment_id ) . ' - Background Removed' ),
                'post_content' => '',
                'post_status' => 'inherit',
            );
            $new_id = wp_insert_attachment( $attachment, $target );
            if ( is_wp_error( $new_id ) ) { return $new_id; }
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $metadata = wp_generate_attachment_metadata( $new_id, $target );
            wp_update_attachment_metadata( $new_id, $metadata );
            update_post_meta( $new_id, '_sas_bg_original_attachment_id', $attachment_id );
            update_post_meta( $attachment_id, '_sas_bg_clean_attachment_id', $new_id );
            update_post_meta( $attachment_id, '_sas_bg_processed_at', current_time( 'mysql' ) );
            return $new_id;
        } catch ( Exception $e ) {
            return new WP_Error( 'sas_bg_imagick', $e->getMessage() );
        }
    }

    public static function rest_remove( WP_REST_Request $request ) {
        $id = absint( $request['id'] );
        if ( ! wp_attachment_is_image( $id ) ) { return new WP_Error( 'sas_bg_not_image', 'Attachment is not an image.', array( 'status' => 400 ) ); }
        $new_id = self::create_derivative( $id );
        if ( is_wp_error( $new_id ) ) { return $new_id; }
        return rest_ensure_response( array(
            'ok' => true,
            'original_attachment_id' => $id,
            'clean_attachment_id' => $new_id,
            'clean_url' => wp_get_attachment_url( $new_id ),
        ) );
    }

    public static function handle_remove() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
        $id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0;
        check_admin_referer( 'sas_bg_remove_' . $id );
        $result = self::create_derivative( $id );
        update_option( 'sas_bg_notice', array(
            'type' => is_wp_error( $result ) ? 'error' : 'success',
            'message' => is_wp_error( $result ) ? $result->get_error_message() : 'Background-removed derivative created; original preserved.',
            'time' => time(),
        ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-background-removal' ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        $notice = get_option( 'sas_bg_notice', array() );
        $images = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image', 'posts_per_page' => 30, 'orderby' => 'date', 'order' => 'DESC' ) );
        ?>
        <div class="wrap"><h1>SAS Background Removal</h1>
        <p>Creates a transparent PNG derivative while keeping the original untouched. The local V1 removes near-white studio backgrounds and is wired to the Intake REST API.</p>
        <?php if ( is_array($notice) && !empty($notice['message']) && time()-(int)($notice['time']??0)<180 ) : ?><div class="notice <?php echo ($notice['type']??'')==='error'?'notice-error':'notice-success'; ?>"><p><?php echo esc_html($notice['message']); ?></p></div><?php update_option('sas_bg_notice',array(),false); endif; ?>
        <style>.sas-bg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px}.sas-bg-card{background:#fff;border:1px solid #dbe2ee;border-radius:12px;padding:12px}.sas-bg-card img{width:100%;height:180px;object-fit:contain;background:#f3f6fb;border-radius:8px}</style>
        <div class="sas-bg-grid"><?php foreach($images as $img): $id=$img->ID; $clean=absint(get_post_meta($id,'_sas_bg_clean_attachment_id',true)); ?><div class="sas-bg-card"><img src="<?php echo esc_url(wp_get_attachment_image_url($id,'medium')); ?>" alt=""><h3><?php echo esc_html(get_the_title($id)); ?></h3><p><?php echo $clean?'Clean derivative #'.esc_html($clean):'Not processed'; ?></p><a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_bg_remove&attachment_id='.$id),'sas_bg_remove_'.$id)); ?>">Remove Background</a></div><?php endforeach; ?></div></div>
        <?php
    }
}
SAS_Background_Removal::init();
}
