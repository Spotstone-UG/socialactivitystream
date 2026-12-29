<?php
/** Only run against disposable HumHub 1.18.6 or 1.19.6 installations. */
$root = getenv('HUMHUB_TEST_ROOT');
if (getenv('HUMHUB_TEST_DISPOSABLE') !== '1' || !$root || !($root = realpath($root))) {
    fwrite(STDERR, "A disposable HumHub installation is required.\n");
    exit(2);
}
$protected = $root . '/protected';
$loader = require $protected . '/vendor/autoload.php';
$loader->addClassMap(['humhub\\services\\BootstrapService' => $protected . '/humhub/services/BootstrapService.php']);
require $protected . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@humhub', $protected . '/humhub');
// The Conversations web-facing reaction service calls Application::getUser().
// The console application has the same user component but no web getter.
$app = new class((new humhub\services\BootstrapService())->getConfig('console')) extends humhub\components\console\Application {
    public function getUser() { return $this->get('user'); }
};

use community\socialactivitystream\components\ActivityQuery;
use community\socialactivitystream\components\Reasons;
use community\socialactivitystream\components\SocialFilter;
use humhub\modules\content\models\Content;
use humhub\modules\dashboard\stream\DashboardStreamQuery;
use humhub\modules\user\stream\ProfileStreamQuery;
use humhub\modules\user\models\User;
use humhub\modules\friendship\models\Friendship;
use humhub\modules\like\models\Like;
use humhub\modules\comment\models\Comment;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\space\models\Membership;
use humhub\modules\stream\actions\Stream;
use humhub\modules\content\models\ContentContainerBlockedUsers;

$count = 0;
function check($ok, string $message): void {
    global $count;
    if (!$ok) throw new RuntimeException($message);
    ++$count;
    echo "PASS: $message\n";
}
function identity(User $user): void {
    Yii::$app->user->setIdentity($user);
    Yii::$app->runtimeCache->flush();
}
function person(string $label): User {
    $suffix = bin2hex(random_bytes(5));
    $u = new User(['username' => $label.$suffix, 'email' => $label.$suffix.'@example.invalid', 'status' => User::STATUS_ENABLED, 'visibility' => User::VISIBILITY_REGISTERED_ONLY]);
    if (!$u->save()) throw new RuntimeException(json_encode($u->errors));
    return $u;
}
function post($container, User $author, string $label, string $at, int $visibility = Content::VISIBILITY_PUBLIC): Post {
    identity($author);
    $p = new Post($container, ['message' => $label]);
    $p->content->visibility = $visibility;
    if (!$p->save()) throw new RuntimeException(json_encode($p->errors));
    Content::updateAll(['created_at' => $at, 'stream_sort_date' => $at, 'visibility' => $visibility], ['id' => $p->content->id]);
    $p->content->refresh();
    return $p;
}
function like($p, User $actor, string $at): Like {
    identity($actor);
    $attributes = ActivityQuery::interactionSchema() === 'legacy'
        ? ['object_model' => $p::class, 'object_id' => $p->id]
        : ['content_id' => $p->content->id];
    if ($p instanceof Comment && ActivityQuery::interactionSchema() === 'modern') {
        $attributes['content_addon_record_id'] = \humhub\models\RecordMap::getId($p);
    }
    $l = new Like($attributes);
    if (!$l->save()) throw new RuntimeException(json_encode($l->errors));
    Like::updateAll(['created_at' => $at], ['id' => $l->id]);
    $l->refresh();
    return $l;
}
function comment($p, User $actor, string $at): Comment {
    identity($actor);
    $attributes = ActivityQuery::interactionSchema() === 'legacy'
        ? ['object_model' => $p::class, 'object_id' => $p->id]
        : ['content_id' => $p->content->id, 'parent_comment_id' => $p instanceof Comment ? $p->id : null];
    $c = new Comment($attributes + ['message' => 'Fixture comment']);
    if (!$c->save()) throw new RuntimeException(json_encode($c->errors));
    Comment::updateAll(['created_at' => $at], ['id' => $c->id]);
    $c->refresh();
    return $c;
}
function dashboard(array $options): DashboardStreamQuery {
    if (property_exists(DashboardStreamQuery::class, 'activity')) {
        $options['activity'] = false;
    }
    return new DashboardStreamQuery($options);
}
function query(User $viewer, array $ids, string $sort = Stream::SORT_CREATED_AT, int $from = 0, int $to = 0, int $limit = 20): DashboardStreamQuery {
    identity($viewer);
    $q = dashboard(['user' => $viewer, 'sort' => $sort, 'from' => $from, 'to' => $to, 'limit' => $limit, 'includes' => [Post::class]]);
    $q->query()->andWhere(['content.id' => $ids]);
    return $q;
}
function result(User $viewer, array $ids, string $sort = Stream::SORT_CREATED_AT, int $from = 0, int $to = 0, int $limit = 20): array {
    return array_map(static fn($c) => (int)$c->id, query($viewer, $ids, $sort, $from, $to, $limit)->all());
}
check($app->hasModule('socialactivitystream'), 'Module enabled');
check(in_array(ActivityQuery::interactionSchema(), ['legacy', 'modern'], true), 'Known interaction schema detected');

$app->getModule('friendship')->settings->set('enable', 1);
$app->getModule('dashboard')->autoIncludeProfilePosts = null;
$admin = User::findOne(['username' => 'admin']);
identity($admin);
$a = person('author'); $b = person('actor'); $c = person('viewer'); $d = person('next'); $x = person('unrelated');
$p = post($a, $a, 'Original post', '2026-01-01 10:00:00');
$native = post($c, $c, 'Native stream post', '2026-01-02 10:00:00');
$id = (int)$p->content->id; $nid = (int)$native->content->id; $ids = [$id, $nid];
check(result($c, $ids) === [$nid], 'Before interaction: exact native stream behavior');
$l = like($p, $b, '2026-01-03 10:00:00');
check(result($c, $ids) === [$nid], 'Unrelated actor does not distribute');
check($b->follow($c, false), 'Viewer follows actor');
check(result($c, $ids) === [$id, $nid], 'Followed actor like adds original and orders by activity');
$r = Reasons::forPage($c, [$id]);
check(isset($r[$id]) && str_contains($r[$id], $b->displayName), 'Reason identifies actual actor');
check(result($x, $ids) === [], 'Unrelated viewer receives nothing');
check($c->follow($d, false), 'Next viewer follows first viewer');
check(result($d, [$id]) === [], 'Displaying original does not distribute');
$chain = like($p, $c, '2026-01-04 10:00:00');
check(result($d, [$id]) === [$id], 'Actual second interaction distributes to next network');
$chain->delete();
check(result($d, [$id]) === [], 'Removing chain interaction removes extra display');
$cm = comment($p, $b, '2026-01-04 10:00:00');
check(count(result($c, $ids)) === 2, 'Multiple interactions preserve one original');
check(isset(Reasons::forPage($c, [$id])[$id]), 'Combined reason present');
$l->delete();
check(result($c, $ids) === [$id, $nid], 'Comment alone still distributes');
$cm->delete();
check(result($c, $ids) === [$nid], 'Deleting last interaction removes additional display');
$parentComment = comment($p, $x, '2026-01-04 10:00:00');
$commentLike = like($parentComment, $b, '2026-01-04 11:00:00');
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Like on comment is not a like on original');
$commentLike->delete();
$reply = comment($parentComment, $b, '2026-01-04 12:00:00');
check(result($c, $ids) === [$id, $nid] && isset(Reasons::forPage($c, [$id])[$id]), 'Reply resolves the original post');
$reply->delete();
$parentComment->delete();
check(result($c, $ids) === [$nid], 'Deleting reply removes amplification');
$l = like($p, $b, '2026-01-05 10:00:00');
$b->unfollow($c);
check(result($c, $ids) === [$nid], 'Unfollow removes additional display');
identity($c);
check(Friendship::add($c, $b) && Friendship::add($b, $c), 'Accepted friendship created');
$b->unfollow($c);
check(result($c, $ids) === [$id, $nid], 'Confirmed friend without follow distributes');
check(result($c, $ids, Stream::SORT_CREATED_AT, $id) === [$nid], 'Created-sort load more uses activity cursor');
check(result($c, $ids, Stream::SORT_CREATED_AT, 0, $nid) === [$id], 'Created-sort newer page uses activity cursor');
check(result($c, $ids, Stream::SORT_UPDATED_AT, $id) === [$nid], 'Updated-sort load more uses activity cursor');
check(result($c, $ids, Stream::SORT_UPDATED_AT, 0, $nid) === [$id], 'Updated-sort newer page uses activity cursor');
Friendship::cancel($c, $b);
$b->unfollow($c);
check(result($c, $ids) === [$nid], 'Ended friendship removes reason and additional item');
$b->follow($c, false);
Content::updateAll(['visibility' => Content::VISIBILITY_PRIVATE], ['id' => $id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Private profile post not disclosed to unauthorized viewer');
Content::updateAll(['visibility' => Content::VISIBILITY_PUBLIC], ['id' => $id]);
check(result($c, $ids) === [$id, $nid], 'Restored public content again eligible');
identity($admin);
$s = new Space(['name' => 'Private fixture '.bin2hex(random_bytes(4)), 'visibility' => Space::VISIBILITY_NONE, 'join_policy' => Space::JOIN_POLICY_NONE]);
check($s->save(), 'Private space created');
$s->addMember($a->id, 1, true); $s->addMember($b->id, 1, true);
$pr = post($s, $a, 'Private Space post', '2026-01-01 11:00:00', Content::VISIBILITY_PRIVATE);
$sid = (int)$pr->content->id;
$sl = like($pr, $b, '2026-01-05 10:00:00');
check(result($c, [$sid]) === [] && !Reasons::forPage($c, [$sid]), 'Private space inaccessible: neither original nor reason');
identity($admin); $s->addMember($c->id, 1, true);
check(result($c, [$sid]) === [$sid] && isset(Reasons::forPage($c, [$sid])[$sid]), 'Authorized space member sees original and reason');
Membership::updateAll(['show_at_dashboard' => 0], ['space_id' => $s->id, 'user_id' => $c->id]);
check(result($c, [$sid]) === [] && !Reasons::forPage($c, [$sid]), 'Muted space not reintroduced');
Membership::updateAll(['show_at_dashboard' => 1], ['space_id' => $s->id, 'user_id' => $c->id]);
identity($admin); $s->removeMember($c->id);
check(result($c, [$sid]) === [] && !Reasons::forPage($c, [$sid]), 'Revoked membership removes original and reason');
Content::updateAll(['visibility' => Content::VISIBILITY_PUBLIC], ['id' => $sid]);
check(result($c, [$sid]) === [] && !Reasons::forPage($c, [$sid]), 'Private Space visibility protects even inconsistent public row');
Content::updateAll(['visibility' => Content::VISIBILITY_PRIVATE], ['id' => $sid]);
Yii::$app->db->createCommand()->insert(ContentContainerBlockedUsers::tableName(), ['contentcontainer_id' => $b->contentcontainer_id, 'user_id' => $c->id])->execute();
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Reverse actor blocking removes distribution and reason');
Yii::$app->db->createCommand()->delete(ContentContainerBlockedUsers::tableName(), ['contentcontainer_id' => $b->contentcontainer_id, 'user_id' => $c->id])->execute();
Content::updateAll(['hidden' => 1], ['id' => $id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Hidden post not amplified');
Content::updateAll(['hidden' => 0, 'state' => Content::STATE_DELETED], ['id' => $id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Deleted content not amplified');
Content::updateAll(['state' => Content::STATE_PUBLISHED], ['id' => $id]);
Content::updateAll(['stream_channel' => null], ['id' => $id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'No-stream content not amplified');
Content::updateAll(['stream_channel' => 'default'], ['id' => $id]);
check(result($c, $ids) === [$id, $nid], 'Restored original with active interaction');
$q = new ProfileStreamQuery(['user' => $c, 'container' => $c, 'includes' => [Post::class]]);
$q->query()->andWhere(['content.id' => $ids]);
check(array_map(static fn($v)=>(int)$v->id,$q->all()) === [$nid], 'Profile stream not changed');
check(str_contains(Reasons::decorate('<div data-stream-entry="1"><p>Original</p></div>', '<script>alert(1)</script>'), '&lt;script&gt;'), 'Reason HTML escaped');
check(Content::findOne($id)->created_at === '2026-01-01 10:00:00', 'Original publication date unchanged');
// Second independent network actor and ties in effective timestamps.
$other = like($p, $x, '2026-01-05 10:00:00');
$x->follow($c, false);
check(result($c, $ids) === [$id, $nid] && str_contains(Reasons::forPage($c, [$id])[$id], $x->displayName), 'Two actors combined, original shown once');
$third = post($a, $a, 'Tie cursor post', '2026-01-01 10:00:00');
$tid = (int)$third->content->id;
$tl = like($third, $b, '2026-01-05 10:00:00');
check(result($c, [$id, $nid, $tid], Stream::SORT_CREATED_AT, 0, 0, 1) === [$tid], 'First page uses deterministic ID tie-break');
check(result($c, [$id, $nid, $tid], Stream::SORT_CREATED_AT, $tid, 0, 1) === [$id], 'Second page on same timestamp has no duplicate or omission');
check(result($c, [$id, $nid, $tid], Stream::SORT_CREATED_AT, $id, 0, 1) === [$nid], 'Third page preserves native chronological entry');
$tl->delete();
$other->delete();
$x->unfollow($c);
User::updateAll(['status' => User::STATUS_DISABLED], ['id' => $b->id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Deactivated actor cannot amplify');
User::updateAll(['status' => User::STATUS_ENABLED], ['id' => $b->id]);
User::updateAll(['visibility' => User::VISIBILITY_HIDDEN], ['id' => $b->id]);
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Hidden actor cannot amplify');
User::updateAll(['visibility' => User::VISIBILITY_REGISTERED_ONLY], ['id' => $b->id]);
Yii::$app->db->createCommand()->insert(ContentContainerBlockedUsers::tableName(), ['contentcontainer_id' => $a->contentcontainer_id, 'user_id' => $c->id])->execute();
check(result($c, $ids) === [$nid] && !Reasons::forPage($c, [$id]), 'Author block denies social branch');
Yii::$app->db->createCommand()->delete(ContentContainerBlockedUsers::tableName(), ['contentcontainer_id' => $a->contentcontainer_id, 'user_id' => $c->id])->execute();
if (Yii::$app->hasModule('peertube')) {
    $mediaClass = \community\videolibrary\models\Media::class;
    identity($a);
    $media = new $mediaClass($a, [
        'user_id' => $a->id, 'peertube_id' => random_int(100000000, 999999999),
        'peertube_uuid' => bin2hex(random_bytes(16)), 'title' => 'Social fixture video',
        'description' => 'No external calls', 'content_warnings' => '[]', 'password_encrypted' => 'opaque-fixture',
        'media_type' => 'video', 'sync_status' => 'synced',
    ]);
    $media->setInitialStreamPlan(true, null, null);
    check($media->save(), 'PeerTube media fixture saved');
    $mid = (int)$media->content->id;
    Content::updateAll(['visibility' => Content::VISIBILITY_PUBLIC], ['id' => $mid]);
    $media->content->refresh();
    $ml = like($media, $b, '2026-01-05 10:00:00');
    $read = static function() use ($c, $mid): array {
        identity($c);
        $q = dashboard(['user' => $c]);
        $q->query()->andWhere(['content.id' => $mid]);
        return array_map(static fn($v)=>(int)$v->id,$q->all());
    };
    check($read() === [$mid] && isset(Reasons::forPage($c, [$mid])[$mid]), 'Stream-published PeerTube media can propagate');
    $snapshot = $mediaClass::findOne($media->id)->attributes;
    $mediaClass::updateAll(['stream_scheduled_at' => time()+3600, 'publish_to_stream' => 0], ['id' => $media->id]);
    check($read() === [] && !Reasons::forPage($c, [$mid]), 'Planned PeerTube media excluded even if content channel is stale');
    $mediaClass::updateAll(['stream_scheduled_at' => null, 'publish_to_stream' => 0], ['id' => $media->id]);
    Content::updateAll(['stream_channel' => null], ['id' => $mid]);
    check($read() === [] && !Reasons::forPage($c, [$mid]), 'Mediathek-only PeerTube media not propagated');
    $after = $mediaClass::findOne($media->id);
    check($after->password_encrypted === $snapshot['password_encrypted'] && $after->peertube_uuid === $snapshot['peertube_uuid'], 'PeerTube password/identity untouched by social stream');
}
identity($c);
$callback = static function($event): void {};
\yii\base\Event::on(User::class, User::EVENT_CHECK_VISIBILITY, $callback);
check(result($c, $ids) === [$nid], 'Custom visibility hook disables social extension, native access remains');
\yii\base\Event::off(User::class, User::EVENT_CHECK_VISIBILITY, $callback);
check(result($c, $ids) === [$id, $nid], 'Native extension restored when custom hook removed');
// Governance 0.6.7 registers a space visibility event but only acts on
// SpaceDirectoryQuery. Its presence must not disable the dashboard extension.
$spaceQueryClass = \humhub\modules\space\components\ActiveQuerySpace::class;
$spaceVisibilityEvent = $spaceQueryClass::EVENT_CHECK_VISIBILITY;
$directoryOnly = static function($event): void {
    if (!$event->sender instanceof \humhub\modules\space\components\SpaceDirectoryQuery) {
        return;
    }
    $event->query->andWhere('1=0');
};
\yii\base\Event::on($spaceQueryClass, $spaceVisibilityEvent, $directoryOnly);
check(result($c, $ids) === [$id, $nid] && isset(Reasons::forPage($c, [$id])[$id]),
    'Registered directory-only space hook preserves profile recommendations');
if (isset($mid)) {
    $mediaClass::updateAll(['publish_to_stream' => 1, 'stream_scheduled_at' => null], ['id' => $media->id]);
    Content::updateAll(['stream_channel' => 'default'], ['id' => $mid]);
    check($read() === [$mid] && isset(Reasons::forPage($c, [$mid])[$mid]),
        'Registered directory-only space hook preserves PeerTube recommendations');
}
identity($admin);
$publicSpace = new Space(['name' => 'Public fixture '.bin2hex(random_bytes(4)),
    'visibility' => Space::VISIBILITY_REGISTERED_ONLY]);
check($publicSpace->save(), 'Public space fixture for custom visibility');
$publicSpace->addMember($a->id, 1, true); $publicSpace->addMember($b->id, 1, true);
$spacePost = post($publicSpace, $a, 'Public space hook fixture', '2026-01-01 10:00:00');
$spacePostId = (int)$spacePost->content->id;
like($spacePost, $b, '2026-01-05 10:00:00');
check(result($c, [$spacePostId]) === [$spacePostId], 'Directory-only hook leaves otherwise eligible space content visible');
$restrictSpace = static function($event) use ($publicSpace): void {
    $event->query->andWhere(['<>', 'space.id', $publicSpace->id]);
};
\yii\base\Event::on($spaceQueryClass, $spaceVisibilityEvent, $restrictSpace);
check(result($c, [$spacePostId]) === [] && !Reasons::forPage($c, [$spacePostId]),
    'Custom space restriction denies additional display and reason');
check(result($c, $ids) === [$id, $nid], 'Custom space restriction does not deny profile recommendations');
\yii\base\Event::off($spaceQueryClass, $spaceVisibilityEvent, $restrictSpace);
check(result($c, [$spacePostId]) === [$spacePostId], 'Removing space restriction restores authorized recommendation');
\yii\base\Event::off($spaceQueryClass, $spaceVisibilityEvent, $directoryOnly);
// Optional integration with the actual Conversations 1.22.5 reaction service.
// Install/enable that module in the disposable HumHub before running these tests.
if ($app->hasModule('conversations')) {
    $reactions = new \humhub\modules\conversations\services\ContentEmojiReactionService();
    $emojiClass = \humhub\modules\conversations\models\ContentEmojiReaction::class;
    $ep = post($a, $a, 'Emoji-only original', '2026-01-01 10:00:00');
    $eid = (int)$ep->content->id;
    check(result($c, [$eid]) === [], 'Emoji fixture initially not distributed');
    identity($x);
    $reactions->toggle($ep, $x, '💜');
    check(result($c, [$eid]) === [], 'Unrelated emoji actor does not distribute');
    identity($b);
    $reactions->toggle($ep, $b, '💜');
    $emojiClass::updateAll(['created_at' => '2026-01-06 10:00:00'], ['content_model' => Post::class, 'content_id' => $ep->id, 'user_id' => $b->id]);
    check(result($c, [$eid, $nid]) === [$eid, $nid], 'Real Conversations emoji reaction distributes original and orders by activity');
    check(result($c, [$eid, $nid], Stream::SORT_CREATED_AT, $eid) === [$nid], 'Emoji activity participates in keyset pagination');
    check(Reasons::forPage($c, [$eid])[$eid] === Yii::t('SocialactivitystreamModule.base', '{name} reacted to this post.', ['name' => $b->displayName]),
        'Emoji reason describes a reaction rather than a native like');
    identity($b);
    $reactions->toggle($ep, $b, '👍');
    check(result($c, [$eid]) === [$eid] && count(Reasons::forPage($c, [$eid])) === 1,
        'Multiple emoji reactions on same original deduplicated');
    $ec = comment($ep, $b, '2026-01-06 11:00:00');
    identity($c);
    check(Reasons::forPage($c, [$eid])[$eid] === Yii::t('SocialactivitystreamModule.base', '{name} reacted to and commented on this post.', ['name' => $b->displayName]),
        'Emoji and comment produce combined reason');
    $ec->delete();
    $b->unfollow($c);
    check(result($c, [$eid]) === [] && !Reasons::forPage($c, [$eid]), 'Unfollow removes emoji recommendation and reason');
    $b->follow($c, false);
    Content::updateAll(['visibility' => Content::VISIBILITY_PRIVATE], ['id' => $eid]);
    check(result($c, [$eid]) === [] && !Reasons::forPage($c, [$eid]), 'Emoji cannot expose private original');
    Content::updateAll(['visibility' => Content::VISIBILITY_PUBLIC], ['id' => $eid]);
    $ep->content->refresh();
    // Disabling Chats must stop reading its persisted reactions.
    $conversationsModule = $app->getModule('conversations');
    $app->setModule('conversations', null);
    check(!ActivityQuery::interactions($c, [$eid])->exists(), 'Disabled Conversations does not distribute retained emoji rows');
    $app->setModule('conversations', $conversationsModule);
    // Older table remains after the migration, even if a migrated reaction was removed.
    $old = new \humhub\modules\conversations\models\PostEmojiReaction([
        'post_id' => $ep->id, 'user_id' => $b->id, 'emoji' => '💜', 'created_at' => '2026-01-01 10:00:00']);
    check($old->save(), 'Obsolete post reaction row fixture');
    identity($b);
    $reactions->toggle($ep, $b, '💜');
    check(result($c, [$eid]) === [$eid], 'Removing one of several emoji reactions preserves remaining reaction');
    identity($b);
    $reactions->toggle($ep, $b, '👍');
    check(result($c, [$eid]) === [] && !Reasons::forPage($c, [$eid]), 'Last emoji removed; stale migrated table cannot resurrect recommendation');
    // Reacting to a comment is not a direct reaction to its original.
    $ec = comment($ep, $x, '2026-01-06 11:00:00');
    identity($b);
    if (\humhub\modules\conversations\widgets\ContentEmojiReactionLink::supports($ec)) {
        $reactions->toggle($ec, $b, '💜');
    } else {
        // Legacy LikeLink may not support comment reactions depending on config.
        $emojiClass::getDb()->createCommand()->insert($emojiClass::tableName(), [
            'content_model' => Comment::class, 'content_id' => $ec->id, 'user_id' => $b->id, 'emoji' => '💜',
            'created_at' => '2026-01-06 10:00:00'])->execute();
    }
    check(result($c, [$eid]) === [] && !Reasons::forPage($c, [$eid]), 'Emoji on comment is not a reaction on original');
    $old->delete();
    if (isset($mid)) {
        // Use the real PeerTube record and actual Conversations storage; no native Like.
        $ml->delete();
        $media->refresh();
        $media->content->refresh();
        identity($b);
        $reactions->toggle($media, $b, '💜');
        \yii\base\Event::on($spaceQueryClass, $spaceVisibilityEvent, $directoryOnly);
        check($read() === [$mid] && isset(Reasons::forPage($c, [$mid])[$mid]),
            'Real PeerTube emoji alone propagates with directory-only governance hook');
        $mediaClass::updateAll(['stream_scheduled_at' => time()+3600, 'publish_to_stream' => 0], ['id' => $media->id]);
        check($read() === [] && !Reasons::forPage($c, [$mid]), 'Scheduled video not propagated by emoji');
        $mediaClass::updateAll(['stream_scheduled_at' => null, 'publish_to_stream' => 0], ['id' => $media->id]);
        check($read() === [] && !Reasons::forPage($c, [$mid]), 'Mediathek-only video not propagated by emoji');
        $mediaClass::updateAll(['stream_scheduled_at' => null, 'publish_to_stream' => 1], ['id' => $media->id]);
        $media->refresh();
        identity($b);
        $reactions->toggle($media, $b, '💜');
        check($read() === [] && !Reasons::forPage($c, [$mid]), 'Removing last PeerTube emoji removes extra display');
        identity($b);
        $reactions->toggle($media, $b, '💜');
        \yii\base\Event::off($spaceQueryClass, $spaceVisibilityEvent, $directoryOnly);
        check($read() === [$mid], 'PeerTube emoji restored for actual HTTP test');
    }
}
if ($fixture = getenv('HUMHUB_TEST_HTTP_FIXTURE')) {
    $password = new \humhub\modules\user\models\Password(['user_id' => $c->id]);
    $pw = bin2hex(random_bytes(18));
    $password->setPassword($pw);
    check($password->save(), 'Disposable web login created');
    $webFixture = ['username'=>$c->username,'password'=>$pw,'post'=>$id,'native'=>$nid,'private'=>$sid,'actor'=>$b->displayName];
    if (getenv('HUMHUB_TEST_IMPERSONATION') === '1') {
        check(ActivityQuery::interactionSchema() === 'legacy', 'Legacy impersonation fixture');
        identity($admin);
        $impAdmin = person('impadmin');
        check(\humhub\modules\user\models\Group::getAdminGroup()->addUser($impAdmin), 'Disposable impersonating admin created');
        $impPassword = new \humhub\modules\user\models\Password(['user_id' => $impAdmin->id]);
        $impPw = bin2hex(random_bytes(18));
        $impPassword->setPassword($impPw);
        check($impPassword->save(), 'Disposable admin login created');
        // Admin has a relationship and private Space membership that the viewer does not.
        $x->follow($impAdmin, false);
        $b->follow($impAdmin, false);
        $s->addMember($impAdmin->id, 1, true);
        $adminOnly = post($a, $a, 'Admin network only', '2026-01-01 10:00:00');
        like($adminOnly, $x, '2026-01-05 11:00:00');

        identity($admin);
        $allowedSpace = new Space(['name' => 'Allowed fixture '.bin2hex(random_bytes(4)),
            'visibility' => Space::VISIBILITY_NONE, 'join_policy' => Space::JOIN_POLICY_NONE]);
        check($allowedSpace->save(), 'Second private Space created');
        foreach ([$a, $b, $c] as $member) {
            $allowedSpace->addMember($member->id, 1, true);
        }
        $allowed = post($allowedSpace, $a, 'Viewer authorized private post', '2026-01-01 10:00:00', Content::VISIBILITY_PRIVATE);
        like($allowed, $b, '2026-01-05 11:00:00');
        $webFixture += [
            'adminUsername' => $impAdmin->username, 'adminPassword' => $impPw, 'viewerId' => $c->id,
            'adminOnly' => $adminOnly->content->id, 'allowedPrivate' => $allowed->content->id,
        ];
        if (isset($mid)) {
            // Restore the synthetic media after the schedule/mediathek denial checks.
            $mediaClass::updateAll(['publish_to_stream' => 1, 'stream_scheduled_at' => null], ['id' => $media->id]);
            Content::updateAll(['stream_channel' => 'default'], ['id' => $mid]);
            $webFixture['video'] = $mid;
        }
    }
    if (getenv('HUMHUB_TEST_BROWSER') === '1') {
        // Older original posts force the real infinite-scroll pagination to request further pages.
        $older = [];
        for ($i=0; $i<26; ++$i) {
            $entry = post($c, $c, 'Browser pagination fixture '.$i, sprintf('2025-12-01 10:%02d:00', $i));
            $older[] = (int)$entry->content->id;
        }
        $nextPassword = new \humhub\modules\user\models\Password(['user_id' => $d->id]);
        $nextPw = bin2hex(random_bytes(18));
        $nextPassword->setPassword($nextPw);
        check($nextPassword->save(), 'Disposable second browser login created');
        $webFixture += ['older'=>$older, 'nextUsername'=>$d->username, 'nextPassword'=>$nextPw];
    }
    file_put_contents($fixture, json_encode($webFixture));
    chmod($fixture, 0600);
}
echo "$count real HumHub checks passed\n";
