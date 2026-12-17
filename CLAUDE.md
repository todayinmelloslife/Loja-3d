# Central da Fábrica 3D — contexto para o Claude Code

Leia também: `HISTORICO.md` (tudo que foi pedido e decidido, em ordem) e `GITHUB-E-HOSTINGER.md` (deploy).

ERP interno da marca de objetos Y2K impressos em 3D da Duda (Maria Eduarda Mello). Tudo em português do Brasil.
Fale com ela de forma direta e simples ("Duda" ou "Dudinha"); ela não é dev de backend — explique sem jargão.
Código compacto, limpo, sem comentários desnecessários.

## Arquivos
- `app/index.html` — o app inteiro (HTML+CSS+JS num arquivo só). É a **fonte da verdade**.
  Roda como artifact do claude.ai (usa `claude.use('db'|'user'|'assets'|'downloads')`).
- `hostinger/` — pacote para hospedar (PHP 8.2 + MySQL/MariaDB):
  - `app.html` + `app.js` — **gerados** por `build_hosted.py` a partir de `app/index.html` (não edite direto). Os scripts saem do HTML para a CSP ser `script-src 'self'`.
  - `index.php` — serve `app.html` com todos os cabeçalhos de segurança.
  - `SEGURANCA.md` — relatório de segurança (falhas, correções, riscos que continuam).
  - `shim.js` — implementa a mesma interface `claude.use(...)` falando com `api.php` (sync por polling a cada 2,5 s, cache local, listeners).
  - `api.php` + `lib.php` — login (bcrypt, sessão, CSRF, limite de tentativas), store de documentos JSON (`docs`), regras de leitura/escrita, permissões por papel no servidor, travas (`locks`), uploads privados.
  - `loja.php` — porta do site de vendas (repositório Vendas-CrtlPe), sem login: `catalogo` e `foto` públicos (só produto/kit com preço, foto e sem `escondeLoja`; nunca custo/estoque exato) e `pedido`/`estorno`/`lead` assinados com HMAC-SHA256 (`X-Loja-Ts` + `X-Loja-Ass` = hmac(ts+"\n"+corpo), janela 5 min, chave em `ajustes.loja_segredo`, gerada pela dona em Configurações → Loja virtual via `api.php?a=loja_chave`). Pedido idempotente em `pedidos/site<idMercadoPago>`, chega com `novoSite:true`; o app (`siteNovos`) reserva com `locked`, gera OPs (`gerarOPs`) e avisa "🛒 Pedido novo do site".
  - `install.php` + `schema.sql` — instalador que cria tabelas e a conta dona. Grava a configuração em `../central-config.php` (fora da pasta do site, porque o "Reimplantar" da Hostinger apaga a pasta); fotos ficam em `../central-uploads/`. Se a configuração sumir, rodar o instalador com o usuário/senha da dona **reconecta** sem apagar nada. Instalado, ele se recusa a rodar.
  - `.htaccess` — HTTPS, rewrite `_blob/<id>` → `api.php?a=file`, bloqueio de arquivos internos, cabeçalhos/CSP.
- `catalogo/` — `modelos.json` (catálogo de modelos com placas/cores) + `fotos/`. O `build_hosted.py` copia para `hostinger/catalogo/`; no primeiro acesso de uma administradora, `catAuto()` cadastra tudo sozinho e marca `config/geral.catalogoV`. Também dá para importar à mão em Produtos → Importar modelos (`catalogo/montar.py` gera o arquivo com fotos embutidas).
- `build_hosted.py` — tira os scripts embutidos para `app.js`, injeta `shim.js` e troca `/_blob/` por `_blob/`. Uso: `python3 build_hosted.py app/index.html hostinger`.
- `testes/` — `mock.js` + `gerar_mock.py` (banco falso em memória → `testes/t.html`), Playwright `run4/5/7.py` (modo artifact), `e2e2.py`/`e2e3.py` (navegador contra o PHP real), `sec_test.py` (76 ataques), `router.php` (emula o .htaccess no `php -S`), `loja_test.py` (checagens da porta da loja, inclusive `ping` usado pelo instalador da loja, + recebimento do pedido no app). Rode tudo da raiz do repositório.
- `.github/workflows/deploy.yml` — a cada push no `main`, gera `hostinger/app.*` e publica só `hostinger/` no ramo `deploy` (o que a Hostinger puxa).

## Como testar
```
python3 build_hosted.py app/index.html hostinger
mysqld_safe & ; criar banco `central` e usuário
php -S 127.0.0.1:8088 -t hostinger testes/router.php   # rode install.php uma vez (dono: duda / pixel2026xy nos testes)
python3 testes/sec_test.py   # 76 ataques
python3 testes/e2e2.py && python3 testes/e2e3.py   # navegador: XSS, aprovação, concorrência
```
Modo artifact: `python3 testes/gerar_mock.py` e depois `python3 testes/run4.py` (e 5, 7). Os testes usam `/usr/bin/google-chrome`; ajuste se precisar.

Regra de ouro: edite **`app/index.html`** (fonte única). Rode `build_hosted.py` antes de commitar ou deixe o Actions gerar.

## Modelo de dados (coleções)
materiais (estoque em g/un, custoUnit = custo médio ponderado), produtos (tipo produto|kit|insumo; `bom` = [{t:'m'|'p', id, q}]; `placas` = [{n, min, f:[{id,g}]}] (produto: filamento e tempo por placa, igual ao fatiador; ao salvar, a soma vira as linhas de filamento do `bom` ÷ `pecasImp` e o `tempoImpMin`); `est` {pronto,reservado,defeito,expo}; variações de cor = produtos irmãos com mesmo `grupo`, `corNome`, `corHex`), pedidos (itens {pid,q,pu,cu,res}), ordens (OPs), compras (pagoPor = quem pagou do bolso → acerto de contas), fin (lançamentos; só nível admin), movs (histórico), clientes, fornecedores, impressoras, tarefas, posts (quadro tipo Trello), chat, membros (roles por pessoa), config/geral, audit/<uid>/e, acessos/<uid>, locks.
Exclusão é lógica (`excluido:true`) → Lixeira. Toda gravação passa por `save()` que audita antes/depois.

## Regras de negócio decididas com a Duda
- Ordem do menu: Painel, Estoque e matéria-prima, Produtos, Produtos em estoque, Imprimir, Divisão do lucro, Caixa, Pedidos, Produção 3D, Qualidade, Logística, Compras, Financeiro, Custos, Relatórios, Tarefas, Posts, Chat, Equipe, Configurações, Lixeira, Como usar.
- **Menu simples** (pedido da Duda): por padrão só aparecem Painel, Estoque, Produtos, Produtos em estoque, Imprimir, Divisão do lucro, Caixa, Equipe, Configurações, Lixeira, Como usar (`SIMPLES`). As outras abas continuam no código e nos dados; a dona liga/desliga em Configurações → Abas do menu (`config/geral.abas`). `vis(k)` = permissão (`can`) + aba ligada; menu, rota, alertas e painel usam `vis`.
- **Modo simples** (quando Pedidos está escondido): Painel = `painelSimples()` (botões grandes Registrar o que produzi / impressão / venda / gasto, vendas e lucro do mês, quanto cada um recebe, caixa, peças prontas, filamentos, alertas); Produtos com "Mais opções ▾" (kit, item de kit, importar, verificar, tirar todos); ficha do produto com "Mais detalhes" e "Simular um lote" recolhidos e custos zerados escondidos; Estoque sem a aba duplicada Produtos acabados; Configurações com listas recolhidas; Como usar só com as abas visíveis (seção `comecar2`).
- **Divisão do lucro** (módulo `lucro`, nível admin): `+ Registrar venda` (fin receita `venda:true`, `pid`, `q`, `baixa` → tira das prontas), `+ Registrar gasto` (fin despesa paga com `pagoPor`), lista do mês e o `fmView()` do fechamento embaixo. Apagar venda devolve as peças.
- **Regra de divisão atual** (dez/2026, `fechamentos/config.regraV:2`): filamento volta 50/50 (`filDiv`), impressora/luz volta para o João (`impDono`), lucro depois disso 70% Duda / 30% João (`donos`), caixa 0% e trabalho 0% (ajustáveis em Configurar divisão). A tabela "Quanto cada um ganha em cada produto" (`lcProdutos`/`lcSplit`) mostra por peça e pelas vendas do mês.
- **Taxas do TikTok Shop** (Configurações → Taxas do TikTok Shop; `cfg().tkOn`, `tkLim` 50, abaixo 10% + R$ 4, a partir 6% + R$ 6, frete 6% até R$ 50): `tkTaxa(preço)` entra no preço sugerido (`pricing`/`tkSug`), em cada venda registrada (`fin.taxa`, editável) que vira despesa automática "Taxas TikTok" no `finRows` (sai do caixa e do lucro) e na tabela por produto.
- **Caixa** (módulo `caixa`, nível admin): saldo = `caixa()` (saldo inicial `fin/saldo` + tudo pago que não é do bolso de sócio), entradas/saídas do mês, `+ Entrou dinheiro` (Aporte se veio de sócio) e `+ Saiu dinheiro` (Retirada de sócios se foi para sócio). `config/geral.abasV` marca que a dona já escolheu abas depois do Caixa existir.
- **Sem**: SKU, status do produto, lote, data de compra, estoque mínimo manual, previsão de entrega, DRE, preço diferente por canal.
- Material: tipo, material, marca, cor, quanto vem (kg ou g; 1 rolo = 1 kg), preço pago, **quem pagou** (gera uma compra "Recebida" → investimento da pessoa).
- Filamento < 200 g = alerta automático + aviso.
- Produto: nome, coleção, materiais por peça (cor + gramas), tempo de impressão; ela define **% de lucro** e o sistema sugere o preço (botão "usar"). Preço pode ficar vazio.
- Uma impressora só: dados dela ficam em Custos (impPot, impValor, impVida, impManut).
- Botão **Produzi** = baixa por receita (igual ao app de biscoitos "Custos da Fornada" dela).
- **Produtos em estoque** (módulo `pronto`): registrar o que produziu escolhendo produto + cor numa lista dos filamentos do estoque (cor que o produto ainda não tem vira uma variação nova trocando o filamento principal), quantidade, quem investiu (`ordens.investidoPor`, só registro) e se desconta o filamento. Mostra peças prontas por produto/cor, ajuste (saída, defeito, contagem) e histórico (`ordens.peReg`).
- **Imprimir** (módulo `imprimir`): registro manual de impressões que não viram produto (testes, brindes, reimpressões): o que foi, cores do estoque + gramas, tempo, quem investiu, desconta filamento. Salva em `ordens` com `avulsa:true` (fora de OP/Qualidade/Relatórios, mas entra no Fechamento do mês). Apagar devolve o filamento.
- Kits aceitam produtos, materiais e "itens feitos por mim" (tipo insumo: cartinha, adesivo, embalagem).
- **Fechamento do mês** (Financeiro → Fechamento do mês; coleção `fechamentos`, só admin/sócio/financeiro): vendas pagas do mês − reembolsos (filamento usado pelas `ordens` do mês × custo, devolvido na proporção de quem pagou o rolo nas `compras` ou pela % das donas; impressora = horas × custo/hora → `impDono`; custos fixos de `fechamentos/config.fixos` → quem paga; despesas pagas do mês → quem pagou) = lucro → `caixaPct` (10%) → `trabalhoPct` (40%) pelos pesos das atividades → resto pelas % das donas (50/50). Mês fraco: paga proporcional e o resto vira `pendente` do mês seguinte. Fechar gera lançamentos `Reembolso a sócio` e `Distribuição de lucros` (com `fech`) e congela o cálculo; desfazer manda para a Lixeira. Explicação para a equipe: PDF "Divisão do dinheiro".
- Acerto de contas: investiu (compras/despesas pagas pela pessoa + aportes) − devolvido (Reembolso a sócio) → depois divide o lucro.
- Arrastar para a esquerda = lixo (com Desfazer). Chat com aviso, som, contador e silenciar.
- Estoque usa trava por item (`locked()` + leitura fresca) — testado: 2 pessoas × 25 somas = 50 exatos.

## Segurança (não regredir)
- Senhas Argon2id (`hashpw`), mínimo 10. Sessão: cookie `__Host-` em HTTPS, HttpOnly, SameSite=Strict; 12 h parada / 7 dias no total; `users.sess_ver` + `ajustes.epoca` derrubam sessões.
- Todo POST: token CSRF no cabeçalho `X-CSRF` + origem conferida + só JSON. Login e cadastro recusados sem HTTPS.
- Escrita genérica passa por `pode_escrever` (nível + papel por coleção) e `valida_doc` (tipos, tamanhos, cores, fotos, links; autor carimbado no servidor).
- Cadastro público (`signup`) cria conta `pendente`; só `aprovar` (admin) libera. Senha provisória (`user_create`/`user_reset`) expira em 48 h e obriga troca (`must_change`).
- `eventos_seg` registra tudo que é suspeito; aba Equipe → Segurança.
- Front: todo dado do banco passa por `esc()`; nada de script de terceiros (Excel é gerado por `xlsxBlob`); exportação neutraliza fórmulas.

## Pendências conhecidas (por prioridade)
0. 2FA (aplicativo autenticador) para administradores; limite de velocidade nas gravações.
1. Editar pedido já confirmado com o mesmo produto em duas linhas pode bagunçar a reserva.
2. Sem integração com marketplace / TikTok Shop / nota fiscal (entrada manual).
3. Relatórios automáticos por e-mail não existem (só no painel).
4. No servidor, `sync` inicial traz audit de 90 dias e movs/chat de 1 ano — revisar se crescer muito.
5. Notificação fora da aba depende da permissão do navegador.
