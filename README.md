# Controle de Ponto

Sistema web de registro de ponto (entrada, saída para almoço, retorno e saída) com cálculo automático de horas.
Cadastro apenas com **nickname**, sem senha, e-mail ou dados pessoais.

## 1. Tecnologias

HTML5 · CSS3 · JavaScript vanilla · PHP 8.2+ · MySQL 8+ (MariaDB 10.5+ também funciona) · PDO. Sem frameworks e sem bibliotecas externas.

## 2. Requisitos

- PHP 8.2 ou superior com as extensões `pdo_mysql` e `mbstring` (`intl` é opcional)
- MySQL 8+ / MariaDB 10.5+
- Apache 2.4 com `.htaccess` habilitado (hospedagem compartilhada) ou Nginx (veja a seção 7)
- Certificado HTTPS (recomendado; necessário para cookies `Secure`)

## 3. Banco de dados

1. Crie um banco com `utf8mb4` (pelo painel da hospedagem ou: `CREATE DATABASE controle_ponto CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`).
2. Crie um usuário com permissão **apenas** nesse banco (SELECT, INSERT, UPDATE, DELETE).
3. Importe o esquema (seção 9).

## 4. Arquivo `.env`

```bash
cp .env.example .env
php -r "echo bin2hex(random_bytes(32));"   # cole o resultado em APP_KEY
```

Preencha `APP_KEY`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` e, se necessário, `APP_TIMEZONE`.
Demais opções: `MAX_CYCLE_HOURS` (tempo máximo de uma jornada aberta, padrão 16 h), `FORCE_HTTPS`, `TRUST_PROXY`.
Se possível, guarde o `.env` **fora** da pasta pública e aponte a variável de ambiente `PONTO_ENV_FILE` para ele.

## 5. Executar localmente

```bash
mysql -u root -p -e "CREATE DATABASE controle_ponto CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p controle_ponto < database/schema.sql
cp .env.example .env     # edite os valores
php -S localhost:8000
```

Acesse http://localhost:8000. (O servidor embutido do PHP ignora `.htaccess`; use-o só para desenvolvimento.)

## 6. Publicar em hospedagem PHP compartilhada

1. Envie todos os arquivos para `public_html` (ou subpasta) por FTP/Gerenciador de Arquivos.
2. Crie o banco e importe o `schema.sql` pelo phpMyAdmin.
3. Crie o `.env` no servidor (não o envie pelo GitHub) com as credenciais fornecidas pela hospedagem.
4. Dê permissão de escrita à pasta `logs/`.
5. Escolha PHP 8.2+ no painel e ative HTTPS (seção 8); depois ajuste `FORCE_HTTPS=true`.
6. Teste: `https://seu-dominio/api/../.env`, `/config/app.php`, `/database/schema.sql` e `/logs/app.log` devem retornar **403/404**.

## 7. Nginx

O `.htaccess` não vale no Nginx. Bloqueie as pastas internas:

```nginx
location ~ ^/(config|includes|database|logs|tests)/ { deny all; }
location ~ /\.(?!well-known) { deny all; }
location ~* \.(env|sql|md|log|ini|example)$ { deny all; }
```

## 8. HTTPS

- Hospedagem compartilhada: ative o "Let's Encrypt/SSL gratuito" no painel e depois use `FORCE_HTTPS=true`.
- VPS: `sudo certbot --apache` ou `sudo certbot --nginx`.
- Atrás de proxy/CDN (Cloudflare etc.): `TRUST_PROXY=true`, para o PHP reconhecer HTTPS e o IP real.

## 9. Importar o banco

Linha de comando: `mysql -u USUARIO -p NOME_DO_BANCO < database/schema.sql`.
phpMyAdmin: selecione o banco → **Importar** → escolha `database/schema.sql` → **Executar**.

Tabelas: `users`, `user_devices`, `time_records`, `rate_limits`, `audit_log`.

## 10. Segurança

**Limitação importante:** um nickname sozinho **não comprova a identidade** de ninguém. Para reduzir o risco sem exigir senha:

- Ao criar o nickname, o servidor gera um **código de recuperação** (mostrado uma única vez; só o hash fica no banco) e um **cookie de dispositivo** aleatório (HttpOnly, só o hash no banco).
- Quem digita um nickname existente só entra se o navegador tiver o cookie de dispositivo desse usuário **ou** informar o código de recuperação. Saber o nickname não basta.
- A mensagem de falha no login é sempre a mesma (não revela se o nickname existe). O cadastro precisa dizer "nickname já em uso", por isso é limitado a 5 tentativas/hora por IP.
- Quem perder o código **e** o cookie perde o acesso à conta; não há recuperação por e-mail (não coletamos e-mail).
- Não há tela administrativa: correções de marcações devem ser feitas diretamente no banco, e a tabela `audit_log` guarda eventos de cadastro, login e marcações.

Demais proteções: PDO com prepared statements; escape de toda saída (XSS) e CSP restritiva (sem scripts/estilos inline); token CSRF + verificação de Origin/Referer; sessão com ID regenerado no login e periodicamente, `HttpOnly`, `Secure` (em HTTPS) e `SameSite=Lax`, expiração por inatividade (2 h) e total (12 h); rate limiting em cadastro, login, marcações e histórico; credenciais só no `.env`; `.htaccess` bloqueando pastas internas, `.env`, `.sql`, `.md` e logs; erros registrados em `logs/app.log` sem exibir detalhes ao usuário.

**Integridade:** o horário é sempre o do servidor (o corpo das requisições de marcação é ignorado); a sequência é validada no PHP dentro de uma transação com trava por usuário; um `CHECK` no banco reforça a ordem cronológica; há uma jornada por usuário/dia (`UNIQUE user_id + work_date`); o `user_id` vem sempre da sessão.

**Regras de cálculo:** manhã = saída almoço − entrada; tarde = saída − retorno; total = manhã + tarde; intervalo não conta. Os horários são truncados ao minuto antes de calcular, então as somas são exatas e exibidas em HH:MM. Uma jornada pode atravessar a meia-noite (até `MAX_CYCLE_HOURS`). Os totais de semana (segunda a domingo), mês e período somam apenas jornadas **completas**; dias incompletos são contados à parte.

Horários são gravados no fuso `APP_TIMEZONE`. O Brasil não usa horário de verão; em países que usam, evite jornadas que cruzem a troca de horário.

## 11. Testes

Cálculos e validações (sem banco): `php tests/calc_test.php`.

Checklist manual (execute após instalar):

1. Criar nickname → cai no painel e mostra o código de recuperação.
2. Criar o mesmo nickname com outras maiúsculas (ex.: `Maria` e `maria`) → "já está em uso".
3. Recarregar/fechar e reabrir o navegador → continua logado (sessão/cookie de dispositivo).
4. Registrar as 4 marcações em ordem; o botão só oferece a próxima.
5. Com duas abas, tentar registrar a mesma marcação duas vezes → a segunda é recusada (409).
6. `curl -X POST https://seu-dominio/api/clock-in.php` sem sessão → 401; com sessão mas sem `X-CSRF-Token` → 403.
7. Em **Consultar jornada**, conferir horas, intervalo, totais e filtros de data.
8. Criar um segundo nickname e confirmar que não enxerga os dados do primeiro.
9. Abrir no celular e conferir o layout.

## 12. Publicar no GitHub

```bash
git init
git add .
git status            # confirme que .env NÃO aparece na lista
git commit -m "Controle de Ponto: versão inicial"
git branch -M main
git remote add origin https://github.com/SEU-USUARIO/controle-de-ponto.git
git push -u origin main
```

Nunca versione `.env`, senhas ou tokens. Se algum segredo for enviado por engano, troque-o imediatamente.

## Estrutura

```text
index.php  cadastro.php  dashboard.php  historico.php  logout.php
config/    app.php (ambiente/config)  database.php (PDO)
includes/  bootstrap.php  auth.php  functions.php  security.php  header.php
api/       clock-in  lunch-start  lunch-end  clock-out  history  state (.php)
assets/    css/style.css  js/app.js  images/
database/  schema.sql
tests/     calc_test.php
```
