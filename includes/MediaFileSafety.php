<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Path and URL checks shared by archives, hashing and guarded file operations. */
final class MediaFileSafety {
    private static function related_names(array $metadata, array $backups): array {
        $names = array_filter(array_intersect_key($metadata, array_flip([
            'thumb', 'original_image', 'source_image', 'animated_video', 'animated_video_poster',
        ])));
        foreach ([(array) ($metadata['sizes'] ?? []), $backups] as $group) {
            foreach ($group as $record) $names[] = $record['file'] ?? null;
        }
        return array_values($names);
    }

    public static function assert_exclusive(int $id, string $relative, array $names): void {
        global $wpdb;
        $directory = dirname($relative);
        $prefix = $directory === '.' ? '' : $directory . '/';
        $names = array_values(array_unique($names));
        if (!$names || count($names) > 100) throw new \RuntimeException(esc_html__('The attachment file layout could not be verified.', 'ccs-browser'));
        foreach ($names as $name) {
            if (!is_string($name) || !LocalMedia::relative($name) || basename($name) !== $name) {
                throw new \RuntimeException(esc_html__('The attachment includes an unsupported file path.', 'ccs-browser'));
            }
        }
        $paths = array_map(static fn($name) => $prefix . $name, $names);
        $root = LocalMedia::upload_root() . '/';
        $absolute_prefix = $root . $prefix;
        $paths = [...$paths, ...array_map(static fn($path) => $root . $path, $paths)];
        $slots = implode(', ', array_fill(0, count($paths), '%s'));
        $sharing = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM %i
            WHERE post_id<>%d AND meta_key='_wp_attached_file' AND meta_value IN ($slots) LIMIT 1", $wpdb->postmeta, $id, ...$paths));
        if ($sharing || $wpdb->last_error) throw new \RuntimeException(esc_html__('Another attachment may share one of these files.', 'ccs-browser'));
        $matches = implode(' OR ', array_fill(0, count($names), 'm.meta_value LIKE %s'));
        $patterns = array_map(static fn($name) => '%' . $wpdb->esc_like('"' . $name . '"') . '%', $names);
        $candidates = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT m.post_id FROM %i m
            JOIN %i f ON f.post_id=m.post_id AND f.meta_key='_wp_attached_file'
            WHERE m.post_id<>%d AND m.meta_key IN ('_wp_attachment_metadata','_wp_attachment_backup_sizes')
            AND (f.meta_value LIKE %s OR f.meta_value LIKE %s) AND ($matches) LIMIT 60",
            $wpdb->postmeta, $wpdb->postmeta, $id, $wpdb->esc_like($prefix) . '%', $wpdb->esc_like($absolute_prefix) . '%', ...$patterns));
        if ($wpdb->last_error || count($candidates) >= 60) throw new \RuntimeException(esc_html__('Shared media storage could not be verified.', 'ccs-browser'));
        $lower = array_map('strtolower', $names);
        foreach ($candidates as $other) {
            $other_file = (string) get_post_meta($other, '_wp_attached_file', true);
            $metadata = (array) wp_get_attachment_metadata((int) $other, true);
            $directories = array_map('strtolower', [dirname($other_file), dirname((string) ($metadata['file'] ?? $other_file))]);
            if (!array_intersect($directories, [strtolower($directory), strtolower(rtrim($absolute_prefix, '/'))])) continue;
            $backup = get_post_meta($other, '_wp_attachment_backup_sizes', true);
            if ($backup && !is_array($backup)) throw new \RuntimeException(esc_html__('Shared historical files could not be verified.', 'ccs-browser'));
            $related = self::related_names($metadata, $backup ?: []);
            foreach ($related as $name) {
                if (is_string($name) && in_array(strtolower(basename($name)), $lower, true)) {
                    throw new \RuntimeException(esc_html__('Another attachment shares a generated or historical file.', 'ccs-browser'));
                }
            }
        }
    }

    public static function assert_deletable(int $id): void {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        // Check the effective file metadata that WordPress will use, independently of the public URL.
        $metadata = (array) wp_get_attachment_metadata($id);
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true) ?: [];
        $file = get_attached_file($id);
        $names = is_array($backups) ? self::related_names($metadata, $backups) : null;
        if ($relative === '' && !$file && $names === [] && empty($metadata['file'])) return;
        $root = LocalMedia::upload_root();
        $path = $root . '/' . $relative;
        $directory = dirname($path);
        if ($names === null || !$root || !LocalMedia::relative($relative) || !is_string($file)
            || wp_normalize_path($file) !== wp_normalize_path($path) || is_link($path)
            || (file_exists($path) && !is_file($path))
            || (isset($metadata['file']) && $metadata['file'] !== $relative)) {
            throw new \RuntimeException(esc_html__('Permanent deletion requires a verified attachment path inside this site’s uploads.', 'ccs-browser'));
        }
        // A missing original or directory is safe only when the nearest existing ancestor is still canonical.
        $parent = $directory;
        while (!file_exists($parent) && !is_link($parent) && $parent !== $root) $parent = dirname($parent);
        if (realpath($parent) !== $parent || !is_dir($parent) || ($parent === $directory && !wp_is_writable($parent))) {
            throw new \RuntimeException(esc_html__('Permanent deletion requires a safe, writable uploads directory.', 'ccs-browser'));
        }
        if (is_multisite() && preg_match('~^(?:sites|blogs\.dir)/[0-9]+/~', $relative)) {
            throw new \RuntimeException(esc_html__('The path belongs to a different site’s upload area.', 'ccs-browser'));
        }
        $names = [basename($path), ...$names];
        self::assert_exclusive($id, $relative, $names);
        foreach ($names as $name) {
            $candidate = $directory . '/' . $name;
            if (is_link($candidate) || (file_exists($candidate) && !is_file($candidate))) {
                throw new \RuntimeException(esc_html__('A generated or historical file has an unsupported path.', 'ccs-browser'));
            }
        }
    }

    public static function incoming(\WP_REST_Request $request, bool $real_upload = true) {
        $file = $request->get_file_params()['file'] ?? null;
        if (!is_array($file) || !is_scalar($file['error'] ?? null) || !is_string($file['name'] ?? null)) {
            return Organization::error('No file reached WordPress. The request may exceed the server upload limit.', 413);
        }
        $error = (int) $file['error'];
        if ($error !== UPLOAD_ERR_OK) {
            $why = match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file exceeds a server upload limit.',
                UPLOAD_ERR_PARTIAL => 'Only part of the file arrived. Retry the upload.',
                default => 'PHP could not receive the file. Check available storage and retry.',
            };
            return Organization::error($why, in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400);
        }
        $path = $file['tmp_name'] ?? '';
        $bytes = is_string($path) && is_file($path) ? filesize($path) : false;
        if (!$bytes || ($real_upload && !is_uploaded_file($path))) return Organization::error('No valid uploaded file arrived.', 400);
        if ($bytes > wp_max_upload_size()) return Organization::error('The file exceeds the WordPress upload limit.', 413);
        $type = wp_check_filetype_and_ext($path, $file['name'], get_allowed_mime_types());
        if (empty($type['type']) || empty($type['ext'])) return Organization::error('WordPress does not allow this file type.', 415);
        return $file + ['validated_type'=>$type['type'], 'validated_ext'=>$type['ext']];
    }
}
