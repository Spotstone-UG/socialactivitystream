<?php
namespace community\socialactivitystream\components;

use humhub\modules\dashboard\stream\filters\DashboardMemberStreamFilter;
use humhub\modules\stream\models\filters\StreamQueryFilter;
use yii\db\Expression;

/** Retain the entire original dashboard predicate; only add a separate, authorized branch. */
final class SocialFilter extends StreamQueryFilter
{
    public DashboardMemberStreamFilter $nativeFilter;

    public function apply()
    {
        $prior = $this->query->where;
        $this->query->where(null);
        $this->nativeFilter->apply();
        $native = $this->query->where;
        $this->query->where($prior)->andWhere(['or', $native, ['is not', 'sa_activity.content_id', new Expression('NULL')]]);
    }
}
