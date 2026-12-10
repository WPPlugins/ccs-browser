<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

defined('ABSPATH') || exit;

/** UTF-8 newline-delimited JSON. No serialized PHP, paths outside uploads, or executable imports. */
final class Format {
    public const MAX_FOLDERS = 4000;
    public const MAX_TAGS = 2000;
    public const MAX_RECORDS = 150000;
    public const PHASES = ['folder'=>1,'tag'=>2,'placement'=>3,'tagging'=>4,'smart'=>5];

    public static function site(): string {
        return hash_hmac('sha256', untrailingslashit(site_url()), wp_salt('auth'));
    }

    public static function source_name(string $value, int $limit): string {
        $name = sanitize_text_field($value);
        $name = wp_html_excerpt($name,$limit,'');
        if ($name === '') return __('Untitled folder', 'ccs-browser');
        return $name;
    }

    public static function invalid(): \RuntimeException {
        return new \RuntimeException(esc_html__('Invalid or unsupported organization record.', 'ccs-browser'));
    }

    public static function integer($value, int $minimum=0, int $max=9007199254740991): int {
        if (!is_int($value) || $value<$minimum || $value>$max) throw self::invalid();
        return $value;
    }

    public static function name($value, int $limit): string {
        if (!is_string($value) || $value==='' || self::source_name($value,$limit)!==$value) throw self::invalid();
        return $value;
    }

    public static function keys(array $value, array $allowed): void {
        if (array_diff(array_keys($value),$allowed)) throw self::invalid();
    }

    public static function record(array $row, bool $local = true): array {
        $type = $row['type'] ?? null;
        if (!is_string($type) || !isset(self::PHASES[$type])) throw self::invalid();
        if ($type==='folder') {
            self::keys($row,['type','id','parent','name','position','color']);
            $color=$row['color']??null;
            if (!is_string($color) || !preg_match('/^#[a-f0-9]{6}$/iD',$color)) throw self::invalid();
            return ['type'=>$type,'id'=>self::integer($row['id']??null,1),'parent'=>self::integer($row['parent']??null),
                'name'=>self::name($row['name']??null,120),'position'=>self::integer($row['position']??null,0,4294967295),'color'=>strtolower($color)];
        }
        if ($type==='tag') {
            self::keys($row,['type','id','name']);
            return ['type'=>$type,'id'=>self::integer($row['id']??null,1),'name'=>self::name($row['name']??null,80)];
        }
        $extension = apply_filters('ccsb_migration_record', null, $row, $local);
        if ($extension !== null) return $extension;
        self::keys($row,['type','target','attachment','secondary']);
        $attachment=$row['attachment']??null;
        if ($local && is_int($attachment)) {
            $attachment=self::integer($attachment,1);
        } else {
            throw self::invalid();
        }
        return ['type'=>$type,'target'=>self::integer($row['target']??null,1),'attachment'=>$attachment,
            'secondary'=>self::integer($row['secondary']??0)];
    }

    /** Stable depth-first order guarantees that parents exist before each child is applied. */
    public static function graph(array $folders): array {
        if (count($folders)>self::MAX_FOLDERS) throw self::invalid();
        $ids = array_column($folders,null,'id');
        if (count($ids)!==count($folders)) throw self::invalid();
        $children = [];
        foreach ($folders as $folder) {
            if ($folder['parent'] && !isset($ids[$folder['parent']])) {
                throw new \RuntimeException(esc_html__('A folder refers to a missing parent.', 'ccs-browser'));
            }
            $children[$folder['parent']][]=$folder;
        }
        foreach ($children as &$siblings) {
            usort($siblings,static fn($a,$b)=>[$a['position'],$a['id']] <=> [$b['position'],$b['id']]);
        }
        unset($siblings);
        $stack = array_reverse($children[0]??[]);
        $result=[];
        $depths=[0=>-1];
        while ($stack) {
            $folder=array_pop($stack);
            $folder['depth']=$depths[$folder['parent']]+1;
            if ($folder['depth']>128) throw new \RuntimeException(esc_html__('The folder hierarchy exceeds the supported nesting depth.', 'ccs-browser'));
            $depths[$folder['id']]=$folder['depth'];
            $result[]=$folder;
            foreach (array_reverse($children[$folder['id']]??[]) as $child) $stack[]=$child;
        }
        if (count($result)!==count($folders)) throw new \RuntimeException(esc_html__('The imported folder hierarchy contains a cycle.', 'ccs-browser'));
        return $result;
    }

}
