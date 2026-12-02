# Testa a porta da loja (loja.php) + o recebimento do pedido do site no app. Rode da raiz, com o php -S na 8088.
import asyncio,json,time,hmac,hashlib,subprocess,urllib.request,urllib.error,os,shutil
from playwright.async_api import async_playwright
U='http://127.0.0.1:8088/';R=os.path.dirname(os.path.abspath(__file__))+'/..';falhas=[]
def ok(c,m): print(('ok  ' if c else 'FALHOU ')+m); c or falhas.append(m)
def sql(s): return subprocess.run(['mysql','-uroot','central','-N','-e',s],capture_output=True,text=True,check=True).stdout
def seq(): sql('INSERT INTO seqgen () VALUES ()'); return int(sql('SELECT MAX(id) FROM seqgen'))
def put(path,d): sql("REPLACE INTO docs (path,col,data,version,seq,deleted,updated_at,updated_by) VALUES ('%s','%s','%s',1,%d,0,UTC_TIMESTAMP(),'teste')"%(path,path.rsplit('/',1)[0],json.dumps(d,ensure_ascii=False).replace("\\","\\\\").replace("'","''"),seq()))
def doc(path): r=sql("SELECT data FROM docs WHERE path='%s' AND deleted=0"%path).strip(); return json.loads(r) if r else None
def req(a,body=None,key=None,ts=None,raw=False,q=''):
  h={'Content-Type':'application/json'};b=None
  if body is not None:
    b=json.dumps(body).encode();ts=str(int(time.time())) if ts is None else ts
    h['X-Loja-Ts']=ts;h['X-Loja-Ass']=hmac.new((key or 'x').encode(),(ts+'\n').encode()+b,hashlib.sha256).hexdigest()
  try:
    r=urllib.request.urlopen(urllib.request.Request(U+'loja.php?a='+a+q,data=b,headers=h,method='POST' if b else 'GET'));return r.status,(r.read() if raw else json.loads(r.read())),r.headers
  except urllib.error.HTTPError as e: return e.code,json.loads(e.read() or b'{}'),e.headers
MP=str(int(time.time()));F1='a'*24+'.jpg';F2='b'*24+'.jpg'
up=os.path.abspath(R+'/central-uploads');os.makedirs(up,exist_ok=True)
for f in (F1,F2): shutil.copy(R+'/catalogo/fotos/'+sorted(os.listdir(R+'/catalogo/fotos'))[0],up+'/'+f);sql("REPLACE INTO files VALUES ('%s','image/jpeg',100,'teste',UTC_TIMESTAMP())"%f)
base=dict(tipo='produto',bom=[],est=dict(pronto=1,reservado=0,defeito=0,expo=0),categoria='Decoração',dimensoes='10 × 8 × 6 cm',peso=80)
put('produtos/tvloja',{**base,'nome':'TV Retrô <b>','preco':39.9,'fotos':[F1],'grupo':'tvloja','corNome':'Rosa','corHex':'#ff2db4','custoManual':7})
put('produtos/escondido',{**base,'nome':'Escondido','preco':10,'fotos':[F2],'escondeLoja':True})
put('produtos/semfoto',{**base,'nome':'Sem foto','preco':10,'fotos':[]})
put('produtos/insumoloja',{**base,'tipo':'insumo','nome':'Cartinha','preco':2,'fotos':[F2]})
sql("DELETE FROM ajustes WHERE k='loja_segredo'")
c,d,_=req('pedido',{'mpId':'1'},'x');ok(c==503 or c==401,'sem chave: pedido recusado (%d)'%c)
async def main():
  async with async_playwright() as p:
    b=await p.chromium.launch(executable_path=os.environ.get('CHROME','/opt/pw-browsers/chromium') if os.path.exists(os.environ.get('CHROME','/opt/pw-browsers/chromium')) else None);probs=[]
    pg=await (await b.new_context(viewport={'width':1200,'height':900})).new_page()
    pg.on('pageerror',lambda e:probs.append(str(e)))
    await pg.route('**/*fonts.g*',lambda r:r.abort());await pg.goto(U);await pg.wait_for_selector('#lu')
    await pg.fill('#lu','duda');await pg.fill('#lp','pixel2026xy');await pg.click('#lf button');await pg.wait_for_selector('.nav')
    await pg.evaluate("location.hash='config'");await pg.wait_for_selector('[data-act=lojaChave]');await pg.click('[data-act=lojaChave]')
    await pg.wait_for_timeout(400)
    if not await pg.is_visible('#lojaKey'): await pg.click('#modal button:has-text("Gerar chave nova")')
    await pg.wait_for_selector('#lojaKey');key=(await pg.inner_text('#lojaKey')).strip();url=(await pg.inner_text('#lojaUrl')).strip()
    ok(len(key)==64,'chave gerada pela tela de Configurações');ok(url.endswith('/loja.php'),'endereço da Central mostrado: '+url)
    await pg.keyboard.press('Escape')
    # ficha do produto tem o campo
    await pg.evaluate("location.hash='produtos'");await pg.wait_for_timeout(500)
    tem=await pg.evaluate("(()=>{prodModal('tvloja');return !!document.querySelector('[name=escondeLoja]')})()");ok(tem,'ficha do produto tem "Esconder da loja"')
    await pg.keyboard.press('Escape')
    c,cat,h=req('catalogo');ids={x['id'] for x in cat}
    ok(c==200 and 'tvloja' in ids,'catálogo mostra produto com preço e foto')
    ok(not ids&{'escondido','semfoto','insumoloja'},'catálogo esconde: marcado, sem foto, insumo')
    tv=[x for x in cat if x['id']=='tvloja'][0]
    ok('custoManual' not in tv and 'bom' not in tv and 'est' not in tv,'catálogo não vaza custo nem estoque')
    ok(tv['pronto'] is True and tv['fotos']==[F1],'pronto e fotos corretos')
    c,_,h=req('foto',q='&id='+F1,raw=True);ok(c==200 and 'immutable' in h.get('Cache-Control',''),'foto publicada abre')
    c,_,_=req('foto',q='&id='+F2,raw=True);ok(c==404,'foto de produto escondido não abre')
    c,_,_=req('foto',q='&id=../central-config.php',raw=True);ok(c==404,'caminho malicioso na foto recusado')
    ped={'mpId':MP,'forma':'pix','frete':21.5,'desconto':0,'envio':'Correios PAC','cliente':{'nome':'Ana <script>','email':'Ana@Exemplo.com','tel':'(41) 99999-0000','rua':'Rua X','numero':'10','bairro':'Centro','cidade':'Curitiba','uf':'pr','cep':'80000-000'},'itens':[{'id':'tvloja','q':2,'pu':39.9,'cor':'Rosa'}]}
    c,_,_=req('pedido',ped,'chave-errada'*6);ok(c==401,'assinatura errada recusada')
    c,_,_=req('pedido',ped,key,ts=str(int(time.time())-1000));ok(c==401,'assinatura velha (replay) recusada')
    c,r,_=req('pedido',{**ped,'itens':[{'id':'naoexiste','q':1,'pu':1}]},key);ok(c==400,'item inexistente recusado')
    c,r,_=req('pedido',ped,key);ok(c==200 and r.get('numero','').startswith('PED-'),'pedido aceito: %s'%r)
    c,r2,_=req('pedido',ped,key);ok(r2.get('repetido') and r2['numero']==r['numero'],'mesmo pagamento duas vezes não duplica')
    pd=doc('pedidos/site'+MP+'');ok(pd and pd['pag']=='Pago' and pd['canal']=='Site' and pd['total']==101.3 and pd['novoSite'],'pedido gravado pago, total 2×39,90+21,50')
    cl=doc('clientes/'+pd['cliId']);ok(cl and cl['email']=='ana@exemplo.com' and cl['uf']=='PR','cliente criado')
    # app recebe: reserva 1 pronto, gera OP para 1
    for _ in range(40):
      pd=doc('pedidos/site'+MP+'')
      if not pd.get('novoSite'):break
      await pg.wait_for_timeout(500)
    ok(not pd.get('novoSite'),'Central recebeu o pedido sozinha')
    it=pd['itens'][0];ok(it['res']==1 and it['cu']>0,'reservou 1 pronto e calculou custo (res=%s cu=%s)'%(it['res'],it['cu']))
    pr=doc('produtos/tvloja');ok(pr['est']['reservado']==1,'estoque do produto ficou reservado')
    ops=[json.loads(x) for x in sql("SELECT data FROM docs WHERE col='ordens' AND deleted=0").split('\n') if x.strip()]
    ok(any(o.get('pedidoId')=='site'+MP+'' and o['qtdSol']==1 for o in ops),'ordem de produção gerada para o que faltou')
    ok(pd['status']=='Em produção','pedido em produção')
    ok(await pg.is_visible('#notif'),'aviso de pedido novo na tela')
    c,_,_=req('estorno',{'mpId':MP,'motivo':'chargeback'},key);ok(c==200 and doc('pedidos/site'+MP+'')['pag']=='Estornado','estorno muda para Estornado')
    c,_,_=req('lead',{'tel':'(41) 98888-7777'},key);ok(c==200 and any('cupom do site' in x for x in sql("SELECT data FROM docs WHERE col='clientes'").split('\n')),'WhatsApp do cupom vira cliente')
    c,_,_=req('lead',{'tel':'123'},key);ok(c==400,'telefone inválido recusado')
    # pedido não reprocessa ao recarregar
    await pg.reload();await pg.wait_for_selector('.nav');await pg.wait_for_timeout(3500)
    ok(doc('produtos/tvloja')['est']['reservado']==1,'recarregar não reserva de novo')
    ok(not probs,'sem erros no navegador %s'%probs)
    await b.close()
asyncio.run(main())
print('\n%d falha(s)'%len(falhas));exit(1 if falhas else 0)
