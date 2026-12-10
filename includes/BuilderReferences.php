<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

/** Read only documented media fields. Builder data is never rewritten. */
final class BuilderReferences {
    private const MAX_NODES = 1200;

    private static function id($value, int $id): bool {
        return (is_int($value) || is_string($value)) && (string) $value === (string) $id;
    }

    private static function keys(array $parent, array $names): array {
        return array_intersect_key($parent, array_fill_keys($names, true));
    }

    private static function content(string $value): array {
        if (!str_starts_with($value, 'a:')) return [];
        // Beaver layout nodes use inert stdClass values. Other classes cannot be instantiated.
        $data = @unserialize($value, ['allowed_classes'=>[\stdClass::class], 'max_depth'=>32]);
        return is_array($data) ? $data : [];
    }

    private static function single($value, int $id, array $urls, bool &$has_url): bool {
        if (is_string($value) && in_array($value, $urls, true)) {
            $has_url = true;
            return true;
        }
        return self::id($value, $id);
    }

    private static function fields(array $fields, int $id, array $urls, bool &$has_url, bool &$partial): bool {
        $pending = array_values($fields);
        $iterations = 0;
        $found = false;
        while ($pending) {
            if (++$iterations > self::MAX_NODES) {
                $partial = true;
                break;
            }
            $value = array_pop($pending);
            if ($value instanceof \stdClass) $value = get_object_vars($value);
            if (!is_array($value)) {
                $found = self::single($value, $id, $urls, $has_url) || $found;
                continue;
            }
            $related = array_is_list($value) ? $value : self::keys($value, ['id', 'ID', 'url', 'src', 'image', 'imageId', 'mediaId',
                'bgImg', 'bgImgID', 'local', 'localID', 'thumbUrl', 'lightUrl', 'fallback']);
            if (count($related) + count($pending) > self::MAX_NODES) {
                $partial = true;
                break;
            }
            foreach ($related as $child) $pending[] = $child;
        }
        return $found;
    }

    private static function elementor(string $value, bool &$partial): array {
        $root = json_decode($value, true, 32);
        if (!is_array($root)) return [];
        $pending = $root;
        $fields = [];
        $iterations = 0;
        while ($pending) {
            if (++$iterations > self::MAX_NODES || count($pending) > self::MAX_NODES) {
                $partial = true;
                break;
            }
            $element = array_pop($pending);
            if (!is_array($element)) continue;
            if (isset($element['elType'])) {
                foreach (['elements','settings'] as $key) {
                    if (isset($element[$key]) && is_array($element[$key])) $pending[] = $element[$key];
                }
                continue;
            }
            foreach ($element as $key=>$data) {
                if (is_string($key) && preg_match('/^(?:(?:.*_)?(?:image|gallery|video|audio)(?:_(?:tablet|mobile|widescreen|laptop|tablet_extra|mobile_extra))?|(?:wp|hosted|lightbox)_video|background_video_fallback)$/D', $key)) {
                    // Scalar settings such as 'image' and 'video' can also be unrelated enum values.
                    if (is_array($data)) $fields[] = $data;
                } elseif (is_array($data)) {
                    $pending[] = $data;
                }
            }
        }
        return $fields;
    }

    private static function breakdance(string $value, bool &$partial): array {
        $envelope = json_decode($value, true, 32);
        $encoded = $envelope['tree_json_string'] ?? null;
        if (!is_string($encoded)) return [];
        $tree = json_decode($encoded, true, 32);
        $root = $tree['root'] ?? null;
        if (!is_array($root)) {
            $partial = true;
            return [];
        }
        $fields = [];
        $pending = [$root];
        $iterations = 0;
        while ($pending) {
            if (++$iterations > self::MAX_NODES || count($pending) > self::MAX_NODES) {
                $partial = true;
                break;
            }
            $node = array_pop($pending);
            if (!is_array($node)) continue;
            $data = $node['data'] ?? [];
            if (($data['type'] ?? '') === 'EssentialElements\\Image2') {
                $image = $data['properties']['content']['image'] ?? [];
                if (($image['from'] ?? '') === 'media_library' && is_array($image['media'] ?? null)) {
                    $fields[] = $image['media'];
                }
            }
            foreach ((array) ($node['children'] ?? []) as $child) $pending[] = $child;
        }
        return $fields;
    }

    private static function beaver(string $value): array {
        $fields = [];
        foreach (self::content($value) as $node) {
            if (!($node instanceof \stdClass) || !(($node->settings ?? null) instanceof \stdClass)) continue;
            $fields = array_merge($fields, array_values(self::keys(get_object_vars($node->settings), [
                'photo','photos','photo_src','bg_image','bg_image_src','bg_video','bg_video_mp4','bg_video_webm',
                'poster','video','video_webm','video_mp4',
            ])));
        }
        return $fields;
    }

    private static function siteorigin(string $value): array {
        $fields = [];
        $data = self::content($value);
        foreach ((array) ($data['widgets'] ?? []) as $widget) {
            if (!is_array($widget) || ($widget['panels_info']['class'] ?? '') !== 'SiteOrigin_Widget_Image_Widget') continue;
            $fields = array_merge($fields, array_values(self::keys($widget, ['image','image_fallback'])));
        }
        foreach (['rows', 'grids', 'grid_cells', 'widgets'] as $group) {
            foreach ((array) ($data[$group] ?? []) as $item) {
                $style = is_array($item) && is_array($item['style'] ?? null) ? $item['style'] : [];
                $fields = array_merge($fields, array_values(self::keys($style, ['background_image_attachment'])));
            }
        }
        return $fields;
    }

    private static function bricks(string $value): array {
        $fields = [];
        foreach (self::content($value) as $element) {
            if (!is_array($element) || !is_array($element['settings'] ?? null)) continue;
            foreach ($element['settings'] as $key=>$field) {
                $base = explode(':', $key, 2)[0];
                if ($base === '_background' && is_array($field)) {
                    $fields[] = $field['image'] ?? null;
                } elseif (($element['name'] ?? '') === 'image' && in_array($base, ['image','sources','maskCustom'], true)) {
                    $fields[] = $field;
                } elseif (($element['name'] ?? '') === 'image-gallery' && $base === 'items') {
                    $fields[] = $field;
                }
            }
        }
        return $fields;
    }

    private static function acf(string $key, string $value, int $post, int $id): array {
        if (str_starts_with($key, '_')) return [];
        $list = str_starts_with($value, 'a:');
        if ($value !== (string) $id && (!$list || !preg_match('/(?<![0-9])' . $id . '(?![0-9])/', $value))) return [];
        $definition = get_post_meta($post, '_' . $key, true);
        if (!is_string($definition) || !preg_match('/^field_[a-z0-9_]+$/iD', $definition)) return [];
        if (function_exists('acf_get_field')) {
            $type = acf_get_field($definition)['type'] ?? '';
        } else {
            $field = get_page_by_path($definition, OBJECT, ['acf-field']);
            $type = $field ? self::content($field->post_content)['type'] ?? '' : '';
        }
        if ($type === 'gallery' && $list) return self::content($value);
        return !$list && in_array($type, ['image','file'], true) ? [$value] : [];
    }

    public static function metadata(string $key, string $value, int $post, int $id, array $urls, bool &$partial): ?array {
        $label = match ($key) {
            '_elementor_data' => 'Elementor media setting',
            '_breakdance_data' => 'Breakdance Image media setting',
            '_fl_builder_data', '_fl_builder_draft' => 'Beaver Builder media setting',
            'panels_data' => 'SiteOrigin media setting',
            '_bricks_page_header_2', '_bricks_page_content_2', '_bricks_page_footer_2' => 'Bricks media setting',
            default => 'ACF media field',
        };
        $fields = match ($key) {
            '_elementor_data' => self::elementor($value, $partial),
            '_breakdance_data' => self::breakdance($value, $partial),
            '_fl_builder_data', '_fl_builder_draft' => self::beaver($value),
            'panels_data' => self::siteorigin($value),
            '_bricks_page_header_2', '_bricks_page_content_2', '_bricks_page_footer_2' => self::bricks($value),
            default => self::acf($key, $value, $post, $id),
        };
        $has_url = false;
        return self::fields($fields, $id, $urls, $has_url, $partial) ? [$label, $has_url] : null;
    }

    public static function blocks(string $value, int $id, array $urls, bool &$partial): array {
        if (!preg_match_all('~<!--\s+wp:((?:kadence|generateblocks|spectra|uagb)/[a-z0-9-]+)\s+(\{[^\r\n]*?\})\s*/?-->~i', $value, $matches, PREG_SET_ORDER)) return [];
        $results = [];
        foreach ($matches as $block) {
            $attrs = json_decode($block[2], true, 32);
            if (!is_array($attrs)) continue;
            $fields = match ($block[1]) {
                'kadence/image' => ['id','idSticky','idTransparent','urlSticky','urlTransparent'],
                'kadence/advancedgallery' => ['ids','imagesData','imagesDynamic'],
                'kadence/rowlayout' => ['bgImg','bgImgID','overlayBgImg','overlayBgImgID','tabletBackground','mobileBackground','backgroundSlider','backgroundVideo'],
                'generateblocks/media' => ['mediaId','htmlAttributes'],
                'spectra/container' => ['background','overlayImage'],
                'uagb/image' => ['id','url'],
                default => [],
            };
            $has_url = false;
            if (self::fields(self::keys($attrs, $fields), $id, $urls, $has_url, $partial)) {
                $results[] = [$block[1] . ' media setting', $has_url];
            }
        }
        return $results;
    }
}
