<?php
namespace community\socialactivitystream;

use humhub\components\Module as BaseModule;

class Module extends BaseModule
{
    public function getName(): string
    {
        return 'Social Activity Stream';
    }

    public function getDescription(): string
    {
        return \Yii::t('SocialactivitystreamModule.base', 'Show permitted original posts interacted with by your network.');
    }
}
