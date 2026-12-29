<?php
namespace community\socialactivitystream\components;

use humhub\modules\stream\actions\Stream;
use humhub\modules\stream\models\StreamQuery;
use yii\db\Expression;

final class Cursor
{
    /** Keep native content-ID keyset pagination but compare the viewer-specific effective time. */
    public static function apply(StreamQuery $stream): bool
    {
        if ($stream->contentId) {
            return true;
        }
        $query = $stream->query();
        $updated = $stream->sort === Stream::SORT_UPDATED_AT;
        $field = $updated ? 'stream_sort_date' : 'created_at';
        $date = "GREATEST(content.$field, COALESCE(sa_activity.activity_at, content.$field))";
        $from = $stream->from;
        $to = $stream->to;
        if ($from || $to) {
            $param = $from ? ':from' : ':to';
            $op = $from ? '<' : '>';
            $oldIdOp = $updated ? ($from ? '>' : '<') : $op;
            $native = ['or', "content.$field $op (SELECT $field FROM content wd WHERE wd.id=$param)",
                ['and', "content.$field = (SELECT $field FROM content wd WHERE wd.id=$param)", "content.id $oldIdOp $param"]];
            // No assumptions about the condition structure of other HumHub versions.
            $found = false;
            // The anchor needs exactly one original ID, not a second
            // materialization of the entire viewer's interaction history.
            $activitySql = ActivityQuery::aggregate($stream->user, [(int)($from ?: $to)])->createCommand()->getRawSql();
            $cursor = "(SELECT GREATEST(wd.$field, COALESCE(sa_cursor.activity_at, wd.$field)) FROM content wd LEFT JOIN ($activitySql) sa_cursor ON sa_cursor.content_id = wd.id WHERE wd.id=$param)";
            // A deleted anchor yields NULL, exactly as with native HumHub pagination.
            $replacement = ['or', "$date $op $cursor", ['and', "$date = $cursor", "content.id $op $param"]];
            $where = self::replace($query->where, $native, $replacement, $found);
            if (!$found) {
                return false;
            }
            $query->where($where);
        }
        $query->orderBy(new Expression("$date DESC, content.id DESC"));
        return true;
    }

    private static function replace($node, array $native, array $replacement, bool &$found)
    {
        if ($node === $native) {
            $found = true;
            return $replacement;
        }
        if (is_array($node)) {
            foreach ($node as $key => $child) {
                if (is_array($child)) {
                    $node[$key] = self::replace($child, $native, $replacement, $found);
                }
            }
        }
        return $node;
    }
}
