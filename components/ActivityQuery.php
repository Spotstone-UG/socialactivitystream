<?php
namespace community\socialactivitystream\components;

use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerBlockedUsers;
use humhub\modules\friendship\models\Friendship;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/** Read-only, live projection. No events, fan-out table or metadata writes. */
final class ActivityQuery
{
    public static function contentTypes(): array
    {
        $types = [Post::class];
        if (Yii::$app->hasModule('peertube')) {
            foreach (['community\\videolibrary\\models\\Media', 'community\\videolibrary\\models\\LiveSession'] as $type) {
                if (class_exists($type)) {
                    $types[] = $type;
                }
            }
        }
        return $types;
    }

    private static function friends($left, $right): array
    {
        if (!Yii::$app->getModule('friendship')->isFriendshipEnabled()) {
            return ['=', new Expression('1'), 0];
        }
        $q = (new Query())->select('f1.id')->from(['f1' => Friendship::tableName()])
            ->innerJoin(['f2' => Friendship::tableName()], 'f2.user_id = f1.friend_user_id AND f2.friend_user_id = f1.user_id')
            ->where(['f1.user_id' => $left, 'f1.friend_user_id' => $right]);
        return ['exists', $q];
    }

    private static function notBlocked($container, $user): array
    {
        return ['not exists', (new Query())->select('b.user_id')->from(['b' => ContentContainerBlockedUsers::tableName()])
            ->where(['b.contentcontainer_id' => $container, 'b.user_id' => $user])];
    }

    /** Direction: viewer follows the actor. A pending friendship alone is not enough. */
    private static function network(User $viewer): Query
    {
        $follow = (new Query())->select('f.id')->from(['f' => 'user_follow'])
            ->where(['f.user_id' => $viewer->id, 'f.object_model' => User::class, 'f.object_id' => new Expression('actor.id')]);
        return (new Query())->select('actor.id')->from(['actor' => 'user'])
            ->where(['actor.status' => User::STATUS_ENABLED])
            ->andWhere(['in', 'actor.visibility', [User::VISIBILITY_REGISTERED_ONLY, User::VISIBILITY_ALL]])
            ->andWhere(['<>', 'actor.id', $viewer->id])
            ->andWhere(['or', ['exists', $follow], self::friends($viewer->id, new Expression('actor.id'))])
            ->andWhere(self::notBlocked($viewer->contentcontainer_id, new Expression('actor.id')))
            ->andWhere(self::notBlocked(new Expression('actor.contentcontainer_id'), $viewer->id))
            ->andWhere(['not in', 'actor.id', $viewer->getBlockedUserIds()]);
    }

    public static function interactions(User $viewer, ?array $contentIds = null): Query
    {
        // Resolve the current network once. The existing created_by indices can
        // then be used directly on the two interaction tables instead of
        // repeatedly evaluating relationship predicates per interaction.
        $network = self::network($viewer)->column();
        $like = (new Query())->select(['content_id', 'actor_id' => 'created_by', 'activity_at' => 'created_at', 'kind' => new Expression("'like'")])
            ->from('like')->where(['content_addon_record_id' => null])->andWhere(['in', 'created_by', $network]);
        $comment = (new Query())->select(['content_id', 'actor_id' => 'created_by', 'activity_at' => 'created_at', 'kind' => new Expression("'comment'")])
            ->from('comment')->where(['in', 'created_by', $network]);
        if ($contentIds !== null) {
            $like->andWhere(['in', 'content_id', $contentIds]);
            $comment->andWhere(['in', 'content_id', $contentIds]);
        }
        return $like->union($comment, true);
    }

    /**
     * Only reviewed original content with ordinary HumHub access. Explicitly exclude hidden,
     * archived, unpublished, blocked and dashboard-muted content from the social branch.
     * Private spaces need membership even if a damaged row claims public visibility.
     */
    public static function eligible(User $viewer, ?array $contentIds = null): Query
    {
        $membership = (new Query())->select('m.user_id')->from(['m' => Membership::tableName()])
            ->where(['m.user_id' => $viewer->id, 'm.status' => Membership::STATUS_MEMBER, 'm.space_id' => new Expression('sc.id')]);
        $muted = (clone $membership)->andWhere(['m.show_at_dashboard' => 0]);

        $profile = ['and',
            ['uc.status' => User::STATUS_ENABLED],
            ['in', 'uc.visibility', [User::VISIBILITY_REGISTERED_ONLY, User::VISIBILITY_ALL]],
            ['or', ['c.visibility' => Content::VISIBILITY_PUBLIC],
                ['and', ['c.visibility' => Content::VISIBILITY_PRIVATE], self::friends($viewer->id, new Expression('uc.id'))],
                ['and', ['c.visibility' => Content::VISIBILITY_PRIVATE], ['uc.id' => $viewer->id]]],
            self::notBlocked($viewer->contentcontainer_id, new Expression('uc.id')),
        ];
        $space = ['and', ['sc.status' => Space::STATUS_ENABLED],
            ['or', ['exists', $membership],
                ['and', ['in', 'sc.visibility', [Space::VISIBILITY_REGISTERED_ONLY, Space::VISIBILITY_ALL]], ['c.visibility' => Content::VISIBILITY_PUBLIC]]],
            ['in', 'c.visibility', [Content::VISIBILITY_PRIVATE, Content::VISIBILITY_PUBLIC]],
            ['not exists', $muted],
        ];
        $types = self::contentTypes();
        // Missing original records cannot be amplified (including orphaned content rows).
        $existing = ['or'];
        foreach ($types as $type) {
            if (Yii::$app->db->getTableSchema($type::tableName()) !== null) {
                $existing[] = ['and', ['c.object_model' => $type], ['exists',
                    (new Query())->select('origin.id')->from(['origin' => $type::tableName()])
                        ->where('origin.id = c.object_id')]];
            }
        }
        $q = (new Query())->select('c.id')->from(['c' => 'content'])
            ->innerJoin(['author' => 'user'], 'author.id = c.created_by')
            ->innerJoin(['cc' => 'contentcontainer'], 'cc.id = c.contentcontainer_id')
            ->leftJoin(['uc' => 'user'], 'uc.id = cc.pk AND cc.class = :saUserClass', [':saUserClass' => User::class])
            ->leftJoin(['sc' => 'space'], 'sc.id = cc.pk AND cc.class = :saSpaceClass', [':saSpaceClass' => Space::class])
            ->where(['c.state' => Content::STATE_PUBLISHED, 'c.stream_channel' => 'default', 'c.hidden' => 0, 'author.status' => User::STATUS_ENABLED])
            ->andWhere($existing)
            ->andWhere(['or', ['c.archived' => 0], ['c.archived' => null]])
            ->andWhere(['or', $profile, $space])
            ->andWhere(self::notBlocked($viewer->contentcontainer_id, new Expression('author.id')))
            ->andWhere(self::notBlocked(new Expression('author.contentcontainer_id'), $viewer->id))
            ->andWhere(self::notBlocked(new Expression('cc.id'), $viewer->id))
            ->andWhere(['not in', 'author.id', $viewer->getBlockedUserIds()]);
        if ($contentIds !== null) {
            $q->andWhere(['in', 'c.id', $contentIds]);
        }
        // A scheduled or mediathek-only video must never be discovered. The PeerTube module
        // also applies its own independent filter; this check protects the cursor and reasons.
        $mediaClass = 'community\\videolibrary\\models\\Media';
        if (in_array($mediaClass, $types, true)) {
            $table = $mediaClass::tableName();
            $schema = Yii::$app->db->getTableSchema($table);
            if ($schema && isset($schema->columns['publish_to_stream'])) {
                $published = (new Query())->select('m.id')->from(['m' => $table])
                    ->where('m.id = c.object_id')->andWhere(['m.publish_to_stream' => 1]);
                if (isset($schema->columns['stream_scheduled_at'])) {
                    $published->andWhere(['m.stream_scheduled_at' => null]);
                }
                $q->andWhere(['or', ['<>', 'c.object_model', $mediaClass], ['exists', $published]]);
            } else {
                $q->andWhere(['<>', 'c.object_model', $mediaClass]);
            }
        }
        return $q;
    }

    public static function rows(User $viewer, ?array $contentIds = null): Query
    {
        return (new Query())->from(['i' => self::interactions($viewer, $contentIds)])
            ->where(['in', 'i.content_id', self::eligible($viewer, $contentIds)]);
    }

    public static function aggregate(User $viewer, ?array $contentIds = null): Query
    {
        // Collapse interactions before the visibility checks. One original
        // ID is evaluated once, even if many network members interacted.
        $grouped = (new Query())->from(['i' => self::interactions($viewer, $contentIds)])
            ->select(['content_id' => 'i.content_id', 'activity_at' => new Expression('MAX(i.activity_at)')])
            ->groupBy('i.content_id');
        return (new Query())->from(['g' => $grouped])->select(['g.content_id','g.activity_at'])
            ->where(['in','g.content_id',self::eligible($viewer,$contentIds)]);
    }
}
