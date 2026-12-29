<?php
/** Synthetic load benchmark: only a disposable HumHub 1.19.6 / MariaDB database. */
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
$app = new humhub\components\console\Application((new humhub\services\BootstrapService())->getConfig('console'));

use community\socialactivitystream\components\Reasons;
use community\socialactivitystream\Events;
use humhub\modules\dashboard\stream\DashboardStreamQuery;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\user\models\User;
use humhub\modules\stream\actions\Stream;
use humhub\modules\stream\models\StreamQuery;
use yii\base\Event;
use yii\db\Query;

if (!$app->hasModule('socialactivitystream') || !str_starts_with($app->db->dsn, 'mysql:host=127.0.0.1')) {
    throw new RuntimeException('An enabled module and local disposable database are required.');
}
$app->getModule('dashboard')->autoIncludeProfilePosts = null;
$db = $app->db;
$users = 300;
$posts = 30000;
$follows = 40;
$base = static fn($table) => (int)(new Query())->from($table)->max('id') + 1;
$u0 = $base('user'); $cc0 = $base('contentcontainer'); $p0 = $base('post'); $c0 = $base('content');
$tag = bin2hex(random_bytes(6));
$epoch = strtotime('2026-02-01 00:00:00 UTC');
$at = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $epoch + $seconds);
$counts = [];
$insert = static function(string $table, array $columns, array $rows) use ($db): void {
    foreach (array_chunk($rows, 500) as $chunk) {
        $db->createCommand()->batchInsert($table, $columns, $chunk)->execute();
    }
};
$tx = $db->beginTransaction();
try {
    $rows = $containers = $profiles = $relations = [];
    for ($i=0; $i<$users; ++$i) {
        $name = 'load'.$tag.'u'.$i;
        $rows[] = [$u0+$i, bin2hex(random_bytes(16)), 1, $name, $name.'@example.invalid', 1, $cc0+$i, $at(0), $at(0)];
        $containers[] = [$cc0+$i, bin2hex(random_bytes(16)), User::class, $u0+$i, $u0+$i];
        $profiles[] = [$u0+$i, 'Synthetic', 'User '.$i];
        if ($i>0 && $i<=$follows) $relations[] = [User::class,$u0+$i,$u0,0];
    }
    $insert('user',['id','guid','status','username','email','visibility','contentcontainer_id','created_at','updated_at'],$rows);
    $insert('contentcontainer',['id','guid','class','pk','owner_user_id'],$containers);
    $insert('profile',['user_id','firstname','lastname'],$profiles);
    $insert('user_follow',['object_model','object_id','user_id','send_notifications'],$relations);
    $expected = $nativeExpected = [];
    for ($start=0; $start<$posts; $start+=1000) {
        $pr = $cr = $lr = $cm = [];
        for ($i=$start; $i<min($start+1000,$posts); ++$i) {
            $author = 1+($i%($users-1));
            $private = $i%7===0;
            $created = $i;
            $cid = $c0+$i;
            $pr[] = [$p0+$i,'Synthetic load post '.$i,$at($created),$u0+$author,$at($created),$u0+$author];
            $cr[] = [$cid,bin2hex(random_bytes(16)),Post::class,$p0+$i,$cc0+$author,'default', $at($created),$private?0:1,1,1,$at($created),$u0+$author,$at($created),$u0+$author];
            $activity = null;
            for ($k=0;$k<6;++$k) {
                $actor = 1+(($i*13+$k*47)%($users-1));
                $time = $posts+$i+$k;
                if ($k<4) $lr[] = [$cid,$at($time),$u0+$actor];
                else $cm[] = [$cid,'Synthetic comment',$at($time),$u0+$actor,$at($time),$u0+$actor];
                if ($actor<=$follows) $activity = $time;
            }
            if (!$private && $author<=$follows) $nativeExpected[$cid] = $created;
            if (!$private && ($author<=$follows || $activity!==null)) $expected[$cid] = max($created,$activity??0);
        }
        $insert('post',['id','message','created_at','created_by','updated_at','updated_by'],$pr);
        $insert('content',['id','guid','object_model','object_id','contentcontainer_id','stream_channel','stream_sort_date','visibility','state','was_published','created_at','created_by','updated_at','updated_by'],$cr);
        $insert('like',['content_id','created_at','created_by'],$lr);
        $insert('comment',['content_id','message','created_at','created_by','updated_at','updated_by'],$cm);
    }
    $sort = static function(array $map): array {
        uksort($map, static fn($a,$b)=>($map[$b]<=>$map[$a]) ?: ($b<=>$a));
        return array_map('intval',array_keys($map));
    };
    $expected = $sort($expected); $nativeExpected = $sort($nativeExpected);
    $viewer = User::findOne($u0);
    $app->user->setIdentity($viewer);
    $app->runtimeCache->flush();
    echo json_encode(['users'=>$users,'posts'=>$posts,'likes'=>$posts*4,'comments'=>$posts*2,'follows'=>$follows,'eligible'=>count($expected),'native_eligible'=>count($nativeExpected)])."\n";
    $fetch = static function(?int $from=null) use ($viewer): array {
        $q = new DashboardStreamQuery(['user'=>$viewer,'sort'=>Stream::SORT_CREATED_AT,'from'=>$from??0,'limit'=>20,'includes'=>[Post::class]]);
        $rows = $q->all();
        return array_map(static fn($v)=>(int)$v->id,$rows);
    };
    $sample = static function(callable $fn, int $n=30): array {
        $values=[];
        for ($i=0;$i<$n;++$i) {
            $t=hrtime(true);
            $fn();
            $values[]=(hrtime(true)-$t)/1e6;
        }
        sort($values);
        return ['n'=>$n,'p50_ms'=>round($values[(int)floor(($n-1)*.5)],1),'p95_ms'=>round($values[(int)ceil($n*.95)-1],1),'max_ms'=>round(max($values),1)];
    };
    $off = Event::off(DashboardStreamQuery::class, StreamQuery::EVENT_BEFORE_FILTER, [Events::class,'beforeFilter']);
    if (!$off) throw new RuntimeException('Could not isolate native baseline');
    try {
        $actual=$fetch();
        if ($actual!==array_slice($nativeExpected,0,20)) throw new RuntimeException('Native page mismatch');
        $native=$sample(static fn()=>$fetch());
        echo "native: ".json_encode($native)."
";
    } finally {
        Event::on(DashboardStreamQuery::class, StreamQuery::EVENT_BEFORE_FILTER, [Events::class,'beforeFilter']);
    }
    $seen=[]; $from=null;
    for ($page=0;$page<5;++$page) {
        $actual=$fetch($from);
        if ($actual!==array_slice($expected,$page*20,20)) throw new RuntimeException("Social page mismatch at page $page: ".json_encode($actual));
        foreach($actual as $id) {
            if(isset($seen[$id])) throw new RuntimeException('Duplicate original across pages');
            $seen[$id]=true;
        }
        $from=end($actual);
    }
    echo "PASS: First five pages match independently computed expected IDs and order (100 unique originals; unauthorized private rows excluded).\n";
    $head=$fetch(); $anchor=$head[19];
    $first=$sample(static fn()=>$fetch());
        echo "first: ".json_encode($first)."
";
    $next=$sample(static fn()=>$fetch($anchor));
        echo "next: ".json_encode($next)."
";
    $reasons=$sample(static fn()=>Reasons::forPage($viewer,$head));
        echo "reasons: ".json_encode($reasons)."
";
    $full=$sample(static function() use ($fetch,$viewer): void { $ids=$fetch(); Reasons::forPage($viewer,$ids); });
        echo "full: ".json_encode($full)."
";
    echo json_encode(['native_first'=>$native,'social_first'=>$first,'social_next'=>$next,'page_reasons'=>$reasons,'social_first_plus_reasons'=>$full],JSON_PRETTY_PRINT)."\n";
    // A conservative development gate, not a production SLA.
    if ($first['p95_ms']>1000 || $next['p95_ms']>1000 || $full['p95_ms']>1000) throw new RuntimeException('Development performance gate exceeded (1s p95)');
    echo "PASS: Development performance gate (1s p95)\n";
} finally {
    $tx->rollBack();
}
echo "Synthetic fixture rolled back.\n";
