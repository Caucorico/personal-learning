<?php
declare(strict_types=1);

use Atelier\Bootstrap;

return static function (callable $check): void {
    $dir = sys_get_temp_dir().'/atelier-budget-'.bin2hex(random_bytes(6));
    $app = new Bootstrap($dir);
    $app->store->change(static function (&$s) { $s['settings']['cap']=1500; });
    $task = <<<'PHP'
        require 'vendor/autoload.php';
        $app = new Atelier\Bootstrap($argv[1]);
        try {
            $app->store->change(static function (&$s) {
                Atelier\Application\Budget::reserve($s,'master','test',[
                    'context'=>1000,'output'=>100,'input_rate'=>1000000,'output_rate'=>1000000,
                ],'parallel');
                usleep(30000);
            });
        } catch (DomainException) { exit(3); }
        PHP;
    $streams=[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']];
    try {
        $children=[];
        for ($i=0;$i<2;++$i) {
            $children[]=proc_open([PHP_BINARY,'-r',$task,$dir],$streams,$pipes,dirname(__DIR__));
        }
        $codes=array_map('proc_close',$children);
        sort($codes);
        $check($codes===[0,3] && count($app->store->read()['usage'])===1,'deux processus concurrents partagent réellement le plafond');
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir)) { rmdir($dir); }
    }
};
