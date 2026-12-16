<?php
defined('ABSPATH') || exit;

final class SAS_EBay_Product_Importer {
    private const OPTION_JOBS = 'sas_ebay_product_import_jobs_v1';
    private const ACTION_IMAGE = 'sas_ebay_import_product_image';
    private const ACTION_FINALIZE = 'sas_ebay_finalize_product_images';
    private const GROUP = 'sas-ebay-product-import';
    private const IMAGE_GENERATION = 2;

    private static $instance = null;
    private $mappings = [];

    public static function instance(): self {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->mappings = $this->load_mappings();

        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_sas_ebay_import_all', [$this, 'start_all']);
        add_action('admin_post_sas_ebay_import_one', [$this, 'start_one']);
        add_action(
            'admin_post_sas_ebay_cleanup_legacy_images',
            [$this, 'cleanup_legacy_images']
        );

        add_action(self::ACTION_IMAGE, [$this, 'import_image'], 10, 4);
        add_action(self::ACTION_FINALIZE, [$this, 'finalize'], 10, 2);
    }

    private function load_mappings(): array {
        $path = SAS_EBAY_IMPORT_DIR . 'data/mappings.json';
        if (!file_exists($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function menu(): void {
        add_submenu_page(
            'woocommerce',
            'SAS eBay Product Import',
            'eBay Product Import',
            'manage_woocommerce',
            'sas-ebay-product-import',
            [$this, 'render']
        );
    }

    public function assets(string $hook): void {
        if ($hook !== 'woocommerce_page_sas-ebay-product-import') {
            return;
        }

        wp_enqueue_style(
            'sas-ebay-product-import',
            SAS_EBAY_IMPORT_URL . 'assets/admin.css',
            [],
            SAS_EBAY_IMPORT_VERSION
        );
    }

    public function start_all(): void {
        $this->check_access('sas_ebay_import_all');

        $started = 0;
        $errors = [];

        foreach (array_keys($this->mappings) as $product_id) {
            try {
                $this->start_product((int) $product_id);
                $started++;
            } catch (Throwable $error) {
                $errors[] = sprintf(
                    'Product %d: %s',
                    (int) $product_id,
                    $error->getMessage()
                );
            }
        }

        $message = sprintf(
            'Started eBay content and image import for %d product(s).',
            $started
        );

        if ($errors) {
            $message .= ' ' . implode(' | ', $errors);
        }

        $this->redirect($message, $errors ? 'warning' : 'success');
    }

    public function start_one(): void {
        $product_id = isset($_POST['product_id'])
            ? absint($_POST['product_id'])
            : 0;

        $this->check_access('sas_ebay_import_one_' . $product_id);

        try {
            $this->start_product($product_id);
            $this->redirect(
                sprintf('Started eBay import for product %d.', $product_id),
                'success'
            );
        } catch (Throwable $error) {
            $this->redirect(
                sprintf(
                    'Could not start product %d: %s',
                    $product_id,
                    $error->getMessage()
                ),
                'error'
            );
        }
    }

    private function start_product(int $product_id): void {
        $key = (string) $product_id;
        if (empty($this->mappings[$key]) || !is_array($this->mappings[$key])) {
            throw new RuntimeException('No approved eBay mapping exists.');
        }

        $mapping = $this->mappings[$key];
        $product = wc_get_product($product_id);

        if (!$product) {
            throw new RuntimeException('The WooCommerce product was not found.');
        }

        $description_file = SAS_EBAY_IMPORT_DIR . 'data/product-' . $product_id . '.html';
        if (!file_exists($description_file)) {
            throw new RuntimeException('The approved product description file is missing.');
        }

        $description = (string) file_get_contents($description_file);
        if (trim($description) === '') {
            throw new RuntimeException('The approved product description is empty.');
        }

        // Deliberately preserve name, type, SKU, price, stock, category and status.
        $product->set_description(wp_kses_post($description));
        $product->set_short_description(
            wp_kses_post((string) ($mapping['short_description'] ?? ''))
        );
        $product->save();

        update_post_meta($product_id, '_sas_ebay_item_id', sanitize_text_field((string) $mapping['item_id']));
        update_post_meta($product_id, '_sas_ebay_url', esc_url_raw((string) $mapping['url']));
        update_post_meta($product_id, '_sas_ebay_listing_title', sanitize_text_field((string) $mapping['listing_title']));
        update_post_meta($product_id, '_sas_ebay_listing_subtitle', sanitize_text_field((string) $mapping['subtitle']));
        update_post_meta($product_id, '_sas_ebay_content_synced_at', gmdate(DATE_ATOM));

        $images = array_values(array_filter(
            array_map('esc_url_raw', (array) ($mapping['images'] ?? []))
        ));

        $jobs = $this->jobs();
        $previous_images = array_values(array_unique(array_filter(array_merge(
            [(int) get_post_thumbnail_id($product_id)],
            array_map(
                'absint',
                explode(',', (string) get_post_meta(
                    $product_id,
                    '_product_image_gallery',
                    true
                ))
            )
        ))));

        $jobs[$key] = [
            'product_id' => $product_id,
            'item_id' => sanitize_text_field((string) $mapping['item_id']),
            'status' => $images ? 'queued' : 'complete',
            'image_generation' => self::IMAGE_GENERATION,
            'total' => count($images),
            'processed' => [],
            'attachments' => [],
            'previous_attachments' => $previous_images,
            'errors' => [],
            'started_at' => gmdate(DATE_ATOM),
            'updated_at' => gmdate(DATE_ATOM),
            'finalize_attempts' => 0,
        ];
        $this->save_jobs($jobs);

        foreach ($images as $index => $url) {
            $this->enqueue_async(
                self::ACTION_IMAGE,
                [$product_id, (string) $mapping['item_id'], (int) $index, $url]
            );
        }

        if ($images) {
            $this->schedule_finalize($product_id, (string) $mapping['item_id'], 30);
        }
    }

    public function import_image(
        int $product_id,
        string $item_id,
        int $index,
        string $url
    ): void {
        $jobs = $this->jobs();
        $key = (string) $product_id;

        if (empty($jobs[$key])) {
            return;
        }

        if (array_key_exists((string) $index, (array) $jobs[$key]['processed'])) {
            return;
        }

        $attachment_id = 0;
        $error_message = '';

        try {
            if (!$this->valid_image_url($url)) {
                throw new RuntimeException('The image URL is not an approved eBay image URL.');
            }

            $attachment_id = $this->find_attachment(
                $url,
                $item_id,
                $index
            );

            if (!$attachment_id) {
                $attachment_id = $this->download_unique_image(
                    $product_id,
                    $item_id,
                    $index,
                    $url
                );
            }

            $this->offload_to_r2($attachment_id);
        } catch (Throwable $error) {
            $error_message = $error->getMessage();
        }

        $jobs = $this->jobs();
        if (empty($jobs[$key])) {
            return;
        }

        $jobs[$key]['processed'][(string) $index] = true;

        if ($attachment_id) {
            $jobs[$key]['attachments'][(string) $index] = $attachment_id;
        }

        if ($error_message) {
            $jobs[$key]['errors'][(string) $index] = sanitize_text_field($error_message);
        }

        $jobs[$key]['status'] = 'processing';
        $jobs[$key]['updated_at'] = gmdate(DATE_ATOM);
        $this->save_jobs($jobs);
    }

    public function finalize(int $product_id, string $item_id): void {
        $jobs = $this->jobs();
        $key = (string) $product_id;

        if (empty($jobs[$key])) {
            return;
        }

        $job = $jobs[$key];
        $processed = count((array) ($job['processed'] ?? []));
        $total = (int) ($job['total'] ?? 0);

        if ($processed < $total) {
            $attempts = (int) ($job['finalize_attempts'] ?? 0) + 1;
            $jobs[$key]['finalize_attempts'] = $attempts;
            $jobs[$key]['updated_at'] = gmdate(DATE_ATOM);
            $this->save_jobs($jobs);

            if ($attempts < 120) {
                $this->schedule_finalize($product_id, $item_id, 30);
            } else {
                $jobs = $this->jobs();
                $jobs[$key]['status'] = 'partial';
                $jobs[$key]['errors']['finalize'] = 'Timed out waiting for all image actions.';
                $jobs[$key]['updated_at'] = gmdate(DATE_ATOM);
                $this->save_jobs($jobs);
            }
            return;
        }

        $attachments = (array) ($job['attachments'] ?? []);
        uksort($attachments, static function ($a, $b): int {
            return (int) $a <=> (int) $b;
        });

        $ids = array_values(array_unique(array_filter(array_map(
            'absint',
            $attachments
        ))));

        if ($ids) {
            set_post_thumbnail($product_id, $ids[0]);

            update_post_meta(
                $product_id,
                '_product_image_gallery',
                implode(',', array_slice($ids, 1))
            );
        }

        update_post_meta($product_id, '_sas_ebay_images_synced_at', gmdate(DATE_ATOM));
        update_post_meta($product_id, '_sas_ebay_image_count', count($ids));
        update_post_meta(
            $product_id,
            '_sas_ebay_image_generation',
            self::IMAGE_GENERATION
        );
        update_post_meta(
            $product_id,
            '_sas_ebay_previous_image_ids',
            array_values(array_unique(array_filter(array_map(
                'absint',
                (array) ($job['previous_attachments'] ?? [])
            ))))
        );

        $jobs = $this->jobs();
        $jobs[$key]['status'] = empty($jobs[$key]['errors']) ? 'complete' : 'partial';
        $jobs[$key]['updated_at'] = gmdate(DATE_ATOM);
        $jobs[$key]['completed_at'] = gmdate(DATE_ATOM);
        $this->save_jobs($jobs);
    }

    private function offload_to_r2(int $attachment_id): void {
        if (!class_exists('SAS_BS_R2')) {
            return;
        }

        $r2 = SAS_BS_R2::instance();
        if (!method_exists($r2, 'configured') || !$r2->configured()) {
            return;
        }

        $map = get_post_meta($attachment_id, '_sas_r2_map', true);
        if (is_array($map) && !empty($map['full']['url'])) {
            return;
        }

        $result = $r2->offload_attachment($attachment_id);
        if (is_wp_error($result)) {
            update_post_meta(
                $attachment_id,
                '_sas_ebay_r2_error',
                $result->get_error_message()
            );
            throw new RuntimeException(
                'Image downloaded, but R2 offload failed: ' .
                $result->get_error_message()
            );
        }

        delete_post_meta($attachment_id, '_sas_ebay_r2_error');
    }

    private function valid_image_url(string $url): bool {
        $parts = wp_parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'i.ebayimg.com'
            && strpos((string) ($parts['path'] ?? ''), '/images/g/') === 0;
    }

    private function download_unique_image(
        int $product_id,
        string $item_id,
        int $index,
        string $url
    ): int {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $temporary_file = download_url($url, 60);
        if (is_wp_error($temporary_file)) {
            throw new RuntimeException($temporary_file->get_error_message());
        }

        $extension = strtolower((string) pathinfo(
            (string) wp_parse_url($url, PHP_URL_PATH),
            PATHINFO_EXTENSION
        ));

        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $extension = 'webp';
        }

        $filename = sprintf(
            'sas-ebay-%s-%02d.%s',
            preg_replace('/[^0-9]/', '', $item_id),
            $index + 1,
            $extension
        );

        $file_array = [
            'name' => $filename,
            'tmp_name' => $temporary_file,
        ];

        $product = wc_get_product($product_id);
        $title = $product
            ? $product->get_name()
            : 'eBay product image';

        $attachment_id = media_handle_sideload(
            $file_array,
            $product_id,
            $title
        );

        if (is_wp_error($attachment_id)) {
            @unlink($temporary_file);
            throw new RuntimeException($attachment_id->get_error_message());
        }

        $attachment_id = (int) $attachment_id;

        update_post_meta(
            $attachment_id,
            '_sas_ebay_source_image_url',
            esc_url_raw($url)
        );
        update_post_meta(
            $attachment_id,
            '_sas_ebay_item_id',
            sanitize_text_field($item_id)
        );
        update_post_meta(
            $attachment_id,
            '_sas_ebay_image_order',
            $index
        );
        update_post_meta(
            $attachment_id,
            '_sas_ebay_unique_filename',
            1
        );
        update_post_meta(
            $attachment_id,
            '_sas_ebay_image_generation',
            self::IMAGE_GENERATION
        );

        return $attachment_id;
    }

    private function find_attachment(
        string $url,
        string $item_id,
        int $index
    ): int {
        $query = new WP_Query([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'fields' => 'ids',
            'posts_per_page' => 1,
            'meta_query' => [
                'relation' => 'AND',
                [
                    'key' => '_sas_ebay_source_image_url',
                    'value' => esc_url_raw($url),
                    'compare' => '=',
                ],
                [
                    'key' => '_sas_ebay_item_id',
                    'value' => sanitize_text_field($item_id),
                    'compare' => '=',
                ],
                [
                    'key' => '_sas_ebay_image_order',
                    'value' => $index,
                    'compare' => '=',
                    'type' => 'NUMERIC',
                ],
                [
                    'key' => '_sas_ebay_image_generation',
                    'value' => self::IMAGE_GENERATION,
                    'compare' => '=',
                    'type' => 'NUMERIC',
                ],
            ],
            'no_found_rows' => true,
        ]);

        return (int) ($query->posts[0] ?? 0);
    }

    private function enqueue_async(string $hook, array $args): void {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action($hook, $args, self::GROUP, false);
            return;
        }

        wp_schedule_single_event(time() + 1, $hook, $args);
    }

    private function schedule_finalize(
        int $product_id,
        string $item_id,
        int $delay
    ): void {
        $args = [$product_id, $item_id];

        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                time() + max(1, $delay),
                self::ACTION_FINALIZE,
                $args,
                self::GROUP,
                false
            );
            return;
        }

        wp_schedule_single_event(
            time() + max(1, $delay),
            self::ACTION_FINALIZE,
            $args
        );
    }


    private function current_product_image_ids(): array {
        $ids = [];

        foreach (array_keys($this->mappings) as $product_id) {
            $product_id = (int) $product_id;
            $featured = (int) get_post_thumbnail_id($product_id);

            if ($featured) {
                $ids[] = $featured;
            }

            $gallery = array_filter(array_map(
                'absint',
                explode(
                    ',',
                    (string) get_post_meta(
                        $product_id,
                        '_product_image_gallery',
                        true
                    )
                )
            ));

            $ids = array_merge($ids, $gallery);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function attachment_used_elsewhere(
        int $attachment_id,
        array $current_product_ids
    ): bool {
        global $wpdb;

        $featured_owner = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT post_id
                 FROM {$wpdb->postmeta}
                 WHERE meta_key = '_thumbnail_id'
                   AND meta_value = %d
                 LIMIT 1",
                $attachment_id
            )
        );

        if ($featured_owner && !in_array($featured_owner, $current_product_ids, true)) {
            return true;
        }

        $gallery_owner = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT post_id
                 FROM {$wpdb->postmeta}
                 WHERE meta_key = '_product_image_gallery'
                   AND FIND_IN_SET(%d, meta_value)
                 LIMIT 1",
                $attachment_id
            )
        );

        return $gallery_owner && !in_array($gallery_owner, $current_product_ids, true);
    }

    private function legacy_image_scan(): array {
        $current_ids = $this->current_product_image_ids();
        $current_lookup = array_fill_keys($current_ids, true);
        $current_product_ids = array_map('intval', array_keys($this->mappings));

        $query = new WP_Query([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'fields' => 'ids',
            'posts_per_page' => -1,
            'meta_query' => [
                [
                    'key' => '_sas_ebay_source_image_url',
                    'compare' => 'EXISTS',
                ],
            ],
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);

        $candidates = [];
        $protected = [];
        $current = [];

        foreach ($query->posts as $attachment_id) {
            $attachment_id = (int) $attachment_id;
            $generation = (int) get_post_meta(
                $attachment_id,
                '_sas_ebay_image_generation',
                true
            );
            $item_id = sanitize_text_field((string) get_post_meta(
                $attachment_id,
                '_sas_ebay_item_id',
                true
            ));
            $source_url = esc_url_raw((string) get_post_meta(
                $attachment_id,
                '_sas_ebay_source_image_url',
                true
            ));
            $file = get_attached_file($attachment_id);

            $row = [
                'id' => $attachment_id,
                'generation' => $generation,
                'item_id' => $item_id,
                'source_url' => $source_url,
                'file' => $file ? wp_basename($file) : '',
                'r2_map' => get_post_meta(
                    $attachment_id,
                    '_sas_r2_map',
                    true
                ),
            ];

            if (isset($current_lookup[$attachment_id])) {
                $current[] = $row;
                continue;
            }

            if ($this->attachment_used_elsewhere(
                $attachment_id,
                $current_product_ids
            )) {
                $row['reason'] = 'Used by another WordPress post or product.';
                $protected[] = $row;
                continue;
            }

            // v0.1.1 introduced generation 2 and unique filenames.
            // Anything older and no longer assigned to products 77–79 is legacy.
            if ($generation < self::IMAGE_GENERATION) {
                $row['reason'] = 'Legacy image from importer v0.1.0 or earlier.';
                $candidates[] = $row;
            }
        }

        return [
            'current' => $current,
            'candidates' => $candidates,
            'protected' => $protected,
        ];
    }

    public function cleanup_legacy_images(): void {
        $this->check_access('sas_ebay_cleanup_legacy_images');

        $confirmation = isset($_POST['confirm_cleanup'])
            ? sanitize_text_field(wp_unslash($_POST['confirm_cleanup']))
            : '';

        if ($confirmation !== 'delete') {
            $this->redirect(
                'Cleanup was not run because the confirmation box was not selected.',
                'warning'
            );
        }

        $scan = $this->legacy_image_scan();
        $deleted = 0;
        $failed = 0;
        $r2_deleted = 0;
        $errors = [];

        foreach ($scan['candidates'] as $candidate) {
            $attachment_id = (int) $candidate['id'];

            $r2_result = $this->delete_attachment_r2_objects(
                $attachment_id
            );

            if (is_wp_error($r2_result)) {
                $failed++;
                $errors[] = sprintf(
                    'Attachment %d: %s',
                    $attachment_id,
                    $r2_result->get_error_message()
                );
                continue;
            }

            $r2_deleted += (int) $r2_result;

            $deleted_post = wp_delete_attachment(
                $attachment_id,
                true
            );

            if ($deleted_post) {
                $deleted++;
            } else {
                $failed++;
                $errors[] = sprintf(
                    'Attachment %d could not be deleted from WordPress.',
                    $attachment_id
                );
            }
        }

        foreach (array_keys($this->mappings) as $product_id) {
            delete_post_meta(
                (int) $product_id,
                '_sas_ebay_previous_image_ids'
            );
        }

        $message = sprintf(
            'Legacy eBay image cleanup finished: %d attachment(s) deleted, %d R2 object(s) deleted, %d failure(s), %d protected attachment(s) left untouched.',
            $deleted,
            $r2_deleted,
            $failed,
            count($scan['protected'])
        );

        if ($errors) {
            $message .= ' ' . implode(
                ' | ',
                array_slice($errors, 0, 5)
            );
        }

        $this->redirect(
            $message,
            $failed ? 'warning' : 'success'
        );
    }

    private function delete_attachment_r2_objects(int $attachment_id) {
        $map = get_post_meta(
            $attachment_id,
            '_sas_r2_map',
            true
        );

        if (!is_array($map) || !$map) {
            return 0;
        }

        if (!class_exists('SAS_BS_Settings')) {
            return new WP_Error(
                'sas_ebay_r2_settings_missing',
                'R2 metadata exists, but the SAS R2 settings class is unavailable.'
            );
        }

        $account = trim((string) SAS_BS_Settings::get(
            'r2_account_id',
            ''
        ));
        $bucket = trim((string) SAS_BS_Settings::get(
            'r2_bucket',
            ''
        ));
        $access = trim((string) SAS_BS_Settings::get(
            'r2_access_key_id',
            ''
        ));
        $secret = trim((string) SAS_BS_Settings::get(
            'r2_secret_access_key',
            ''
        ));

        if (!$account || !$bucket || !$access || !$secret) {
            return new WP_Error(
                'sas_ebay_r2_not_configured',
                'R2 metadata exists, but the R2 credentials are incomplete.'
            );
        }

        $keys = [];
        foreach ($map as $entry) {
            if (is_array($entry) && !empty($entry['key'])) {
                $keys[] = (string) $entry['key'];
            }
        }
        $keys = array_values(array_unique(array_filter($keys)));

        $deleted = 0;
        foreach ($keys as $key) {
            $result = $this->delete_r2_object(
                $account,
                $bucket,
                $access,
                $secret,
                $key
            );

            if (is_wp_error($result)) {
                return $result;
            }

            $deleted++;
        }

        return $deleted;
    }

    private function delete_r2_object(
        string $account,
        string $bucket,
        string $access,
        string $secret,
        string $key
    ) {
        $host = $account . '.r2.cloudflarestorage.com';
        $uri = '/' . rawurlencode($bucket) . '/' .
            implode(
                '/',
                array_map(
                    'rawurlencode',
                    explode('/', ltrim($key, '/'))
                )
            );

        $url = 'https://' . $host . $uri;
        $amz = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $payload_hash = hash('sha256', '');

        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payload_hash,
            'x-amz-date' => $amz,
        ];
        ksort($headers);

        $canonical_headers = '';
        foreach ($headers as $name => $value) {
            $canonical_headers .= strtolower($name) . ':' .
                trim($value) . "\n";
        }

        $signed_headers = implode(';', array_keys($headers));
        $canonical_request =
            "DELETE\n{$uri}\n\n{$canonical_headers}\n" .
            "{$signed_headers}\n{$payload_hash}";

        $scope = $date . '/auto/s3/aws4_request';
        $string_to_sign =
            "AWS4-HMAC-SHA256\n{$amz}\n{$scope}\n" .
            hash('sha256', $canonical_request);

        $date_key = hash_hmac(
            'sha256',
            $date,
            'AWS4' . $secret,
            true
        );
        $region_key = hash_hmac(
            'sha256',
            'auto',
            $date_key,
            true
        );
        $service_key = hash_hmac(
            'sha256',
            's3',
            $region_key,
            true
        );
        $signing_key = hash_hmac(
            'sha256',
            'aws4_request',
            $service_key,
            true
        );
        $signature = hash_hmac(
            'sha256',
            $string_to_sign,
            $signing_key
        );

        $authorization =
            'AWS4-HMAC-SHA256 Credential=' .
            $access . '/' . $scope .
            ', SignedHeaders=' . $signed_headers .
            ', Signature=' . $signature;

        $response = wp_remote_request($url, [
            'method' => 'DELETE',
            'timeout' => 30,
            'headers' => [
                'Authorization' => $authorization,
                'Host' => $host,
                'X-Amz-Content-Sha256' => $payload_hash,
                'X-Amz-Date' => $amz,
            ],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code(
            $response
        );

        if (!in_array($code, [200, 204, 404], true)) {
            $body = trim(wp_strip_all_tags(
                (string) wp_remote_retrieve_body($response)
            ));
            $body = mb_substr(
                preg_replace('/\s+/', ' ', $body),
                0,
                300
            );

            return new WP_Error(
                'sas_ebay_r2_delete_failed',
                'R2 returned HTTP ' . $code .
                ($body ? ': ' . $body : '.')
            );
        }

        return true;
    }

    private function jobs(): array {
        $jobs = get_option(self::OPTION_JOBS, []);
        return is_array($jobs) ? $jobs : [];
    }

    private function save_jobs(array $jobs): void {
        update_option(self::OPTION_JOBS, $jobs, false);
    }

    private function check_access(string $nonce_action): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Insufficient permissions.', 'sas-ebay-importer'));
        }

        check_admin_referer($nonce_action);
    }

    private function redirect(string $message, string $type): void {
        wp_safe_redirect(add_query_arg(
            [
                'page' => 'sas-ebay-product-import',
                'sas_notice' => $message,
                'sas_notice_type' => $type,
            ],
            admin_url('admin.php')
        ));
        exit;
    }

    public function render(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $jobs = $this->jobs();
        $cleanup_scan = $this->legacy_image_scan();
        $notice = isset($_GET['sas_notice'])
            ? sanitize_text_field(wp_unslash($_GET['sas_notice']))
            : '';
        $notice_type = isset($_GET['sas_notice_type'])
            ? sanitize_key(wp_unslash($_GET['sas_notice_type']))
            : 'success';

        if (!in_array($notice_type, ['success', 'warning', 'error', 'info'], true)) {
            $notice_type = 'success';
        }
        ?>
        <div class="wrap sas-ebay-import">
            <h1>SAS eBay Product Import</h1>

            <?php if ($notice) : ?>
                <div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible">
                    <p><?php echo esc_html($notice); ?></p>
                </div>
            <?php endif; ?>

            <div class="sas-card">
                <h2>Verified eBay image repair and content import</h2>
                <p>
                    This repairs the product images using verified eBay image sets and imports the approved descriptions into products 77–79. Product names, SKUs, prices, categories, stock and publication status are preserved.
                </p>
                <p>
                    Images are processed asynchronously and offloaded to R2 when the
                    SAS BidSpotter importer reports that R2 is configured.
                </p>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('sas_ebay_import_all'); ?>
                    <input type="hidden" name="action" value="sas_ebay_import_all">
                    <button type="submit" class="button button-primary">
                        Repair all three product image sets
                    </button>
                </form>
            </div>

            <div class="sas-card">
                <h2>Products</h2>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>eBay item</th>
                            <th>Images</th>
                            <th>Job status</th>
                            <th>Progress</th>
                            <th>Errors</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($this->mappings as $product_id => $mapping) :
                        $product = wc_get_product((int) $product_id);
                        $job = $jobs[(string) $product_id] ?? [];
                        $processed = count((array) ($job['processed'] ?? []));
                        $total = (int) ($job['total'] ?? count((array) $mapping['images']));
                        $errors = (array) ($job['errors'] ?? []);
                        ?>
                        <tr>
                            <td>
                                <strong>
                                    <?php echo esc_html(
                                        $product
                                            ? $product->get_name()
                                            : 'Missing product ' . $product_id
                                    ); ?>
                                </strong>
                                <br><code>ID <?php echo esc_html($product_id); ?></code>
                            </td>
                            <td>
                                <a href="<?php echo esc_url($mapping['url']); ?>"
                                   target="_blank" rel="noopener noreferrer">
                                    <?php echo esc_html($mapping['item_id']); ?>
                                </a>
                            </td>
                            <td><?php echo esc_html(count((array) $mapping['images'])); ?></td>
                            <td><?php echo esc_html($job['status'] ?? 'not started'); ?></td>
                            <td><?php echo esc_html($processed . '/' . $total); ?></td>
                            <td>
                                <?php
                                if ($errors) {
                                    echo esc_html(implode(' | ', array_slice($errors, 0, 3)));
                                } else {
                                    echo '&mdash;';
                                }
                                ?>
                            </td>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <?php wp_nonce_field('sas_ebay_import_one_' . $product_id); ?>
                                    <input type="hidden" name="action" value="sas_ebay_import_one">
                                    <input type="hidden" name="product_id" value="<?php echo esc_attr($product_id); ?>">
                                    <button type="submit" class="button button-small">
                                        Repair / retry
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="sas-card">
                <h2>Legacy and duplicate image cleanup</h2>

                <p>
                    Current repaired images assigned to products 77–79:
                    <strong><?php echo esc_html(count($cleanup_scan['current'])); ?></strong>.
                </p>
                <p>
                    Legacy importer attachments ready for deletion:
                    <strong><?php echo esc_html(count($cleanup_scan['candidates'])); ?></strong>.
                </p>
                <p>
                    Protected attachments left untouched because another post or
                    product uses them:
                    <strong><?php echo esc_html(count($cleanup_scan['protected'])); ?></strong>.
                </p>

                <?php if ($cleanup_scan['candidates']) : ?>
                    <details>
                        <summary>Preview attachments marked for permanent deletion</summary>
                        <table class="widefat striped sas-cleanup-preview">
                            <thead>
                                <tr>
                                    <th>Attachment</th>
                                    <th>eBay item</th>
                                    <th>Filename</th>
                                    <th>Reason</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($cleanup_scan['candidates'] as $candidate) : ?>
                                <tr>
                                    <td><?php echo esc_html($candidate['id']); ?></td>
                                    <td><?php echo esc_html($candidate['item_id']); ?></td>
                                    <td><?php echo esc_html($candidate['file']); ?></td>
                                    <td><?php echo esc_html($candidate['reason']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </details>

                    <form method="post"
                          action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                          onsubmit="return confirm('Permanently delete the listed legacy WordPress attachments and their recorded R2 objects?');">
                        <?php wp_nonce_field('sas_ebay_cleanup_legacy_images'); ?>
                        <input type="hidden"
                               name="action"
                               value="sas_ebay_cleanup_legacy_images">

                        <p>
                            <label>
                                <input type="checkbox"
                                       name="confirm_cleanup"
                                       value="delete"
                                       required>
                                I confirm that the repaired product images are correct
                                and the listed legacy attachments may be permanently deleted.
                            </label>
                        </p>

                        <button type="submit"
                                class="button button-secondary">
                            Delete legacy and duplicate eBay images
                        </button>
                    </form>
                <?php else : ?>
                    <p><strong>No legacy eBay importer images are waiting for deletion.</strong></p>
                <?php endif; ?>
            </div>

            <div class="sas-card">
                <h2>Expected image totals</h2>
                <p>
                    Biosphere: 22 images · Mezzanine: 15 images · RO/DI system: 2 images.
                </p>
                <p>
                    WordPress will also generate responsive derivative sizes. Those
                    additional R2 objects are normal and are not extra gallery images.
                </p>
            </div>
        </div>
        <?php
    }
}
