# Login único do Help Desk JR (OAuth 2.0 + PKCE)

O Help Desk é o **provedor de login** de outros sistemas da JRPromo (primeiro o JR AI).
O colaborador digita usuário e senha **somente no Help Desk**; o outro sistema recebe
apenas a identidade (ID, nome, e-mail e perfil).

## Endereços

| Endereço | Quem chama | O que faz |
|---|---|---|
| `GET /oauth/authorize` | navegador | Pede login no Help Desk (se preciso) e devolve um código de uso único (60 s) |
| `POST /oauth/token` | servidor do sistema cliente | Troca o código por um token (10 min). Exige `client_secret` e PKCE |
| `GET /oauth/userinfo` | servidor do sistema cliente | Com `Authorization: Bearer <token>`, devolve `sub`, `name`, `email`, `preferred_username`, `role` |

O `.htaccess` aceita os endereços sem `.php` e repassa o cabeçalho `Authorization` ao PHP.

## Regras de segurança aplicadas

- `client_id` e `redirect_uri` precisam estar cadastrados; o endereço de retorno é comparado
  de forma exata. Se não estiverem, o Help Desk **não redireciona** (evita redirecionamento aberto).
- PKCE `S256` obrigatório.
- Código de uso único: qualquer tentativa de troca "queima" o código.
- Códigos e tokens são gravados apenas como hash SHA-256.
- Usuários inativos não recebem código, token nem dados.
- O segredo do cliente é guardado como hash (`password_hash`), fora do site.

## Instalação (servidor)

1. **Banco:** rodar `sql/2026-12-10_login_unico_oauth.sql` no phpMyAdmin do banco do
   Help Desk. Só cria as tabelas `oauth_auth_codes` e `oauth_access_tokens`.
2. **Arquivos:** publicar `.htaccess`, `app/views/auth/login.php`,
   `app/controllers/OAuthServer.php` e a pasta `oauth/`.
3. **Clientes:** no final de `/home1/spgvt567/private_helpdesk/database.php` (fora do site),
   adicionar:

   ```php
   $oauthClients = [
       'jr-ai' => [
           'name' => 'JR AI',
           'secret_hash' => 'COLE_AQUI_O_HASH_DO_SEGREDO',
           'redirect_uris' => [
               'http://localhost:8080/auth/helpdesk/callback',   // desenvolvimento
               // 'https://<endereco-do-jr-ai>/auth/helpdesk/callback', // produção
           ],
       ],
   ];
   ```

   O segredo em texto vai só no `.env` do JR AI (`HELPDESK_SSO_CLIENT_SECRET`); aqui fica o hash.

## Como foi testado

Fluxo completo em containers locais (Help Desk em PHP + MySQL de teste e o JR AI real):
login de usuário ativo até a página inicial do JR AI, usuário inativo bloqueado, segredo
errado (401), código reutilizado (`invalid_grant`), token falso ou ausente (401),
`redirect_uri` não cadastrada (400, sem redirecionar) e pedido sem PKCE (recusado).
