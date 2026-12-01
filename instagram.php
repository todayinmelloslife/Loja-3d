<?php
declare(strict_types=1);

function seg_tab(): void { static $ok; if ($ok) return; db()->exec('CREATE TABLE IF NOT EXISTS segredos (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB'); $ok=true; }
function seg(string $k, string $d=''): string { seg_tab(); $r=q('SELECT v FROM segredos WHERE k=?',[$k])->fetch(); return $r?$r['v']:$d; }
function seg_set(string $k, ?string $v): void { seg_tab(); if ($v===null) q('DELETE FROM segredos WHERE k=?',[$k]); else q('INSERT INTO segredos (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',[$k,$v]); }
function ig_base(): string { return rtrim((string)(cfg()['ig_base']??'https://graph.instagram.com/v21.0'),'/'); }
function ig_raiz(): string { return preg_replace('#/v\d+\.\d+$#','',ig_base()); }

function ig_http(string $met, string $url, array $p=[]): array {
  $ch=curl_init();
  if ($met==='GET') $url.=(str_contains($url,'?')?'&':'?').http_build_query($p);
  else { curl_setopt($ch,CURLOPT_POST,true); curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($p)); }
  curl_setopt_array($ch,[CURLOPT_URL=>$url,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_CONNECTTIMEOUT=>15]);
  $b=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_error($ch); curl_close($ch);
  if ($b===false) throw new RuntimeException('Sem conexão com o Instagram ('.$err.').');
  $j=json_decode((string)$b,true);
  if (!is_array($j)) throw new RuntimeException('Resposta estranha do Instagram (código '.$code.').');
  if (isset($j['error'])) { $e=$j['error']; throw new RuntimeException(ig_msg((string)($e['error_user_msg']??$e['message']??'erro'),(int)($e['code']??0))); }
  if ($code>=400) throw new RuntimeException('O Instagram recusou (código '.$code.').');
  return $j;
}
function ig_msg(string $m, int $c): string {
  if ($c===190) return 'A conexão com o Instagram expirou. Conecte de novo em Posts → Instagram.';
  if (stripos($m,'aspect ratio')!==false) return 'Formato da imagem não aceito pelo Instagram. Use foto entre 4:5 (em pé) e 1.91:1 (deitada).';
  return 'Instagram: '.mb_substr($m,0,250);
}
function ig_conta(): ?array { $t=seg('ig_token'); if ($t==='') return null; return ['token'=>$t,'uid'=>seg('ig_uid'),'user'=>seg('ig_user'),'em'=>(int)seg('ig_token_em','0'),'site'=>seg('site_url')]; }

function ig_conectar(string $token, string $site): array {
  $token=trim($token);
  if (!preg_match('/^[A-Za-z0-9_\-.|%]{40,1000}$/',$token)) throw new RuntimeException('Esse não parece um token do Instagram. Copie de novo o token gerado no painel da Meta.');
  $me=ig_http('GET',ig_base().'/me',['fields'=>'user_id,username,account_type','access_token'=>$token]);
  $uid=(string)($me['user_id']??$me['id']??''); if ($uid==='') throw new RuntimeException('Não consegui ler a conta do Instagram.');
  try { $r=ig_http('GET',ig_raiz().'/refresh_access_token',['grant_type'=>'ig_refresh_token','access_token'=>$token]); if (!empty($r['access_token'])) $token=(string)$r['access_token']; } catch (Throwable $e) {}
  seg_set('ig_token',$token); seg_set('ig_uid',$uid); seg_set('ig_user',(string)($me['username']??'')); seg_set('ig_token_em',(string)time()); seg_set('site_url',$site);
  if (seg('pub_segredo')==='') seg_set('pub_segredo',bin2hex(random_bytes(32)));
  return ['user'=>(string)($me['username']??''),'tipo'=>(string)($me['account_type']??'')];
}
function ig_renovar(array $c): void {
  if (time()-$c['em']<7*86400) return;
  try { $r=ig_http('GET',ig_raiz().'/refresh_access_token',['grant_type'=>'ig_refresh_token','access_token'=>$c['token']]); if (!empty($r['access_token'])) { seg_set('ig_token',(string)$r['access_token']); seg_set('ig_token_em',(string)time()); } } catch (Throwable $e) { error_log('[central] ig refresh: '.$e->getMessage()); }
}

function pub_assina(string $id, int $exp): string { return hash_hmac('sha256',"$id|$exp",seg('pub_segredo')); }
function pub_url(string $site, string $id): string { $exp=time()+6*3600; return rtrim($site,'/').'/api.php?'.http_build_query(['a'=>'pub','id'=>$id,'e'=>$exp,'s'=>pub_assina($id,$exp)]); }
function pub_servir(): never {
  $id=(string)($_GET['id']??''); $exp=(int)($_GET['e']??0); $s=(string)($_GET['s']??'');
  if (!preg_match('/^[a-z0-9]{24}(\.ig)?\.(jpg|png|webp|gif|mp4|mov)$/',$id)||$exp<time()||seg('pub_segredo')===''||!hash_equals(pub_assina($id,$exp),$s)) erro('não encontrado',404);
  $fp=up_dir()."/$id"; if (!is_file($fp)) $fp=__DIR__."/uploads/$id"; if (!is_file($fp)) erro('não encontrado',404);
  $mime=['jpg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif','mp4'=>'video/mp4','mov'=>'video/quicktime'][pathinfo($id,PATHINFO_EXTENSION)];
  header_remove('Content-Type'); header('Content-Type: '.$mime); header('Content-Length: '.filesize($fp)); header('Cache-Control: no-store'); header("Content-Security-Policy: default-src 'none'; sandbox");
  readfile($fp); exit;
}
function ig_jpg(string $id): string {
  if (str_ends_with($id,'.jpg')||str_ends_with($id,'.mp4')||str_ends_with($id,'.mov')) return $id;
  $dir=up_dir(); $src="$dir/$id"; if (!is_file($src)) $src=__DIR__."/uploads/$id";
  $dst=substr($id,0,24).'.ig.jpg'; if (is_file("$dir/$dst")) return $dst;
  if (!function_exists('imagecreatefromstring')) throw new RuntimeException('A imagem precisa ser JPG para o Instagram (o servidor não converte PNG/WEBP).');
  $im=@imagecreatefromstring((string)file_get_contents($src)); if (!$im) throw new RuntimeException('Não consegui ler a imagem '.$id.'.');
  $w=imagesx($im); $h=imagesy($im); $bg=imagecreatetruecolor($w,$h); imagefill($bg,0,0,imagecolorallocate($bg,255,255,255)); imagecopy($bg,$im,0,0,0,0,$w,$h);
  imagejpeg($bg,"$dir/$dst",92); return $dst;
}
function grava_sistema(string $path, array $ch): void {
  db()->beginTransaction();
  try {
    $r=q('SELECT data,version,deleted FROM docs WHERE path=? FOR UPDATE',[$path])->fetch();
    if (!$r||$r['deleted']) { db()->commit(); return; }
    $d=mescla(json_decode($r['data'],true)?:[],$ch);
    q('UPDATE docs SET data=?,version=version+1,seq=?,updated_at=UTC_TIMESTAMP(),updated_by=? WHERE path=?',[json_encode($d,JSON_UNESCAPED_UNICODE),prox_seq(),'sistema',$path]);
    db()->commit();
  } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
}

function ig_status_container(array $c, string $id): string { return (string)(ig_http('GET',ig_base()."/$id",['fields'=>'status_code','access_token'=>$c['token']])['status_code']??''); }
function ig_publicar(array $c, string $container): array {
  $m=ig_http('POST',ig_base()."/{$c['uid']}/media_publish",['creation_id'=>$container,'access_token'=>$c['token']]);
  $mid=(string)($m['id']??''); $link='';
  try { $link=(string)(ig_http('GET',ig_base()."/$mid",['fields'=>'permalink','access_token'=>$c['token']])['permalink']??''); } catch (Throwable $e) {}
  return ['status'=>'publicado','mediaId'=>$mid,'permalink'=>$link,'publicadoEm'=>agora(),'erro'=>''];
}
function ig_legenda(array $d): string { $t=trim((string)($d['legenda']??'')); $h=trim((string)($d['tags']??'')); return mb_substr(trim($t.($h!==''?"\n\n".$h:'')),0,2200); }

function ig_passo(array $c, array $d): array {
  $ig=$d['ig']??[]; $st=$ig['status']??''; $tok=$c['token']; $uid=$c['uid'];
  $midias=array_values(array_filter((array)($d['fotos']??[]),fn($f)=>is_string($f)&&preg_match('/^[a-z0-9]{24}\.(jpg|png|webp|gif|mp4|mov)$/',$f)));
  if (!$midias) return ['status'=>'erro','erro'=>'O post não tem foto nem vídeo.'];
  if (count($midias)>10) return ['status'=>'erro','erro'=>'O Instagram aceita no máximo 10 fotos/vídeos por post.'];
  if ($st==='agendado') {
    $leg=ig_legenda($d); $vid=fn($f)=>(bool)preg_match('/\.(mp4|mov)$/',$f);
    if (count($midias)===1) {
      $f=ig_jpg($midias[0]); $p=['caption'=>$leg,'access_token'=>$tok];
      if ($vid($f)) { $p['media_type']='REELS'; $p['video_url']=pub_url($c['site'],$f); } else $p['image_url']=pub_url($c['site'],$f);
      $k=ig_http('POST',ig_base()."/$uid/media",$p);
      return ['status'=>'processando','container'=>(string)$k['id'],'filhos'=>[],'inicio'=>time(),'erro'=>''];
    }
    $filhos=[];
    foreach ($midias as $f0) { $f=ig_jpg($f0); $p=['is_carousel_item'=>'true','access_token'=>$tok];
      if ($vid($f)) { $p['media_type']='VIDEO'; $p['video_url']=pub_url($c['site'],$f); } else $p['image_url']=pub_url($c['site'],$f);
      $filhos[]=(string)ig_http('POST',ig_base()."/$uid/media",$p)['id']; }
    return ['status'=>'processando','container'=>'','filhos'=>$filhos,'legenda'=>$leg,'inicio'=>time(),'erro'=>''];
  }
  if ($st==='processando') {
    if (time()-(int)($ig['inicio']??time())>3600) return ['status'=>'erro','erro'=>'O Instagram demorou demais para processar. Tente de novo.'];
    if (empty($ig['container'])) {
      foreach ((array)($ig['filhos']??[]) as $fid) { $s=ig_status_container($c,$fid); if ($s==='ERROR') return ['status'=>'erro','erro'=>'O Instagram não aceitou uma das fotos/vídeos do carrossel.']; if ($s!=='FINISHED') return []; }
      $k=ig_http('POST',ig_base()."/$uid/media",['media_type'=>'CAROUSEL','children'=>implode(',',(array)$ig['filhos']),'caption'=>ig_legenda($d),'access_token'=>$tok]);
      return ['container'=>(string)$k['id']];
    }
    $s=ig_status_container($c,(string)$ig['container']);
    if ($s==='ERROR'||$s==='EXPIRED') return ['status'=>'erro','erro'=>'O Instagram não conseguiu processar a mídia (vídeo em formato não aceito?).'];
    if ($s!=='FINISHED') return [];
    return ig_publicar($c,(string)$ig['container']);
  }
  return [];
}

function ig_processa(int $max=10): array {
  $c=ig_conta(); if (!$c) return ['feitos'=>0,'erro'=>'não conectado'];
  $l=q("SELECT GET_LOCK('central_ig',0) l")->fetch(); if (!(int)$l['l']) return ['feitos'=>0,'ocupado'=>true];
  $n=0;
  try {
    ig_renovar($c); $c=ig_conta();
    $agora=gmdate('Y-m-d\TH:i:s');
    foreach (q("SELECT path,data FROM docs WHERE col='posts' AND deleted=0 AND data LIKE '%agendar%'")->fetchAll() as $r) {
      if ($n>=$max) break;
      $d=json_decode($r['data'],true)?:[]; $ig=$d['ig']??[];
      if (empty($ig['agendar'])||!in_array($ig['status']??'',['agendado','processando'],true)) continue;
      if (($ig['status']??'')==='agendado'&&substr((string)($ig['quando']??''),0,19)>$agora) continue;
      for ($i=0;$i<6;$i++) {
        try { $ch=ig_passo($c,$d); } catch (Throwable $e) { $ch=['status'=>'erro','erro'=>$e->getMessage()]; }
        if (!$ch) break;
        $ig=array_merge($ig,$ch); $d['ig']=$ig; grava_sistema($r['path'],['ig'=>$ch]); $n++;
        if (in_array($ig['status'],['publicado','erro'],true)) break;
        if ($i<5) usleep(1500000);
      }
    }
  } finally { q("SELECT RELEASE_LOCK('central_ig')"); }
  return ['feitos'=>$n];
}
