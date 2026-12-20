#!/usr/bin/env bash
# Tests for mcp-gateway/: run from anywhere with a PHP 8.1+ CLI as $PHP (default php).
set -u
PHP=${PHP:-php}
DIR=$(cd "$(dirname "$0")" && pwd)
TMP=$(mktemp -d)
G=127.0.0.1:18761 U=127.0.0.1:18762 U2=127.0.0.1:18763
B=http://$G/mcp R=https://claude.ai/api/mcp/auth_callback
export UPSTREAM_TOKEN=up-secret MCP_GATEWAY_CONFIG=$TMP/config.php FLAGS=$TMP/flags
mkdir -p "$FLAGS"
cat > "$MCP_GATEWAY_CONFIG" <<PHP
<?php return ['resource' => '$B', 'upstream' => 'http://$U/', 'upstream_token' => 'up-secret',
  'signing_key' => 'test-key', 'bot_username' => 'test_bot', 'owner_chat_id' => '42', 'data_dir' => '$TMP/data',
  'redirect_uris' => ['$R', 'https://claude.com/api/mcp/auth_callback'],
  'servers' => [['name' => 'site', 'prefix' => 'site_', 'title' => 'the site', 'upstream' => 'http://$U2/', 'upstream_token' => 'site-secret']]];
PHP
$PHP -d opcache.enable=0 -S $G "$DIR/router.php" >"$TMP/g.log" 2>&1 & P1=$!
$PHP -S $U "$DIR/fake-upstream.php" >/dev/null 2>&1 & P2=$!
UPSTREAM_TOKEN=site-secret UPSTREAM_NAME=site SITE_SSE=1 $PHP -S $U2 "$DIR/fake-upstream.php" >/dev/null 2>&1 & P3=$!
trap 'kill $P1 $P2 $P3 2>/dev/null; [ -n "${P4:-}" ] && kill $P4 2>/dev/null; rm -rf "$TMP"' EXIT
sleep 1
fails=0
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected [$3], got [$2]"; fails=$((fails+1)); fi; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
loc() { curl -s -o /dev/null -w '%{redirect_url}' "$@"; }
param() { sed -nE "s/.*[?&]$1=([^&]*).*/\1/p"; }
nonce() { curl -s "$1" | grep -oE 'start=mcp_[a-f0-9]{32}' | head -1 | cut -c11-; }
issue() { $PHP "$DIR/issue-code.php" "$1"; }
verify() { curl -s -X POST "$B?op=login" -d "req=$1&action=verify&code=$2"; }
rpc() { curl -s -X POST $B -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -d "$2"; }
verifier=$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')
challenge=$(printf %s "$verifier" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')

h=$(curl -s -D - -o /dev/null -X POST $B -d '{}')
check "401 without a token" "$(echo "$h" | head -1 | awk '{print $2}')" 401
check "401 points to the metadata" "$(echo "$h" | grep -ci 'resource_metadata="http://'$G'/.well-known/oauth-protected-resource/mcp"')" 1
check "protected resource metadata" "$(curl -s http://$G/.well-known/oauth-protected-resource/mcp | jq -r '.resource')" "$B"
check "auth server metadata" "$(curl -s http://$G/.well-known/oauth-authorization-server/mcp | jq -r '.issuer + " " + .registration_endpoint')" "$B $B?op=register"
check "register refuses other callbacks" "$(code -X POST "$B?op=register" -H 'Content-Type: application/json' -d '{"redirect_uris":["https://evil.example/cb"]}')" 400
reg=$(curl -s -X POST "$B?op=register" -H 'Content-Type: application/json' -d "{\"client_name\":\"Claude\",\"redirect_uris\":[\"$R\"]}")
cid=$(echo "$reg" | jq -r .client_id)
check "register gives a signed client id" "$(echo "$cid" | grep -cE '^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$')" 1
check "register echoes the callback" "$(echo "$reg" | jq -r '.redirect_uris[0]')" "$R"
auth="$B?op=authorize&response_type=code&client_id=$cid&redirect_uri=$(jq -rn --arg r $R '$r|@uri')&code_challenge=$challenge&code_challenge_method=S256&state=st1&scope=&resource=$(jq -rn --arg r $B '$r|@uri')"
check "a forged client id is refused" "$(code "${auth/client_id=$cid/client_id=${cid/./x.}}")" 400
check "a callback the client didn't register is refused" "$(code "${auth/claude.ai/claude.com}")" 400
check "plain PKCE goes back with an error" "$(loc "${auth/S256/plain}" | param error)" invalid_request
check "wrong resource goes back with an error" "$(loc "${auth/resource=/resource=x}" | param error)" invalid_target
login=$(loc "$auth"); req=$(echo "$login" | param req)
check "authorize sends to the consent page" "$(echo "$login" | sed 's/req=.*//')" "$B?op=login&"
page=$(curl -s -D - "$login")
check "consent page has a CSP that allows Claude's callback" "$(echo "$page" | grep -ci "form-action 'self' https://claude.ai https://claude.com")" 1
check "consent page shows the request IP" "$(echo "$page" | grep -c 'Запит з адреси 127.0.0.1')" 1
n=$(nonce "$login")
check "consent page links to the bot" "$(echo "$page" | grep -c "https://t.me/test_bot?start=mcp_$n")" 1
check "a code before the owner asked the bot is refused" "$(verify "$req" 123456 | grep -c 'Коду ще немає')" 1
check "strangers' requests wrote nothing" "$(ls "$TMP/data" 2>/dev/null | grep -c "\.json$")" 0
check "a forged sign-in is refused" "$(code -X POST "$B?op=login" -d "req=${req/./x.}&action=verify&code=1")" 400
sent=$(issue "$n")
check "the bot gets a code for the owner" "$(echo "$sent" | grep -cE '^[0-9]{6}$')" 1
check "a wrong code is refused" "$(verify "$req" 000000 | grep -c 'Залишилось спроб: 4')" 1
back=$(loc -X POST "$B?op=login" -d "req=$req&action=verify&code=$sent")
check "the right code goes back to Claude with the state" "$(echo "$back" | param state)" st1
ac=$(echo "$back" | param code)
check "the sign-in is closed afterwards" "$(verify "$req" "$sent" | grep -c 'Запит закрито')" 1
check "the bot gives no more codes for it" "$(issue "$n")" null
tok() { curl -s -X POST "$B?op=token" "$@"; }
check "a wrong verifier is refused" "$(tok -d grant_type=authorization_code -d "code=$ac" --data-urlencode "client_id=$cid" --data-urlencode "redirect_uri=$R" -d code_verifier=wrong | jq -r .error)" invalid_grant
check "the code is single-use (spent by the failed try)" "$(tok -d grant_type=authorization_code -d "code=$ac" --data-urlencode "client_id=$cid" --data-urlencode "redirect_uri=$R" -d "code_verifier=$verifier" | jq -r .error)" invalid_grant

# Second sign-in, this time to the end.
login=$(loc "${auth/st1/st2}"); req=$(echo "$login" | param req)
ac=$(loc -X POST "$B?op=login" -d "req=$req&action=verify&code=$(issue "$(nonce "$login")")" | param code)
t=$(tok -H 'Content-Type: application/json' -d "{\"grant_type\":\"authorization_code\",\"code\":\"$ac\",\"client_id\":\"$cid\",\"redirect_uri\":\"$R\",\"code_verifier\":\"$verifier\"}")
at=$(echo "$t" | jq -r .access_token); rt=$(echo "$t" | jq -r .refresh_token)
check "token exchange (JSON body)" "$(echo "$t" | jq -r .token_type)" Bearer
out=$(curl -s -D "$TMP/h" -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -H 'MCP-Protocol-Version: 2025-06-18' -H 'Mcp-Session-Id: abc' -d '{"jsonrpc":"2.0","id":7,"method":"resources/list"}')
check "a call reaches the API with the gateway token" "$(echo "$out" | jq -c '.result')" '{"method":"resources/list","protocol":"2025-06-18","session":"abc","upstream":"api"}'
check "the session header comes back" "$(grep -ci '^mcp-session-id: sess-1' "$TMP/h")" 1
rpc "$at" '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"news_read","arguments":{}}}' >/dev/null
check "each call is logged with its connection and tool" "$(grep '"event":"call"' "$TMP/data/gateway.log" | tail -1 | jq -r '.rpc + " " + (.status|tostring) + " " + (.cid|length|tostring)')" "tools/call news_read 200 8"

# One connector, two servers: the site's tools join the API's.
list=$(rpc "$at" '{"jsonrpc":"2.0","id":11,"method":"tools/list"}')
check "tools/list joins both servers, every API page, site tools by prefix only" "$(echo "$list" | jq -c '[.result.tools[].name]')" '["deploy","artisan","news_list","site_admin_list"]'
check "a shared tool gets project api|site" "$(echo "$list" | jq -c '.result.tools[0].inputSchema.properties.project.enum')" '["api","site"]'
check "... both descriptions" "$(echo "$list" | jq -r '.result.tools[0].description' | grep -c 'api deploy\|site deploy')" 2
check "... the site's extra arguments" "$(echo "$list" | jq -r '.result.tools[0].inputSchema.properties | keys | join(",")')" "action,migrate,output,project"
check "... and both servers' enum values" "$(echo "$list" | jq -c '.result.tools[1].inputSchema.properties.command.enum')" '["news","words","sitemap:generate"]'
check "... project is required, and what both require stays required" "$(echo "$list" | jq -c '.result.tools[1].inputSchema.required')" '["project","command"]'
check "... also on deploy" "$(echo "$list" | jq -c '.result.tools[0].inputSchema.required')" '["project"]'
# The site answers as an event stream, which the gateway passes on as it is.
sse() { sed -n 's/^data: //;/^{/p'; }
call() { rpc "$at" "{\"jsonrpc\":\"2.0\",\"id\":12,\"method\":\"tools/call\",\"params\":$1}" | sse | jq -c '.result.content[0].text | fromjson'; }
check "project site goes to the site without the argument or the session" "$(curl -s -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -H 'Mcp-Session-Id: abc' -d '{"jsonrpc":"2.0","id":12,"method":"tools/call","params":{"name":"deploy","arguments":{"project":"site","action":"status"}}}' | sse | jq -c '.result.content[0].text | fromjson')" '{"upstream":"site","name":"deploy","arguments":{"action":"status"},"session":null}'
check "a shared tool without project is refused" "$(rpc "$at" '{"jsonrpc":"2.0","id":12,"method":"tools/call","params":{"name":"deploy","arguments":{"action":"status"}}}' | jq -r .error.message)" "deploy needs project (api or site): both projects have it"
check "... also with no arguments at all" "$(rpc "$at" '{"jsonrpc":"2.0","id":12,"method":"tools/call","params":{"name":"artisan"}}' | jq -r .error.message)" "artisan needs project (api or site): both projects have it"
check "an API-only tool needs no project" "$(call '{"name":"news_list","arguments":{}}' | jq -r .upstream)" api
check "project api goes to the API without the argument" "$(call '{"name":"deploy","arguments":{"project":"api"}}')" '{"upstream":"api","name":"deploy","arguments":[],"session":null}'
check "a site_ tool goes to the site" "$(call '{"name":"site_admin_list","arguments":{"type":"news"}}' | jq -c '[.upstream,.arguments.type]')" '["site","news"]'
check "a batch is refused, so it can't get past the project rule" "$(curl -s -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -d '[{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"deploy","arguments":{"action":"deploy"}}}]' | jq -r '.error.code|tostring')" -32600
check "an unknown project is an error" "$(rpc "$at" '{"jsonrpc":"2.0","id":13,"method":"tools/call","params":{"name":"deploy","arguments":{"project":"x"}}}' | jq -r .error.message)" "project must be api or site"
check "the routed call is logged with its server" "$(grep '"event":"call"' "$TMP/data/gateway.log" | grep site_admin_list | tail -1 | jq -r .to)" site
check "initialize adds the site's instructions" "$(rpc "$at" '{"jsonrpc":"2.0","id":14,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}' | jq -r .result.instructions | grep -c 'api instructions\|site instructions')" 2
touch "$FLAGS/site-hang"; t0=$(date +%s)
check "a hung site still lets the API's tools through" "$(rpc "$at" '{"jsonrpc":"2.0","id":15,"method":"tools/list"}' | jq -c '[.result.tools[].name]')" '["deploy","artisan","news_list"]'
check "... within the site's short timeout" "$([ $(( $(date +%s) - t0 )) -lt 15 ] && echo yes)" yes
t0=$(date +%s)
check "initialize with a hung site still answers" "$(rpc "$at" '{"jsonrpc":"2.0","id":14,"method":"initialize","params":{}}' | jq -r .result.instructions)" "api instructions"
check "... within the site's short timeout" "$([ $(( $(date +%s) - t0 )) -lt 15 ] && echo yes)" yes
check "while the site is out, a shared tool still needs project" "$(rpc "$at" '{"jsonrpc":"2.0","id":12,"method":"tools/call","params":{"name":"deploy"}}' | jq -r .error.message | cut -c1-20)" "deploy needs project"
kill $P3; sleep 0.3; rm "$FLAGS/site-hang"
check "with the site down, tools/list still has the API's tools" "$(rpc "$at" '{"jsonrpc":"2.0","id":15,"method":"tools/list"}' | jq -c '[.result.tools[].name]')" '["deploy","artisan","news_list"]'
touch "$FLAGS/api-fail-p2"
check "an API list that fails on a later page is an error, not a short list" "$(code -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":17,"method":"tools/list"}')" 502
rm "$FLAGS/api-fail-p2"
cp "$MCP_GATEWAY_CONFIG" "$TMP/config.bak"
sed -i "s/'servers' => \[\[/'servers' => [['name' => 'Bad'], 'junk', [/" "$MCP_GATEWAY_CONFIG"
check "broken servers entries are left out, the API still works" "$(rpc "$at" '{"jsonrpc":"2.0","id":18,"method":"ping"}' | jq -r .result.upstream)" api
check "... and are logged" "$(grep -c '"event":"config_error"' "$TMP/data/gateway.log")" 2
mv "$TMP/config.bak" "$MCP_GATEWAY_CONFIG"
check "and a site call says the site is unreachable" "$(call0=$(rpc "$at" '{"jsonrpc":"2.0","id":16,"method":"tools/call","params":{"name":"site_admin_list"}}'); echo "$call0" | jq -r .error.message)" "the site unreachable"
UPSTREAM_TOKEN=site-secret UPSTREAM_NAME=site $PHP -S $U2 "$DIR/fake-upstream.php" >/dev/null 2>&1 & P4=$!
sleep 0.5
check "GET on the MCP URL is 405" "$(code -H "Authorization: Bearer $at" $B)" 405
check "a bad token is 401 invalid_token" "$(curl -s -D - -o /dev/null -X POST $B -H 'Authorization: Bearer nope' | grep -ci 'error="invalid_token"')" 1
t2=$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid")
check "refresh gives new tokens" "$(echo "$t2" | jq -r .token_type)" Bearer
check "a second refresh right away also works" "$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid" | jq -r .token_type)" Bearer
key="r:$(printf %s "$rt" | sha256sum | cut -d' ' -f1)"
jq --arg k "$key" '.[$k].exp = 1' "$TMP/data/tokens.json" > "$TMP/t.json" && mv "$TMP/t.json" "$TMP/data/tokens.json"
check "after the grace minute the old refresh token is refused" "$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid" | jq -r .error)" invalid_grant
check "the refreshed token works" "$(rpc "$(echo "$t2" | jq -r .access_token)" '{"jsonrpc":"2.0","id":9,"method":"ping"}' | jq -r .result.method)" ping
cp "$TMP/data/tokens.json" "$TMP/tokens.bak"; echo '{"broken' > "$TMP/data/tokens.json"
check "an unreadable store is an error" "$(code -X POST $B -H "Authorization: Bearer $at" -d '{}')" 500
check "... and is left as it was" "$(cat "$TMP/data/tokens.json")" '{"broken'
mv "$TMP/tokens.bak" "$TMP/data/tokens.json"
sed -i "s/up-secret/stale/" "$MCP_GATEWAY_CONFIG"
check "an API token mismatch is 502, not 401" "$(code -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":10,"method":"ping"}')" 502

# Deny, five wrong codes, three codes per sign-in.
login=$(loc "$auth"); req=$(echo "$login" | param req); n=$(nonce "$login"); issue "$n" >/dev/null
check "deny goes back with access_denied" "$(loc -X POST "$B?op=login" -d "req=$req&action=deny" | param error)" access_denied
check "a denied sign-in gets no code" "$(issue "$n")" null
login=$(loc "$auth"); req=$(echo "$login" | param req); n=$(nonce "$login"); issue "$n" >/dev/null
for i in 1 2 3 4; do verify "$req" 000000 >/dev/null; done
check "the fifth wrong code closes the sign-in" "$(verify "$req" 000000 | grep -c 'Запит закрито')" 1
check "and the bot gives no new code for it" "$(issue "$n")" null
n=$(nonce "$(loc "$auth")"); issue "$n" >/dev/null; issue "$n" >/dev/null; issue "$n" >/dev/null
check "at most three codes per sign-in" "$(issue "$n")" null
check "the bot refuses a malformed nonce" "$(issue 'x/../y')" null

# Malformed input: no PHP warnings or 500s.
check "array client_id is a 400, not a 500" "$(code "$B?op=authorize&client_id[]=x")" 400
check "a JSON scalar body is refused" "$(code -X POST "$B?op=token" -H 'Content-Type: application/json' -d '"abc"')" 400
check "array redirect_uris elements are refused" "$(code -X POST "$B?op=register" -H 'Content-Type: application/json' -d '{"redirect_uris":[["x"]]}')" 400
check "invalid UTF-8 in state still works" "$(loc "${auth/st1/%ff}" | grep -c 'op=login')" 1
check "nothing secret in the log" "$(grep -cE "$at|$verifier|$sent|up-secret|site-secret|test-key" "$TMP/data/gateway.log")" 0
check "PHP printed no warnings" "$(grep -ciE 'warning|notice|fatal' "$TMP/g.log")" 0

echo; [ $fails -eq 0 ] && echo "all passed" || { echo "$fails failed"; exit 1; }
