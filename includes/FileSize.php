<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

/** Derived sort key only. Native attachment metadata and the file remain authoritative. */
final class FileSize {
    public const KEY = '_ccsb_file_size';

    public static function value(int $id, array $metadata): ?int {
        if (isset($metadata['filesize'])) {
            return (int) $metadata['filesize'];
        }
        $path = get_attached_file($id);
        return $path && !wp_is_stream($path) && is_file($path) ? (int) wp_filesize($path) : null;
    }

    public static function refresh(int $id): void {
        if (get_post_type($id) !== 'attachment') {
            return;
        }
        update_post_meta($id, self::KEY, self::value($id, wp_get_attachment_metadata($id) ?: []) ?? -1);
    }

    public static function changed($metaId, int $postId, string $key): void {
        if (in_array($key, ['_wp_attachment_metadata', '_wp_attached_file'], true)) {
            self::refresh($postId);
        }
    }

}
