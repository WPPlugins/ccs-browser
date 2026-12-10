<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

use CottonCreativeStudio\CCSBrowser\Organization;

defined('ABSPATH') || exit;

/** Only inserts CCSBrowser organization and records exact effects for conservative undo. */
final class Effects {
    public static function skip(string $reason): array {
        return ['status'=>'skipped','reason'=>$reason];
    }
    public static function same(int $id): array {
        return ['status'=>'existing','object_id'=>$id];
    }
    public static function added(int $id,int $target=0,array $effect=[]): array {
        return ['status'=>'applied','object_id'=>$id,'target_id'=>$target,'effect'=>Store::json($effect)];
    }

    public static function apply(array $job,array $item,array $record): array {
        return match($record['type']) {
            'folder'=>self::folder($job,$record),
            'placement'=>self::assignment($job,(int)$item['object_id'],$record),
            default=>apply_filters('ccsb_migration_effect', self::skip('extension-unavailable'), $job, $item, $record),
        };
    }

    private static function folder(array $job,array $record): array {
        global $wpdb;
        $table=Organization::table('folders');
        $origin=$job['origin'];
        $ref=$record['id'];
        $parentRef=$record['parent'];
        $existing=Store::mapped($origin,1,$ref);
        if (!$existing && !empty($job['data']['same'])) $existing=$ref;
        if ($existing && Organization::folder_exists($existing)) {
            Store::link($origin,1,$ref,$existing);
            return self::same($existing);
        }
        $parent=0;
        if ($parentRef || ($ref && empty($job['data']['same']))) {
            $parent=Store::mapped($origin,1,$parentRef);
            if (!$parent || !Organization::folder_exists($parent)) return self::skip('missing-target');
        }
        $name=$record['name'];
        if (!$ref) {
            $base=sprintf(
                /* translators: %s: media organization plugin name. */
                __('Imported from %s','ccs-browser'),$job['data']['label']
            );
            $name=$base;
            for ($i=2;$i<20;$i++) {
                if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE parent_id=0 AND name=%s LIMIT 1',$table,$name))) break;
                $name=$base.' ('.$i.')';
            }
            if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE parent_id=0 AND name=%s LIMIT 1',$table,$name))) {
                $name=$base.' #'.$job['id'];
            }
        }
        $position=1+(int)$wpdb->get_var($wpdb->prepare('SELECT MAX(position) FROM %i WHERE parent_id=%d',$table,$parent));
        $data=['parent_id'=>$parent,'name'=>$name,'color'=>$record['color'],'position'=>$position];
        Store::checked($wpdb->insert($table,$data));
        $id=(int)$wpdb->insert_id;
        Store::link($origin,1,$ref,$id);
        return self::added($id,$parent,$data);
    }

    private static function assignment(array $job,int $id,array $record): array {
        global $wpdb;
        $media=$wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM %i WHERE ID=%d AND post_type='attachment' AND post_status='inherit' FOR UPDATE",$wpdb->posts,$id
        ));
        if (!$media || !Matching::accessible($id)) return self::skip('missing-attachment');
        if (is_array($record['attachment']) && !Matching::revalidate($id,$record['attachment'],!empty($job['data']['same']))) {
            return self::skip('attachment-changed');
        }
        $target=Store::mapped($job['origin'],1,$record['target']);
        if (!$target) return self::skip('missing-target');
        if (!Organization::folder_exists($target)) return self::skip('missing-target');
        $table=Organization::table('placements');
        $existing=(int)$wpdb->get_var($wpdb->prepare('SELECT folder_id FROM %i WHERE attachment_id=%d',$table,$id));
        if ($existing===$target) return self::same($id);
        if ($existing) return self::skip('placement-in-use');
        // MyISAM releases its read lock after each statement. Check the attachment in the insert itself so
        // native deletion either runs before this read or cleans up the inserted placement afterwards.
        $inserted=$wpdb->query($wpdb->prepare(
            "INSERT INTO %i (attachment_id,folder_id) SELECT ID,%d FROM %i
             WHERE ID=%d AND post_type='attachment' AND post_status='inherit'",
            $table,$target,$wpdb->posts,$id
        ));
        Store::checked($inserted);
        if (!$inserted) return self::skip('missing-attachment');
        return self::added($id,$target);
    }

    public static function undo(array $job,array $item): bool {
        global $wpdb;
        $phase=(int)$item['phase'];
        $id=(int)$item['object_id'];
        $target=(int)$item['target_id'];
        $ref=(int)$item['ref'];
        $effect=json_decode($item['effect'],true,24,JSON_THROW_ON_ERROR);
        $origin=$job['origin'];
        if ($phase===3) {
            if (!Matching::accessible($id)) return false;
            $deleted=$wpdb->delete(Organization::table('placements'),['attachment_id'=>$id,'folder_id'=>$target]);
            Store::checked($deleted);
            return $deleted===1;
        }
        if ($phase!==1) return (bool) apply_filters('ccsb_migration_undo_effect', false, $job, $item);
        $table=Organization::table('folders');
        $folder=$wpdb->get_row($wpdb->prepare('SELECT parent_id,name,color,position FROM %i WHERE id=%d',$table,$id),ARRAY_A);
        if (!$folder || (int)$folder['parent_id']!==$effect['parent_id'] || $folder['name']!==$effect['name']
            || $folder['color']!==$effect['color'] || (int)$folder['position']!==$effect['position']) return false;
        if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE parent_id=%d LIMIT 1',$table,$id))
            || $wpdb->get_var($wpdb->prepare('SELECT attachment_id FROM %i WHERE folder_id=%d LIMIT 1',
                Organization::table('placements'),$id))) return false;
        Store::checked($wpdb->delete($table,['id'=>$id]));
        Store::unlink($origin,$phase,$ref,$id);
        return true;
    }
}
