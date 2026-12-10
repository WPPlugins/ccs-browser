<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Path and URL checks shared by archives, hashing and guarded file operations. */
final class LocalMedia {
    /** The paths used by media and PHP image editors are local to this process. */
    public static function filesystem(): \WP_Filesystem_Direct {
        static $filesystem;
        if (!$filesystem) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            $filesystem = new \WP_Filesystem_Direct(null);
        }
        return $filesystem;
    }

    /** Stream an authorized local attachment using the size of the open file. */
    public static function download(string $path, string $name, string $type): bool {
        try {
            $file = new \SplFileObject($path, 'rb');
        } catch (\RuntimeException) {
            return false;
        }
        $stat = $file->fstat();
        if (!$stat) return false;
        nocache_headers();
        header('Content-Type: ' . $type, true);
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . $stat['size']);
        $file->fpassthru();
        return true;
    }

    public static function upload_root(): string {
        $up = wp_get_upload_dir();
        return (string) realpath($up['basedir']);
    }

    public static function relative(string $path): bool {
        return $path !== '' && !str_contains($path, '\\') && !preg_match('/[\x00-\x1f\x7f]/', $path)
            && !array_intersect(explode('/', $path), ['', '.', '..']);
    }

    public static function path(int $id): ?string {
        $path = get_attached_file($id, true);
        $root = self::upload_root();
        $real = $path ? realpath($path) : false;
        if (!$root || !$real || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)
            || wp_normalize_path($path) !== wp_normalize_path($real) || !is_file($real) || !is_readable($real)) return null;
        return $real;
    }

    public static function original(int $id): ?string {
        $path = self::path($id);
        if (!$path) return null;
        $name = wp_get_attachment_metadata($id, true)['original_image'] ?? '';
        if ($name === '') return $path;
        if (!self::relative($name) || basename($name) !== $name) return null;
        $original = dirname($path) . '/' . $name;
        return is_readable($original) && is_file($original) && !is_link($original) ? $original : null;
    }

    public static function readable($post): bool {
        if (!$post || $post->post_type !== 'attachment'
            || ((int) $post->post_author !== get_current_user_id() && !current_user_can('edit_others_posts'))) {
            return false;
        }
        if (!current_user_can('read_post', $post->ID)) return false;

        // An inherited attachment may belong to content with a separate post-type capability.
        $parent = $post->post_status === 'inherit' && $post->post_parent && $post->post_parent !== $post->ID
            ? get_post($post->post_parent) : null;
        return !$parent || current_user_can('read_post', $parent->ID);
    }

    /** Resolve current-user capabilities in batches before counting or paginating. */
    public static function readable_posts(array $ids, string $status = 'inherit'): \Generator {
        for ($offset = 0, $count = count($ids); $offset < $count; $offset += 256) {
            $batch = array_slice($ids, $offset, 256);
            $primed = self::prime_read_batch($batch);
            try {
                $posts = array_map('get_post', $batch);
                $parents = [];
                foreach ($posts as $post) {
                    if ($post && $post->post_parent) $parents[$post->post_parent] = (int) $post->post_parent;
                }
                if ($parents) $primed = array_merge($primed, self::prime_read_batch(array_values($parents)));
                foreach ($posts as $post) {
                    if ($post && $post->post_status === $status && self::readable($post)) yield $post;
                }
            } finally {
                // Keep large scans from retaining every freshly loaded row in the default runtime cache.
                if ($primed) wp_cache_delete_multiple($primed, 'posts');
            }
        }
    }

    private static function prime_read_batch(array $ids): array {
        $new = wp_using_ext_object_cache() ? [] : array_keys(array_filter(
            wp_cache_get_multiple($ids, 'posts'), static fn($cached) => $cached === false
        ));
        _prime_post_caches($ids, false, false);
        return $new;
    }

    public static function url(string $relative): string {
        return rtrim(wp_get_upload_dir()['baseurl'], '/') . '/' . $relative;
    }

    /** WordPress removes files from both current and historical attachment metadata. */
    public static function mime_schema(): array {
        return ['type'=>'array','maxItems'=>24,'items'=>['type'=>'string','pattern'=>'^[a-zA-Z0-9.+_-]+(?:/[a-zA-Z0-9.+_*-]+)?$','maxLength'=>100],'default'=>[]];
    }
}
