<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Read model over native attachments. Never changes file paths or creates parallel media records. */
final class MediaRepository {
    public function query(array $params): array {
        $sorts = ['newest' => ['date', 'DESC'], 'oldest' => ['date', 'ASC'], 'title_asc' => ['title', 'ASC'], 'title_desc' => ['title', 'DESC']];
        [$orderby, $order] = $sorts[$params['sort']] ?? ['date', 'DESC'];
        $args = [
            'post_type' => 'attachment', 'post_status' => 'inherit',
            'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true,
            'orderby' => [$orderby => $order, 'ID' => $order],
            'update_post_meta_cache' => false, 'update_post_term_cache' => false,
            // The result can depend on the organization tables, outside the core post cache.
            'cache_results' => false,
        ];
        if (isset($params['include'])) $args['post__in'] = $params['include'] ?: [0];
        if (isset($params['exclude'])) $args['post__not_in'] = $params['exclude'];
        if (isset($params['parent'])) $args['post_parent'] = $params['parent'];
        if (isset($params['yearsMonth'])) $args['m'] = $params['yearsMonth'];
        // A caller's author filter can narrow the existing ownership boundary.
        $author = (int) ($params['author'] ?? 0);
        if (!current_user_can('edit_others_posts')) {
            if ($author && $author !== get_current_user_id()) {
                return ['items'=>[], 'total'=>0, 'pages'=>0, 'page'=>(int) $params['page'], 'metricsPending'=>false];
            }
            $author = get_current_user_id();
        }
        if ($author) $args['author'] = $author;
        if (in_array($params['category'], ['image', 'video', 'audio'], true)) {
            $args['post_mime_type'] = $params['category'];
        } elseif ($params['category'] === 'document') {
            $args['post_mime_type'] = array_values(array_filter(array_unique(get_allowed_mime_types()), static function ($mime) {
                return !preg_match('#^(image|video|audio)/#', $mime);
            }));
            if (!$args['post_mime_type']) { $args['post__in'] = [0]; }
        } elseif ($params['category'] === 'recent') {
            $args['date_query'] = [['after' => gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS), 'column' => 'post_date_gmt', 'inclusive' => true]];
        }
        $pending = MediaMetrics::needed($params['criteria']['filters'] ?? [], $params['sort'])
            && !MediaMetrics::advance() && self::visible_metrics_pending($args, $params);
        $page = (int) $params['page'];
        $per_page = (int) $params['per_page'];
        $total = 0;
        $visible = [];
        // Keep SQL's deterministic order, but paginate only after WordPress's object-specific checks.
        foreach (LocalMedia::readable_posts(self::matching_ids($args, $params)) as $post) {
            if (intdiv($total, $per_page) === $page - 1) $visible[$post->ID] = $post;
            ++$total;
        }

        $ids = array_keys($visible);
        if ($ids) _prime_post_caches($ids, false, true);
        $placements = $this->placements($ids);
        $extras = apply_filters('ccsb_media_item_extras', [], $ids);
        $items = [];
        foreach ($visible as $id => $post) {
            $items[] = $this->serialize($post) + ['folder' => (int) ($placements[$id]->folder_id ?? 0)] + ($extras[$id] ?? []);
        }
        return ['items'=>$items, 'total'=>$total, 'pages'=>(int) ceil($total / $per_page),
            'page'=>$page, 'metricsPending'=>$pending];
    }

    private static function matching_ids(array $args, array $params, bool $missing_metrics = false): array {
        $query = new \WP_Query();
        $filter = static function ($clauses, $candidate) use ($query, $params, $missing_metrics) {
            if ($candidate !== $query) return $clauses;
            $clauses = self::clauses($clauses, $params);
            if ($missing_metrics) $clauses['where'] .= MediaMetrics::missing_clause();
            return $clauses;
        };
        add_filter('posts_clauses', $filter, 10, 2);
        try {
            return $query->query($args);
        } finally {
            remove_filter('posts_clauses', $filter, 10);
        }
    }

    private static function visible_metrics_pending(array $args, array $params): bool {
        // A file awaiting indexing can fail a size or dimension filter until the metric is known.
        foreach (['sizeMin','sizeMax','widthMin','widthMax','heightMin','heightMax','orientation'] as $field) {
            unset($params['criteria']['filters'][$field]);
        }
        $params['sort'] = 'newest';
        foreach (LocalMedia::readable_posts(self::matching_ids($args, $params, true)) as $post) {
            return true;
        }
        return false;
    }

    private static function clauses(array $clauses, array $params): array {
        global $wpdb;
        $post = $wpdb->posts;
        if (!empty($params['mime'])) $clauses['where'] .= wp_post_mime_type_where($params['mime'], $post);
        if (!empty($params['exclude']) && isset($params['include'])) {
            // WP_Query gives post__in precedence over post__not_in; picker restrictions are an intersection.
            $clauses['where'] .= " AND $post.ID NOT IN (" . implode(',', array_map('intval', $params['exclude'])) . ')';
        }
        $clauses = apply_filters('ccsb_collection_clauses', $clauses, $params);
        if (!isset($params['criteria']) && ($params['search'] ?? '') !== '') {
            $like = '%' . $wpdb->esc_like($params['search']) . '%';
            $clauses['where'] .= $wpdb->prepare(" AND ($post.post_title LIKE %s OR EXISTS (
                SELECT 1 FROM %i ccsb_filename WHERE ccsb_filename.post_id=$post.ID
                AND ccsb_filename.meta_key='_wp_attached_file' AND SUBSTRING_INDEX(ccsb_filename.meta_value,'/',-1) LIKE %s
            ))", $like, $wpdb->postmeta, $like);
        }
        $placements = Organization::table('placements');
        if (isset($params['folder'])) {
            $clauses['where'] .= $wpdb->prepare(" AND EXISTS (SELECT 1 FROM $placements cp WHERE cp.attachment_id=$post.ID AND cp.folder_id=%d)", $params['folder']);
        } elseif ($params['category'] === 'unorganized') {
            $clauses['where'] .= " AND NOT EXISTS (SELECT 1 FROM $placements cp WHERE cp.attachment_id=$post.ID)";
        }
        [$type, $direction] = array_pad(explode('_', $params['sort'], 2), 2, '');
        $direction = $direction === 'desc' ? 'DESC' : 'ASC';
        $key = match ($type) {
            'name' => '_wp_attached_file',
            'size' => FileSize::KEY,
            default => null,
        };
        if ($key !== null) {
            $clauses['join'] .= $wpdb->prepare(" LEFT JOIN $wpdb->postmeta ccsb_sort ON ccsb_sort.meta_id=(
                SELECT cm.meta_id FROM $wpdb->postmeta cm FORCE INDEX (post_id) WHERE cm.post_id=$post.ID AND cm.meta_key=%s ORDER BY cm.meta_id LIMIT 1)", $key);
            $expression = $type === 'name' ? "SUBSTRING_INDEX(ccsb_sort.meta_value, '/', -1)" : 'CAST(ccsb_sort.meta_value AS SIGNED)';
            $unknown = $type === 'size' ? "($expression IS NULL OR $expression < 0) ASC, " : '';
            $clauses['orderby'] = "$unknown$expression $direction, $post.ID $direction";
        } elseif ($type === 'type') {
            $clauses['orderby'] = "SUBSTRING_INDEX($post.post_mime_type, '/', -1) $direction, $post.ID $direction";
        }
        return $clauses;
    }

    private function placements(array $ids): array {
        if (!$ids) return [];
        global $wpdb;
        $in = implode(',', array_map('intval', $ids));
        $table = Organization::table('placements');
        return $wpdb->get_results($wpdb->prepare(
            "SELECT attachment_id, folder_id FROM %i WHERE attachment_id IN ($in)", $table
        ), OBJECT_K) ?: [];
    }

    private function serialize(\WP_Post $post): array {
        $id = $post->ID;
        $metadata = wp_get_attachment_metadata($id) ?: [];
        $path = get_attached_file($id);
        $editable = current_user_can('edit_post', $id);
        $version = get_post_meta($id, '_ccsb_file_revision', true);
        $preview = static function (string $size) use ($id, $version): string {
            $url = wp_get_attachment_image_url($id, $size) ?: '';
            return $url && $version ? add_query_arg('ccsb_file', $version, $url) : $url;
        };
        return [
            'id' => $id,
            'filename' => wp_basename((string) $path),
            'title' => $post->post_title,
            'caption' => $editable ? $post->post_excerpt : '',
            'description' => $editable ? $post->post_content : '',
            'alt' => get_post_meta($id, '_wp_attachment_image_alt', true),
            'mime' => $post->post_mime_type,
            'url' => wp_get_attachment_url($id),
            'thumbnail' => $preview('medium'),
            'preview' => $preview('large'),
            'size' => FileSize::value($id, $metadata),
            'width' => $metadata['width'] ?? null, 'height' => $metadata['height'] ?? null,
            'date' => get_post_time('c', true, $post), 'editable' => $editable, 'deletable' => current_user_can('delete_post', $id),
        ];
    }
}
