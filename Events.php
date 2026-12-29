<?php
namespace community\socialactivitystream;

use community\socialactivitystream\components\ActivityQuery;
use community\socialactivitystream\components\Cursor;
use community\socialactivitystream\components\Reasons;
use community\socialactivitystream\components\SocialFilter;
use humhub\modules\dashboard\stream\DashboardStreamQuery;
use humhub\modules\dashboard\stream\filters\DashboardMemberStreamFilter;
use humhub\modules\stream\models\StreamQuery;
use humhub\modules\user\models\User;
use Yii;
use yii\base\Event;
use humhub\modules\user\components\ActiveQueryUser;
use humhub\modules\space\components\ActiveQuerySpace;

final class Events
{
    public static function beforeFilter($event): void
    {
        $stream = $event->sender;
        if (!$stream instanceof DashboardStreamQuery || !$stream->user instanceof User
            || !$stream->user->isCurrentUser() || Yii::$app->user->isGuest
            || $stream->channel !== StreamQuery::CHANNEL_DEFAULT
            || !self::canExtendCurrentSession()
            || ActivityQuery::interactionSchema() === null) {
            return;
        }
        // Do not replace custom/enterprise access filters whose semantics were not audited.
        if (Yii::$app->getModule('dashboard')->memberFilterClass !== DashboardMemberStreamFilter::class) {
            return;
        }
        // Custom visibility extensions cannot safely be translated into the SQL branch.
        // Fall back to the entirely native stream rather than guess their semantics.
        if (Event::hasHandlers(User::class, User::EVENT_CHECK_VISIBILITY)
            || Event::hasHandlers(ActiveQueryUser::class, ActiveQueryUser::EVENT_CHECK_VISIBILITY)
            || Event::hasHandlers(ActiveQuerySpace::class, ActiveQuerySpace::EVENT_CHECK_VISIBILITY)) {
            return;
        }
        $native = $stream->getFilterHandler(DashboardMemberStreamFilter::class);
        if (!$native || get_class($native) !== DashboardMemberStreamFilter::class) {
            return;
        }
        $aggregate = ActivityQuery::aggregate($stream->user);
        if (!Cursor::apply($stream)) {
            return;
        }
        $stream->query()->leftJoin(['sa_activity' => $aggregate], 'sa_activity.content_id = content.id');
        $stream->removeFilterHandler(DashboardMemberStreamFilter::class);
        $stream->addFilterHandler(new SocialFilter(['nativeFilter' => $native]));
    }

    /** Native 1.19 protection; on 1.18 disable amplification for every impersonated session. */
    public static function canExtendCurrentSession(): bool
    {
        $user = Yii::$app->user;
        if (method_exists($user, 'getImpersonation')) {
            $impersonation = $user->getImpersonation();
            return is_object($impersonation) && method_exists($impersonation, 'canAccessPrivateContent')
                && $impersonation->canAccessPrivateContent();
        }
        if (!$user->canGetProperty('isImpersonated')) {
            return false;
        }
        if (!Yii::$app->has('session')) {
            return Yii::$app instanceof \yii\console\Application;
        }
        // The legacy behavior stores the administrator under this session key.
        // Check the marker too, even if the old behavior can no longer resolve the admin.
        return !Yii::$app->session->has('impersonator') && !$user->isImpersonated;
    }

    public static function afterFetch($event): void
    {
        $stream = $event->sender->getStreamQuery();
        if (!$stream->getFilterHandler(SocialFilter::class)) {
            return;
        }
        $response = $event->response;
        $reasons = Reasons::forPage($stream->user, array_keys($response->entries));
        foreach ($reasons as $id => $reason) {
            if (isset($response->entries[$id]['output'])) {
                $response->entries[$id]['output'] = Reasons::decorate($response->entries[$id]['output'], $reason);
            }
        }
    }
}
