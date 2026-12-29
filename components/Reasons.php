<?php
namespace community\socialactivitystream\components;

use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\helpers\Html;

final class Reasons
{
    public static function canShow(Content $content, User $viewer): bool
    {
        $container = $content->container;
        if (!$content->canView($viewer) || !$container || $container->isBlockedForUser($viewer)
            || $content->state != Content::STATE_PUBLISHED || $content->stream_channel !== 'default'
            || $content->hidden || $content->archived
            || ($container instanceof Space && $container->visibility == Space::VISIBILITY_NONE && !$container->isMember($viewer))) {
            return false;
        }
        $model = $content->getModel();
        return $model && (!method_exists($model, 'canBeViewedBy') || $model->canBeViewedBy($viewer));
    }

    /** Fetch just the returned page; group by original content, actor and kind. */
    public static function forPage(User $viewer, array $contentIds): array
    {
        if (!$contentIds) {
            return [];
        }
        $rows = ActivityQuery::rows($viewer, $contentIds)->select(['i.content_id', 'i.actor_id', 'i.kind'])
            ->andWhere(['in', 'i.content_id', $contentIds])->distinct()->all();
        if (!$rows) {
            return [];
        }
        $actors = User::find()->where(['id' => array_unique(array_column($rows, 'actor_id'))])->indexBy('id')->all();
        $contents = Content::find()->where(['id' => array_unique(array_column($rows, 'content_id'))])->indexBy('id')->all();
        $grouped = [];
        foreach ($rows as $row) {
            $actor = $actors[$row['actor_id']] ?? null;
            $content = $contents[$row['content_id']] ?? null;
            if (!$actor || !$actor->isVisible() || !$content || !self::canShow($content, $viewer)) {
                continue;
            }
            $grouped[$row['content_id']][$row['actor_id']]['name'] = $actor->displayName;
            $grouped[$row['content_id']][$row['actor_id']][$row['kind']] = true;
        }
        $reasons = [];
        foreach ($grouped as $id => $people) {
            $people = array_values($people);
            if (count($people) === 1) {
                $p = $people[0];
                $reacted = isset($p['reaction']) || isset($p['like']);
                $msg = $reacted && isset($p['comment']) ? '{name} reacted to and commented on this post.'
                    : (isset($p['comment']) ? '{name} commented on this post.'
                        : (isset($p['reaction']) ? '{name} reacted to this post.' : '{name} liked this post.'));
                $reasons[$id] = Yii::t('SocialactivitystreamModule.base', $msg, ['name' => $p['name']]);
            } elseif (count($people) === 2) {
                $reasons[$id] = Yii::t('SocialactivitystreamModule.base', '{first} and {second} interacted with this post.', ['first' => $people[0]['name'], 'second' => $people[1]['name']]);
            } else {
                $reasons[$id] = Yii::t('SocialactivitystreamModule.base', 'Several people in your network interacted with this post.');
            }
        }
        return $reasons;
    }

    /** Insert inside the existing widget root, preserving HumHub's root and interaction controls. */
    public static function decorate(string $output, string $reason): string
    {
        $label = Html::tag('div', Html::encode($reason), ['class' => 'social-activity-reason text-muted small', 'style' => 'padding:8px 15px 0']);
        return preg_replace_callback('/<div\b[^>]*\bdata-stream-entry=(?:"1"|\x271\x27)[^>]*>/i', static fn($match) => $match[0] . $label, $output, 1) ?? $output;
    }
}
