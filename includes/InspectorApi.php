<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

final class InspectorApi {
    public function register(): void {
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_post_ccsb_download_original', [$this, 'download']);
    }

    public function routes(): void {
        register_rest_route('ccs-browser/v1', '/inspector/(?P<id>[1-9][0-9]*)', [
            'methods' => 'GET',
            'permission_callback' => static fn($request) => self::permission((int) $request->get_url_params()['id']),
            'callback' => [$this, 'details'],
        ]);
    }

    public static function permission(int $id, bool $edit = false) {
        if (!current_user_can('upload_files')) {
            return Organization::error('You do not have access to this attachment.', rest_authorization_required_code());
        }
        $post = get_post($id);
        if (!LocalMedia::readable($post) || $post->post_status === 'trash'
            || ($edit && !current_user_can('edit_post', $id))) {
            return Organization::error('This attachment is unavailable or you do not have permission.', 403);
        }
        return true;
    }

    public static function local_file($path): ?string {
        if (!$path || wp_is_stream($path)) {
            return null;
        }
        $base = realpath(wp_get_upload_dir()['basedir']);
        $file = realpath($path);
        return $base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file) && is_readable($file)
            ? $file : null;
    }

    public function details(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_url_params()['id'];
        $image = wp_attachment_is_image($id);
        $original = ($image ? wp_get_original_image_url($id) : wp_get_attachment_url($id)) ?: '';
        $file = self::local_file($image ? wp_get_original_image_path($id) : get_attached_file($id));
        $download = $file ? add_query_arg([
            'action' => 'ccsb_download_original', 'id' => $id, '_wpnonce' => wp_create_nonce('ccsb_download_' . $id),
        ], admin_url('admin-post.php')) : $original;

        $details = [
            'original' => esc_url_raw($original),
            'download' => esc_url_raw($download),
            'localDownload' => (bool) $file,
        ];
        $details = apply_filters('ccsb_inspector_details', $details, $id, $image, $file);
        return new \WP_REST_Response($details, 200, ['Cache-Control' => 'no-store']);
    }

    public function download(): void {
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
        check_admin_referer('ccsb_download_' . $id);
        if (self::permission($id) !== true) {
            wp_die('You do not have access to this attachment.', '', ['response' => 403]);
        }
        $path = wp_attachment_is_image($id) ? wp_get_original_image_path($id) : get_attached_file($id);
        $file = self::local_file($path);
        if (!$file) {
            wp_die('The original file is unavailable on this server.', '', ['response' => 404]);
        }
        if (!LocalMedia::download($file, wp_basename($file), 'application/octet-stream')) {
            wp_die('The original file is unavailable on this server.', '', ['response' => 404]);
        }
        exit;
    }
}
