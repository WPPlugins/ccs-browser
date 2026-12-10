<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

final class MediaTrash {
    private const BATCH = '_ccsb_trash_batch';
    private const REVIEW_LIMIT = 8;

    public static function register(bool $owns_transitions = true): void {
        add_action('rest_api_init', [self::class, 'routes']);
        if ($owns_transitions) add_action('attachment_updated', [self::class, 'forget_undo'], 10, 3);
    }

    public static function forget_undo(int $id, \WP_Post $after, \WP_Post $before): void {
        if ($after->post_status !== $before->post_status && in_array('trash', [$after->post_status, $before->post_status], true)) {
            delete_post_meta($id, self::BATCH);
        }
    }

    public static function routes(): void {
        $permission = static fn() => current_user_can('upload_files') ? true
            : Organization::error(__('You cannot manage Media Trash.', 'ccs-browser'), rest_authorization_required_code());
        register_rest_route('ccs-browser/v1', '/trash', [
            ['methods'=>'GET','permission_callback'=>$permission,'callback'=>[self::class,'listing'],
                'args'=>['before'=>['type'=>'integer','minimum'=>0,'default'=>0]]],
            ['methods'=>'POST','permission_callback'=>$permission,'callback'=>[self::class,'request'],
                'args'=>[
                    'ids'=>['type'=>'array','items'=>['type'=>'integer','minimum'=>1],'required'=>true,'minItems'=>1,'maxItems'=>200,'uniqueItems'=>true],
                    'action'=>['type'=>'string','enum'=>['trash','restore','delete','review'],'required'=>true],
                    'confirm'=>['type'=>'boolean','default'=>false],
                    'acknowledge'=>['type'=>'boolean','default'=>false],
                    'undo'=>['type'=>'string','format'=>'uuid'],
                ]],
        ]);
    }

    public static function listing(\WP_REST_Request $request) {
        global $wpdb;
        $before = (int) $request['before'];
        $visible = [];
        do {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM %i WHERE post_type='attachment' AND post_status='trash'
                 AND (%d=1 OR post_author=%d) AND (%d=0 OR ID<%d) ORDER BY ID DESC LIMIT 128",
                $wpdb->posts, current_user_can('edit_others_posts') ? 1 : 0, get_current_user_id(), $before, $before
            ));
            if ($wpdb->last_error) return Organization::error(__('Media Trash could not be loaded.', 'ccs-browser'), 503);
            foreach (LocalMedia::readable_posts(array_map('intval', $ids), 'trash') as $post) {
                $visible[] = $post;
                if (count($visible) === 25) break 2;
            }
            $before = (int) end($ids);
        } while (count($ids) === 128);

        $page = array_slice($visible, 0, 24);
        if ($page) update_meta_cache('post', array_column($page, 'ID'));
        return self::response(['files'=>array_map([self::class, 'display'], $page),
            'before'=>count($visible) === 25 ? (int) $page[23]->ID : 0]);
    }

    public static function display(\WP_Post $post): array {
        $id = $post->ID;
        return ['id'=>$id,'name'=>wp_basename((string) get_attached_file($id, true)),
            'title'=>$post->post_title,'date'=>get_post_time('c', true, $post),
            'mime'=>$post->post_mime_type,'url'=>wp_get_attachment_url($id),
            'thumb'=>wp_get_attachment_image_url($id, 'medium') ?: '',
            'editable'=>current_user_can('edit_post', $id),'deletable'=>current_user_can('delete_post', $id),
            'bytes'=>FileSize::value($id, wp_get_attachment_metadata($id) ?: [])];
    }

    public static function request(\WP_REST_Request $request) {
        $action = $request['action'];
        $ids = array_map('intval', $request['ids']);
        if ($action === 'review') return self::review($ids);
        if ($action === 'delete' && (!$request['confirm'] || !$request['acknowledge'])) return self::confirmation_error();
        if ($action === 'delete' && count($ids) > 8) {
            return Organization::error(__('Delete up to eight items per request.', 'ccs-browser'), 400);
        }
        return self::with_file_lock(static function () use ($ids, $action, $request) {
            $batch = $action === 'trash' ? wp_generate_uuid4() : '';
            $done = $failed = $reversible = [];
            foreach ($ids as $id) {
                $result = self::apply($id, $action, $batch, (string) $request['undo']);
                if (is_wp_error($result)) {
                    $failed[] = ['id'=>$id,'message'=>$result->get_error_message()];
                } else {
                    $done[] = $id;
                    if ($batch !== '' && get_post_meta($id, self::BATCH, true) === $batch) $reversible[] = $id;
                }
            }
            return self::response(['ids'=>$done,'failed'=>$failed,'undo'=>$reversible ? $batch : '', 'undoIds'=>$reversible]);
        });
    }

    private static function review(array $ids): \WP_REST_Response {
        $items = [];
        foreach (array_slice($ids, 0, self::REVIEW_LIMIT) as $id) {
            $post = get_post($id);
            if (!LocalMedia::readable($post) || $post->post_status !== 'trash' || !current_user_can('delete_post', $id)) continue;
            $reference = ['known'=>false,'possible'=>false,'incomplete'=>true];
            try {
                // Scan one page of supported fields. This preview never authorizes or gates deletion.
                $scan = MediaUsage::inspect($id, 0, 0);
                $reference['incomplete'] = $scan['partial'] || $scan['hidden'] || $scan['postAfter'] >= 0 || $scan['metaAfter'] >= 0;
                $reference['possible'] = $scan['blocked'];
                foreach ($scan['references'] as $match) {
                    if ($match['reference'] === 'Attachment parent') continue;
                    if ($match['strength'] === 'confirmed') $reference['known'] = true;
                    else $reference['possible'] = true;
                }
                if (!$reference['known']) {
                    // A direct featured image relationship can be found even beyond the sampled pages.
                    $featured = get_posts([
                        'post_type'=>'any','post_status'=>'any','numberposts'=>1,'fields'=>'ids',
                        'meta_key'=>'_thumbnail_id','meta_value'=>(string) $id,
                        'update_post_meta_cache'=>false,'update_post_term_cache'=>false,
                    ]);
                    if ($featured) {
                        $reference['known'] = current_user_can('edit_post', $featured[0]);
                        $reference['incomplete'] = $reference['incomplete'] || !$reference['known'];
                    }
                }
            } catch (\Throwable $error) {
                // Unavailable or interrupted reference information is advisory too.
            }
            $items[] = ['id'=>$id,'title'=>$post->post_title ?: wp_basename((string) get_attached_file($id, true))] + $reference;
        }
        return self::response(['items'=>$items,'unreviewed'=>count($ids)-count($items)]);
    }

    /** Keep the Pro single-item endpoint with the same acknowledgment requirement. */
    public static function legacy_action(\WP_REST_Request $request) {
        if (!$request['confirm'] || ($request['action'] === 'delete' && !$request['acknowledge'])) return self::confirmation_error();
        $id = (int) $request->get_url_params()['id'];
        $action = $request['action'];
        return self::with_file_lock(static function () use ($id, $action) {
            $result = self::apply($id, $action);
            return is_wp_error($result) ? $result : ['id'=>$id,'action'=>$action];
        });
    }

    private static function confirmation_error(): \WP_Error {
        return Organization::error(__('Explicit confirmation and acknowledgment of permanent deletion are required.', 'ccs-browser'), 400);
    }

    private static function response(array $data): \WP_REST_Response {
        return new \WP_REST_Response($data, 200, ['Cache-Control'=>'private, no-store']);
    }

    public static function claim(string $scope, int $wait): ?callable {
        global $wpdb;
        // Share the existing file-operation lock across standalone and embedded runtimes.
        $key = 'ccsb-ops:' . md5(DB_NAME . ':' . $wpdb->prefix . ':' . $scope);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $key, $wait)) !== '1') return null;
        return static fn() => $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }

    private static function with_file_lock(callable $action) {
        $release = self::claim('files', 3);
        if (!$release) return Organization::error(__('Another media operation is running. Retry in a moment.', 'ccs-browser'), 503);
        try { return $action(); }
        finally { $release(); }
    }

    private static function apply(int $id, string $action, string $batch = '', string $undo = '') {
        $post = get_post($id);
        if (!LocalMedia::readable($post) || !current_user_can($action === 'restore' ? 'edit_post' : 'delete_post', $id)) {
            return Organization::error(__('You cannot perform that action on this attachment.', 'ccs-browser'), 403);
        }
        $blocked = static fn($message) => Organization::error($message, 409);
        if (RecoveryGuard::pending($id)) return $blocked(__('File recovery is pending. Retry after it finishes.', 'ccs-browser'));
        if ($action === 'trash') {
            if ($post->post_status !== 'inherit') return $blocked(__('This attachment is no longer in the library.', 'ccs-browser'));
            if (!self::move($post) || get_post($id)?->post_status !== 'trash') {
                return $blocked(__('WordPress could not move this attachment to Trash.', 'ccs-browser'));
            }
            if ($batch !== '') update_post_meta($id, self::BATCH, $batch);
            return true;
        }
        if ($post->post_status !== 'trash') return $blocked(__('The attachment must be in Trash for this action.', 'ccs-browser'));
        if ($action === 'restore') {
            if ($undo !== '' && get_post_meta($id, self::BATCH, true) !== $undo) {
                return $blocked(__('This item was changed after your Trash action. Review it in Media Trash.', 'ccs-browser'));
            }
            if (!wp_untrash_post($id) || get_post($id)?->post_status !== 'inherit') {
                return $blocked(__('WordPress could not restore this attachment.', 'ccs-browser'));
            }
            return true;
        }
        try {
            MediaFileSafety::assert_deletable($id);
            if (!wp_delete_attachment($id, true) || get_post($id)) {
                return $blocked(__('WordPress could not permanently delete this attachment.', 'ccs-browser'));
            }
        } catch (\RuntimeException $error) {
            return $blocked($error->getMessage());
        }
        return true;
    }

    private static function move(\WP_Post $post): bool {
        $id = $post->ID;
        if (EMPTY_TRASH_DAYS) {
            // Keep the recoverable item out of the core scheduled purge. MEDIA_TRASH gates native UI,
            // and does not gate wp_trash_post() itself.
            $retain = static fn($result, $post_id, $key) => (int) $post_id === $id && $key === '_wp_trash_meta_time' ? true : $result;
            add_filter('add_post_metadata', $retain, 10, 3);
            try { return (bool) wp_trash_post($id); }
            finally { remove_filter('add_post_metadata', $retain, 10); }
        }
        // With core Trash disabled, wp_trash_post() would permanently delete. Use the same
        // status transition and hooks, with no automatic-purge timestamp.
        $status = $post->post_status;
        $override = apply_filters('pre_trash_post', null, $post, $status);
        if ($override !== null) return (bool) $override;
        do_action('wp_trash_post', $id, $status);
        if (!update_post_meta($id, '_wp_trash_meta_status', $status)
            && get_post_meta($id, '_wp_trash_meta_status', true) !== $status) return false;
        if (!wp_update_post(['ID'=>$id,'post_status'=>'trash'])) return false;
        wp_trash_post_comments($id);
        do_action('trashed_post', $id, $status);
        return true;
    }
}
