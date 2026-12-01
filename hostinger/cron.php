<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require __DIR__.'/lib.php';
require __DIR__.'/instagram.php';
if (!cfg_arq()) exit;
seg_set('ig_cron_em',(string)time());
$r=ig_processa(20);
echo json_encode($r),PHP_EOL;
