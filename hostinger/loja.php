<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
cabecalhos();
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
if (!cfg_arq()) erro('sistema não instalado',503);
$a=$_GET['a']??'';

function loja_segredo(): string { $s=ajuste('loja_segredo'); if (strlen($s)<32) erro('loja não ligada: gere a chave em Configurações',503); return $s; }
function br_hoje(): string { return (new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d'); }
function publicaveis(): array {
  $out=[];
  foreach (q("SELECT path,data FROM docs WHERE col='produtos' AND deleted=0")->fetchAll() as $r) {
    $p=json_decode($r['data'],true); if (!is_array($p)) continue;
    $fotos=array_values(array_filter($p['fotos']??[],fn($f)=>is_string($f)&&preg_match('/^[a-z0-9]{24}\.(jpg|png|webp|gif)$/',$f)));
    if (!empty($p['excluido'])||!empty($p['escondeLoja'])||!in_array($p['tipo']??'produto',['produto','kit'],true)||(float)($p['preco']??0)<=0||!$fotos) continue;
    $id=substr($r['path'],strlen('produtos/')); $e=$p['est']??[];
    $out[$id]=['id'=>$id,'nome'=>(string)($p['nome']??''),'grupo'=>(string)($p['grupo']??$id),'corNome'=>(string)($p['corNome']??''),'corHex'=>preg_match('/^#[0-9a-fA-F]{6}$/',(string)($p['corHex']??''))?$p['corHex']:'',
      'categoria'=>(string)($p['categoria']??''),'colecao'=>(string)($p['colecao']??''),'descricao'=>(string)($p['descricao']??''),'dimensoes'=>(string)($p['dimensoes']??''),'peso'=>(float)($p['peso']??0),
      'preco'=>round((float)$p['preco'],2),'fotos'=>$fotos,'pronto'=>((float)($e['pronto']??0)-(float)($e['reservado']??0))>0,'vend'=>0,'atualizado'=>(string)($p['atualizadoEm']??'')];
  }
  $desde=(new DateTimeImmutable('-90 days'))->format('Y-m-d');
  foreach (q("SELECT data FROM docs WHERE col='pedidos' AND deleted=0")->fetchAll() as $r) {
    $o=json_decode($r['data'],true);
    if (!is_array($o)||in_array($o['status']??'',['Orçamento','Cancelado'],true)||($o['data']??'')<$desde) continue;
    foreach ($o['itens']??[] as $i) if (isset($out[$i['pid']??''])) $out[$i['pid']]['vend']+=(int)($i['q']??0);
  }
  return $out;
}
function assinado(): array {
  if ($_SERVER['REQUEST_METHOD']!=='POST') erro('método',405);
  $raw=(string)file_get_contents('php://input',false,null,0,200001);
  if (strlen($raw)>200000) erro('grande demais',413);
  $ts=(string)($_SERVER['HTTP_X_LOJA_TS']??''); $ass=(string)($_SERVER['HTTP_X_LOJA_ASS']??'');
  if (!ctype_digit($ts)||abs(time()-(int)$ts)>300||!hash_equals(hash_hmac('sha256',$ts."\n".$raw,loja_segredo()),$ass)) { evento('loja_assinatura_invalida',$_GET['a']??''); erro('assinatura inválida',401); }
  $d=json_decode($raw,true); if (!is_array($d)) erro('dados inválidos');
  return limpa($d);
}
function doc(string $path): ?array { $r=q('SELECT data,deleted FROM docs WHERE path=?',[$path])->fetch(); return $r&&!$r['deleted']?json_decode($r['data'],true):null; }
function grava_loja(string $path,array $d): void {
  $col=substr($path,0,strrpos($path,'/')); $d['atualizadoPor']='loja'; $d['atualizadoEm']=agora(); $d['criadoPor']??='loja'; $d['criadoEm']??=agora();
  $v=(int)(q('SELECT version FROM docs WHERE path=?',[$path])->fetch()['version']??0)+1;
  q('INSERT INTO docs (path,col,data,version,seq,deleted,updated_at,updated_by) VALUES (?,?,?,?,?,0,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE data=VALUES(data),version=VALUES(version),seq=VALUES(seq),deleted=0,updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)',
    [$path,$col,json_encode($d,JSON_UNESCAPED_UNICODE),$v,prox_seq(),'loja']);
}
function t($v,int $max=200): string { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F<>]/u','',(string)$v)),0,$max); }

switch ($a) {
case 'catalogo':
  header('Cache-Control: public, max-age=30');
  out(array_values(publicaveis()));

case 'foto':
  $id=(string)($_GET['id']??'');
  if (!preg_match('/^[a-z0-9]{24}\.(jpg|png|webp|gif)$/',$id)) erro('não encontrado',404);
  $ok=false; foreach (publicaveis() as $p) if (in_array($id,$p['fotos'],true)) { $ok=true; break; }
  $r=q('SELECT mime FROM files WHERE id=?',[$id])->fetch(); $fp=up_dir()."/$id"; if (!is_file($fp)) $fp=__DIR__."/uploads/$id";
  if (!$ok||!$r||!is_file($fp)) erro('não encontrado',404);
  header_remove('Content-Type'); header('Content-Type: '.$r['mime']); header('Content-Length: '.(string)filesize($fp));
  header('Cache-Control: public, max-age=31536000, immutable'); header('Cross-Origin-Resource-Policy: cross-origin');
  header("Content-Security-Policy: default-src 'none'; sandbox");
  readfile($fp); exit;

case 'pedido':
  $d=assinado();
  $mp=preg_replace('/\D/','',(string)($d['mpId']??''));
  if ($mp===''||strlen($mp)>30) erro('pagamento inválido');
  $path="pedidos/site$mp";
  if ($ex=doc($path)) out(['ok'=>true,'numero'=>$ex['numero'],'repetido'=>true]);
  $c=$d['cliente']??[]; $email=strtolower(t($c['email']??'',120));
  if (!filter_var($email,FILTER_VALIDATE_EMAIL)) erro('e-mail inválido');
  $itens=[];
  foreach ($d['itens']??[] as $i) {
    $pid=(string)($i['id']??''); $q=(int)($i['q']??0); $pu=round((float)($i['pu']??0),2);
    if (!preg_match('/^[A-Za-z0-9_\-]{1,60}$/',$pid)||!doc("produtos/$pid")||$q<1||$q>50||$pu<0||$pu>100000) erro('item inválido');
    $itens[]=['pid'=>$pid,'q'=>$q,'pu'=>$pu,'cu'=>0,'res'=>0,'pers'=>t($i['cor']??'',80)];
  }
  if (!$itens||count($itens)>50) erro('pedido sem itens');
  if (!q("SELECT GET_LOCK('loja_pedido',10) l")->fetch()['l']) erro('ocupado, tente de novo',503);
  try {
    if ($ex=doc($path)) out(['ok'=>true,'numero'=>$ex['numero'],'repetido'=>true]);
    $cli=q("SELECT path FROM docs WHERE col='clientes' AND deleted=0 AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(data,'$.email')))=? LIMIT 1",[$email])->fetch();
    $cid=$cli?substr($cli['path'],9):'site'.substr(hash('sha256',$email),0,16);
    $old=doc("clientes/$cid")??[];
    $end=implode(', ',array_filter([t($c['rua']??''),t($c['numero']??'',20),t($c['complemento']??'',80),t($c['bairro']??'',80)]));
    grava_loja("clientes/$cid",array_merge($old,['nome'=>t($c['nome']??'',80)?:($old['nome']??'Cliente do site'),'email'=>$email,'tel'=>t($c['tel']??'',30)?:($old['tel']??''),'end'=>$end,'cidade'=>t($c['cidade']??'',80),'uf'=>strtoupper(t($c['uf']??'',2)),'cep'=>t($c['cep']??'',9),'origem'=>$old['origem']??'site']));
    $max=0; foreach (q("SELECT data FROM docs WHERE col='pedidos'")->fetchAll() as $r) { $n=(int)preg_replace('/\D/','',(string)(json_decode($r['data'],true)['numero']??'')); if ($n>$max) $max=$n; }
    $numero='PED-'.str_pad((string)($max+1),4,'0',STR_PAD_LEFT);
    $frete=round((float)($d['frete']??0),2); $desc=round((float)($d['desconto']??0),2);
    $total=round(array_sum(array_map(fn($i)=>$i['q']*$i['pu'],$itens))-$desc+$frete,2);
    $forma=($d['forma']??'')==='pix'?'Pix':'Cartão de crédito';
    $serv=t($d['envio']??'',60);
    $obs=trim('Pedido do site · Mercado Pago #'.$mp.($serv?" · envio: $serv":'').(!empty($d['cupom'])?' · cupom '.t($d['cupom'],30):'').(!empty($d['parcelas'])&&$d['parcelas']>1?' · '.(int)$d['parcelas'].'x':''));
    grava_loja($path,['numero'=>$numero,'cliId'=>$cid,'data'=>br_hoje(),'canal'=>'Site','status'=>'Confirmado','prazoProd'=>'','prazoEntrega'=>preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)($d['prazoEntrega']??''))?$d['prazoEntrega']:'',
      'desconto'=>$desc,'frete'=>$frete,'freteCusto'=>$frete,'forma'=>$forma,'pag'=>'Pago','pagoEm'=>agora(),'vencPag'=>'','obs'=>$obs,'motivo'=>'','itens'=>$itens,'total'=>$total,'baixado'=>false,'novoSite'=>true,'mpId'=>$mp,'transp'=>str_contains(strtoupper($serv),'SEDEX')?'Correios SEDEX':(str_contains(strtoupper($serv),'PAC')?'Correios PAC':$serv)]);
  } finally { q("SELECT RELEASE_LOCK('loja_pedido')"); }
  out(['ok'=>true,'numero'=>$numero]);

case 'ping':
  assinado(); out(['ok'=>true]);

case 'estorno':
  $d=assinado();
  $mp=preg_replace('/\D/','',(string)($d['mpId']??''));
  $p=$mp!==''?doc("pedidos/site$mp"):null;
  if (!$p) erro('pedido não encontrado',404);
  if (($p['pag']??'')!=='Estornado') { $p['pag']='Estornado'; $p['obs']=trim(($p['obs']??'').' · estornado no Mercado Pago ('.t($d['motivo']??'estorno',60).')'); grava_loja("pedidos/site$mp",$p); }
  out(['ok'=>true,'numero'=>$p['numero']]);

case 'lead':
  $d=assinado();
  $tel=preg_replace('/\D/','',(string)($d['tel']??''));
  if (strlen($tel)<10||strlen($tel)>11) erro('telefone inválido');
  $path='clientes/zap'.substr(hash('sha256',$tel),0,16);
  if (!doc($path)) grava_loja($path,['nome'=>'WhatsApp do site','tel'=>'('.substr($tel,0,2).') '.substr($tel,2,-4).'-'.substr($tel,-4),'origem'=>'cupom do site','insta'=>'']);
  out(['ok'=>true]);
}
erro('ação desconhecida',404);
