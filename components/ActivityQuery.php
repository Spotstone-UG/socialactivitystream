<?php
namespace community\socialactivitystream\components;

use humhub\modules\comment\models\Comment;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerBlockedUsers;
use humhub\modules\friendship\models\Friendship;
use humhub\modules\post\models\Post;
use humhub\modules\space\components\ActiveQuerySpace;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\base\Event;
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

    /** Select only a complete, known interaction schema; incomplete migrations fall back to native. */
    public static function interactionSchema(): ?string
    {
        $like = Yii::$app->db->getTableSchema('like');
        $comment = Yii::$app->db->getTableSchema('comment');
        if (!$like || !$comment) {
            return null;
        }
        $has = static fn($table, array $columns): bool => !array_diff($columns, array_keys($table->columns));
        if (!$has($like, ['created_by', 'created_at']) || !$has($comment, ['id', 'created_by', 'created_at'])) {
            return null;
        }
        if ($has($like, ['content_id', 'content_addon_record_id']) && $has($comment, ['content_id', 'parent_comment_id'])
            && !isset($like->columns['object_model']) && !isset($like->columns['object_id'])
            && !isset($comment->columns['object_model']) && !isset($comment->columns['object_id'])) {
            return 'modern';
        }
        if (!isset($like->columns['content_id']) && !isset($comment->columns['content_id'])
            && !isset($like->columns['content_addon_record_id']) && !isset($comment->columns['parent_comment_id'])
            && $has($like, ['object_model', 'object_id']) && $has($comment, ['object_model', 'object_id'])) {
            return 'legacy';
        }
        return null;
    }

    /** Conversations 1.22.5 stores both legacy and modern content reactions
     * by model class + ORIGINAL RECORD primary key, not HumHub content.id.
     * Its older post_emoji_reaction table was copied during migration, so do not
     * read it: removed reactions could otherwise reappear from stale rows.
     */
    private static function withEmojiReactions(Query $native, array $network, ?array $contentIds): Query
    {
        if (!Yii::$app->hasModule('conversations')) {
            return $native;
        }
        $table = Yii::$app->db->getTableSchema('content_emoji_reaction');
        if (!$table || array_diff(['content_model', 'content_id', 'user_id', 'emoji', 'created_at'], array_keys($table->columns))) {
            return $native;
        }
        $emoji = (new Query())->select(['content_id' => 'origin.id', 'actor_id' => 'reaction.user_id',
            'activity_at' => 'reaction.created_at', 'kind' => new Expression("'reaction'")])
            ->from(['reaction' => 'content_emoji_reaction'])
            ->innerJoin(['origin' => 'content'], 'origin.object_model = reaction.content_model AND origin.object_id = reaction.content_id')
            ->where(['in', 'reaction.user_id', $network])
            ->andWhere(['in', 'origin.object_model', self::contentTypes()]);
        if ($contentIds !== null) {
            $emoji->andWhere(['in', 'origin.id', $contentIds]);
        }
        return $native->union($emoji, true);
    }

    public static function interactions(User $viewer, ?array $contentIds = null): Query
    {
        // Resolve the current network once and use existing actor indices.
        $schema = self::interactionSchema();
        if ($schema === null) {
            return (new Query())->select(['content_id' => 'id', 'actor_id' => 'created_by',
                'activity_at' => 'created_at', 'kind' => new Expression("'comment'")])->from('content')->where('1=0');
        }
        $network = self::network($viewer)->column();
        if ($schema === 'modern') {
            $like = (new Query())->select(['content_id', 'actor_id' => 'created_by', 'activity_at' => 'created_at', 'kind' => new Expression("'like'")])
                ->from('like')->where(['content_addon_record_id' => null])->andWhere(['in', 'created_by', $network]);
            $comment = (new Query())->select(['content_id', 'actor_id' => 'created_by', 'activity_at' => 'created_at', 'kind' => new Expression("'comment'")])
                ->from('comment')->where(['in', 'created_by', $network]);
            if ($contentIds !== null) {
                $like->andWhere(['in', 'content_id', $contentIds]);
                $comment->andWhere(['in', 'content_id', $contentIds]);
            }
            return self::withEmojiReactions($like->union($comment, true), $network, $contentIds);
        }

        // HumHub 1.18 stores the source model and primary key rather than content.id.
        // Match both fields: equal IDs in unrelated tables must never amplify a post.
        $direct = static function (string $table, string $kind) use ($network, $contentIds): Query {
            $q = (new Query())->select(['content_id' => 'origin.id', 'actor_id' => 'interaction.created_by',
                'activity_at' => 'interaction.created_at', 'kind' => new Expression("'" . $kind . "'")])
                ->from(['interaction' => $table])
                ->innerJoin(['origin' => 'content'], 'origin.object_model = interaction.object_model AND origin.object_id = interaction.object_id')
                ->where(['in', 'interaction.created_by', $network])
                ->andWhere(['in', 'origin.object_model', self::contentTypes()]);
            if ($contentIds !== null) {
                $q->andWhere(['in', 'origin.id', $contentIds]);
            }
            return $q;
        };
        // Replies point at a comment, not at the post. Resolve the parent once,
        // like HumHub's 1.19 migration does; do not treat likes of comments as post likes.
        $reply = (new Query())->select(['content_id' => 'origin.id', 'actor_id' => 'reply.created_by',
            'activity_at' => 'reply.created_at', 'kind' => new Expression("'comment'")])
            ->from(['reply' => 'comment'])
            ->innerJoin(['parent' => 'comment'], 'parent.id = reply.object_id')
            ->innerJoin(['origin' => 'content'], 'origin.object_model = parent.object_model AND origin.object_id = parent.object_id')
            ->where(['reply.object_model' => Comment::class])
            ->andWhere(['in', 'reply.created_by', $network])
            ->andWhere(['in', 'origin.object_model', self::contentTypes()]);
        if ($contentIds !== null) {
            $reply->andWhere(['in', 'origin.id', $contentIds]);
        }
        return self::withEmojiReactions($direct('like', 'like')->union($direct('comment', 'comment'), true)->union($reply, true), $network, $contentIds);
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
        // A space-directory hook must not disable profile recommendations. Run
        // registered space visibility extensions through HumHub's actual query
        // and intersect their result with our existing restrictive space rules.
        if (Event::hasHandlers(ActiveQuerySpace::class, ActiveQuerySpace::EVENT_CHECK_VISIBILITY)) {
            if ($viewer->isCurrentUser()) {
                $visibleSpaces = Space::find()->visible($viewer)->select('space.id');
                $space[] = ['in', 'sc.id', $visibleSpaces];
            } else {
                // Hooks may consult the current session instead of an explicit viewer.
                $space[] = '1=0';
            }
        }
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
