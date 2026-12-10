<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Keyset scans are bounded. References in unsupported storage are inherently unknown. */
final class MediaUsage {
    private const POSTS = 100;
    private const META = 300;
    private const FIELD_LIMIT = 96 * 1024;
    public const LIMITATIONS = 'Checks supported WordPress and builder fields. External pages, generated styles, options, revisions, caches, custom tables, and unknown or encoded builder references may be missed.';

    public static function urls(int $id): array {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        $urls = [wp_get_attachment_url($id)];
        if (LocalMedia::relative($relative)) {
            $dir = dirname($relative);
            $prefix = $dir === '.' ? '' : $dir . '/';
            foreach ((wp_get_attachment_metadata($id, true)['sizes'] ?? []) as $size) {
                $file = $size['file'] ?? '';
                if ($file && basename($file) === $file && LocalMedia::relative($file)) {
                    $urls[] = LocalMedia::url($prefix . $file);
                }
            }
        }
        return array_values(array_unique(array_filter($urls)));
    }

    private static function literal(string $url): string {
        return '~(?<![a-z0-9%_./:=+-])' . preg_quote($url, '~') . '(?![a-z0-9%_./+-])~i';
    }

    private static function has_filename(string $value, array $names): bool {
        foreach ($names as $name) {
            if ($name === '') continue;
            $pattern = '~(?<![a-z0-9%_.+-])(?:' . preg_quote($name, '~') . '|' . preg_quote(rawurlencode($name), '~') . ')(?![a-z0-9%_.+-])~i';
            if (preg_match($pattern, $value)) return true;
        }
        return false;
    }

    private static function ids(string $list): array {
        return preg_match('/^\s*\d+(?:\s*,\s*\d+)*\s*$/D', $list) ? array_map('intval', explode(',', $list)) : [];
    }

    private static function content_ids(string $value, int $id): array {
        $labels = [];
        if (preg_match('/\bwp-image-' . $id . '(?![0-9])/', $value)) $labels['Image markup'] = 'confirmed';
        if (preg_match_all('/<!--\s+wp:(image|gallery|media-text|cover|audio|video|file)\s+(\{[^\r\n]*?\})\s*(?:\/)?-->/i', $value, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $data = json_decode($match[2], true) ?: [];
                foreach (['id', 'mediaId', 'ids'] as $key) {
                    $values = $data[$key] ?? [];
                    if (in_array((string) $id, array_map('strval', array_filter((array) $values, 'is_scalar')), true)) {
                        $labels['Native ' . $match[1] . ' block'] = 'confirmed';
                    }
                }
            }
        }
        if (preg_match_all('/\[(gallery|playlist|vc_single_image|vc_gallery|vc_media_grid|vc_masonry_media_grid|vc_images_carousel)\b([^\]\r\n]*)\]/i', $value, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $attrs = shortcode_parse_atts($match[2]);
                foreach (['id', 'ids', 'image', 'images', 'include'] as $attr) {
                    if (isset($attrs[$attr]) && in_array($id, self::ids((string) $attrs[$attr]), true)) {
                        $label = str_starts_with(strtolower($match[1]), 'vc_') ? 'WPBakery ' : 'Native ';
                        $labels[$label . $match[1] . ' shortcode'] = 'confirmed';
                    }
                }
            }
        }
        return $labels;
    }

    /** Rewrite absolute, exact URLs inside recognized HTML URL attributes only. */
    private static function html_urls(string $value, array $map): array {
        if (!$map || !preg_match('/<(?:img|a|source|video|audio|object)\b/i', $value)) return [$value, false];
        $html = new \WP_HTML_Tag_Processor($value);
        $found = false;
        while ($html->next_tag()) {
            $attrs = match ($html->get_tag()) {
                'IMG', 'SOURCE' => ['src', 'srcset'],
                'A' => ['href'],
                'VIDEO' => ['src', 'poster'],
                'AUDIO' => ['src'],
                'OBJECT' => ['data'],
                default => [],
            };
            foreach ($attrs as $attr) {
                $old = $html->get_attribute($attr);
                if (!is_string($old)) continue;
                $new = $old;
                foreach ($map as $from => $to) {
                    if ($attr === 'srcset') {
                        $new = preg_replace_callback(self::literal($from), static function ($match) use (&$found, $from, $to) {
                            if ($match[0] !== $from) return $match[0];
                            $found = true;
                            return $to;
                        }, $new);
                    } elseif ($old === $from) {
                        $found = true;
                        $new = $to;
                    }
                }
                if ($new !== $old) $html->set_attribute($attr, $new);
            }
        }
        return [$html->get_updated_html(), $found];
    }

    private static function block_urls(string $value, array $map): array {
        $found = false;
        $value = preg_replace_callback('/<!--\s+wp:(?:cover|file|media-text|video|audio|image)\s+(\{[^\r\n]*?\})\s*(?:\/)?-->/i',
            static function ($block) use ($map, &$found) {
                if (!is_array(json_decode($block[1], true))) return $block[0];
                return preg_replace_callback('/("(?:url|href|src|mediaUrl|poster)"\s*:\s*)("(?:[^"\\\\]|\\\\.)*")/',
                    static function ($field) use ($map, &$found) {
                        $url = json_decode($field[2], true);
                        if (!is_string($url) || !isset($map[$url])) return $field[0];
                        $found = true;
                        return $field[1] . wp_json_encode($map[$url], str_contains($field[2], '\\/') ? 0 : JSON_UNESCAPED_SLASHES);
                    }, $block[0]);
            }, $value);
        return [$value, $found];
    }

    public static function scan(int $id, int $post_after = 0, int $meta_after = 0, array $rewrite = []): array {
        global $wpdb;
        $post = get_post($id);
        $urls = self::urls($id);
        $names = array_values(array_unique(array_map(static fn($url) => rawurldecode(basename((string) wp_parse_url($url, PHP_URL_PATH))), $urls)));
        $matches = [];
        $changes = [];
        $blocked = false;
        $hidden = false;
        $partial = false;
        $add = static function (int $candidate, string $label, string $strength) use (&$matches) {
            $matches[$candidate . ':' . $label] = ['id'=>$candidate, 'strength'=>$strength, 'reference'=>$label];
        };
        if ($post_after === 0 && $post && $post->post_parent) $add((int) $post->post_parent, 'Attachment parent', 'confirmed');
        if ($post_after === 0) {
            $theme = [];
            if ((int) get_theme_mod('custom_logo') === $id) $theme['Theme custom logo'] = 'confirmed';
            if ((int) get_option('site_icon') === $id) $theme['Site icon'] = 'confirmed';
            foreach (['header_image'=>'Theme header image', 'background_image'=>'Theme background image'] as $key => $label) {
                $value = get_theme_mod($key, '');
                if (is_string($value) && $value && self::has_filename($value, $names)) {
                    $theme[$label] = in_array($value, $urls, true) ? 'confirmed' : 'possible';
                    $blocked = true; // The scanner does not rewrite serialized theme settings.
                }
            }
            foreach ($theme as $label => $strength) {
                if (!current_user_can('edit_theme_options')) { $blocked = $hidden = true; continue; }
                $matches['theme:' . $label] = ['id'=>0,'title'=>'Site appearance','kind'=>'theme','strength'=>$strength,
                    'reference'=>$label,'edit'=>admin_url('customize.php')];
            }
        }

        $limit = self::FIELD_LIMIT;
        $posts = $post_after < 0 ? [] : $wpdb->get_results($wpdb->prepare(
            "SELECT ID,post_type,LENGTH(post_content) AS bytes,LEFT(CAST(post_content AS BINARY),%d) AS body
             FROM $wpdb->posts WHERE ID>%d ORDER BY ID LIMIT %d", $limit, $post_after, self::POSTS), ARRAY_A);
        if (!is_array($posts) || ($post_after >= 0 && $wpdb->last_error)) throw new \RuntimeException('Could not query WordPress content.');
        foreach ($posts as $row) {
            $candidate = (int) $row['ID'];
            if (in_array($row['post_type'], ['revision', 'ccsb_smart_folder'], true)) continue;
            if ((int) $row['bytes'] > $limit || strlen($row['body']) > $limit) $partial = true;
            $value = $row['body'];
            foreach (self::content_ids($value, $id) as $label => $strength) $add($candidate, $label, $strength);
            foreach (BuilderReferences::blocks($value, $id, $urls, $partial) as [$label, $pinned]) {
                $add($candidate, $label, 'confirmed');
                $blocked = $blocked || $pinned;
            }
            if (!self::has_filename($value, $names)) continue;
            $map = $rewrite ?: array_fill_keys($urls, '#ccsb-usage-marker');
            [$new, $found] = self::html_urls($value, $map);
            [$new, $block] = self::block_urls($new, $map);
            if ($found) $add($candidate, 'Media URL in HTML', 'confirmed');
            if ($block) $add($candidate, 'Media URL in native block attributes', 'confirmed');
            if ($rewrite && ($found || $block) && current_user_can('edit_post', $candidate)) {
                $changes[] = ['id'=>$candidate, 'before'=>$value, 'after'=>$new];
            }
            if (self::has_filename($new, $names)) {
                $add($candidate, 'Recurring URL or filename in content', 'possible');
                $blocked = true;
            }
        }

        $meta = $meta_after < 0 ? [] : $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_id,m.post_id,m.meta_key,LENGTH(m.meta_value) AS bytes,LEFT(CAST(m.meta_value AS BINARY),%d) AS value,p.post_type
             FROM $wpdb->postmeta m LEFT JOIN $wpdb->posts p ON p.ID=m.post_id
             WHERE m.meta_id>%d ORDER BY m.meta_id LIMIT %d", $limit, $meta_after, self::META), ARRAY_A);
        if (!is_array($meta) || ($meta_after >= 0 && $wpdb->last_error)) throw new \RuntimeException('Could not query WordPress metadata.');
        foreach ($meta as $row) {
            $candidate = (int) $row['post_id'];
            $key = $row['meta_key'];
            $value = $row['value'];
            if ($value === null || !$row['post_type'] || $row['post_type'] === 'revision' || str_starts_with($key, '_ccsb_')
                || ($candidate === $id && in_array($key, ['_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes'], true))) continue;
            if ((int) $row['bytes'] > $limit || strlen($value) > $limit) $partial = true;
            $builder = BuilderReferences::metadata($key, $value, $candidate, $id, $urls, $partial);
            if ($builder) {
                [$label, $pinned] = $builder;
                $add($candidate, $label, 'confirmed');
                $blocked = $blocked || $pinned || self::has_filename($value, $names);
            } elseif ($key === '_thumbnail_id' && $value === (string) $id) {
                $add($candidate, $row['post_type'] === 'product' ? 'WooCommerce product image' : 'Featured image', 'confirmed');
            } elseif ($row['post_type'] === 'product' && $key === '_product_image_gallery' && in_array($id, self::ids($value), true)) {
                $add($candidate, 'WooCommerce product gallery', 'confirmed');
            } elseif (self::has_filename($value, $names)) {
                $add($candidate, 'Media filename or URL in structured metadata', 'possible');
                $blocked = true;
            } elseif (preg_match('/gallery|image|attachment|media|builder|wpb|vc_|elementor|theme|fusion|et_pb/i', $key)
                && preg_match('/(?<!\d)' . $id . '(?!\d)/', $value)) {
                $add($candidate, 'Possible attachment ID in structured metadata', 'possible');
            }
        }
        $candidates = array_values(array_unique(array_filter(array_column($matches, 'id'))));
        if ($candidates) _prime_post_caches($candidates, false, false);
        $presentation = [];
        foreach ($matches as $key => $match) {
            $candidate = $match['id'];
            if (!$candidate) continue;
            if (!array_key_exists($candidate, $presentation)) {
                $entry = get_post($candidate);
                $presentation[$candidate] = $entry && current_user_can('edit_post', $candidate)
                    ? ['title'=>get_the_title($entry) ?: '(Untitled)', 'kind'=>$entry->post_type,
                        'edit'=>get_edit_post_link($candidate, 'raw') ?: '']
                    : null;
            }
            if ($presentation[$candidate] === null) {
                $hidden = true;
                if ($match['reference'] !== 'Attachment parent') $blocked = true;
                unset($matches[$key]);
            } else {
                $matches[$key] += $presentation[$candidate];
            }
        }
        return ['references'=>array_values($matches), 'changes'=>$changes, 'blocked'=>$blocked, 'partial'=>$partial, 'hidden'=>$hidden,
            'postAfter'=>count($posts) < self::POSTS ? -1 : (int) end($posts)['ID'],
            'metaAfter'=>count($meta) < self::META ? -1 : (int) end($meta)['meta_id']];
    }

    public static function inspect(int $id, int $post, int $meta): array {
        $scan = self::scan($id, $post, $meta);
        unset($scan['changes']);
        return $scan + ['limitations'=>self::LIMITATIONS];
    }

    public static function rename_changes(int $id, array $map): array {
        $post = $meta = 0;
        $changes = [];
        $bytes = 0;
        for ($page = 0; $page < 32; $page++) {
            $scan = self::scan($id, $post, $meta, $map);
            if ($scan['blocked'] || $scan['partial']) {
                throw new \RuntimeException('A possible URL reference, inaccessible item or oversized record cannot be updated safely. Rename was blocked.');
            }
            foreach ($scan['changes'] as $change) {
                $bytes += strlen($change['before']) + strlen($change['after']);
                $changes[] = $change;
            }
            if ($bytes > 800000 || count($changes) > 100) throw new \RuntimeException('Too many reference changes to rename safely.');
            $post = $scan['postAfter'];
            $meta = $scan['metaAfter'];
            if ($post < 0 && $meta < 0) return $changes;
        }
        throw new \RuntimeException('The site exceeds the bounded reference scan. Rename was blocked.');
    }
}
