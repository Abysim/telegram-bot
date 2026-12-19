#!/usr/bin/env bash
# Tests for mcp-gateway/: run from anywhere with a PHP 8.1+ CLI as $PHP (default php).
set -u
PHP=${PHP:-php}
DIR=$(cd "$(dirname "$0")" && pwd)
TMP=$(mktemp -d)
G=127.0.0.1:18761 U=127.0.0.1:18762 U2=127.0.0.1:18763
B=http://$G/mcp S=http://$G/mcp-site R=https://claude.ai/api/mcp/auth_callback
export UPSTREAM_TOKEN=up-secret MCP_GATEWAY_CONFIG=$TMP/config.php
cat > "$MCP_GATEWAY_CONFIG" <<PHP
<?php return ['resource' => '$B', 'upstream' => 'http://$U/', 'upstream_token' => 'up-secret',
  'signing_key' => 'test-key', 'bot_username' => 'test_bot', 'owner_chat_id' => '42', 'data_dir' => '$TMP/data',
  'redirect_uris' => ['$R', 'https://claude.com/api/mcp/auth_callback'],
  'servers' => [['resource' => '$S', 'upstream' => 'http://$U2/', 'upstream_token' => 'site-secret', 'title' => 'Big Cats site']]];
PHP
$PHP -d opcache.enable=0 -S $G "$DIR/router.php" >"$TMP/g.log" 2>&1 & P1=$!
$PHP -S $U "$DIR/fake-upstream.php" >/dev/null 2>&1 & P2=$!
UPSTREAM_TOKEN=site-secret UPSTREAM_NAME=site $PHP -S $U2 "$DIR/fake-upstream.php" >/dev/null 2>&1 & P3=$!
trap 'kill $P1 $P2 $P3 2>/dev/null; rm -rf "$TMP"' EXIT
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
out=$(curl -s -D "$TMP/h" -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -H 'MCP-Protocol-Version: 2025-06-18' -H 'Mcp-Session-Id: abc' -d '{"jsonrpc":"2.0","id":7,"method":"tools/list"}')
check "a call reaches the API with the gateway token" "$(echo "$out" | jq -c '.result')" '{"method":"tools/list","protocol":"2025-06-18","session":"abc","upstream":"api"}'
check "the session header comes back" "$(grep -ci '^mcp-session-id: sess-1' "$TMP/h")" 1
rpc "$at" '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"news_read","arguments":{}}}' >/dev/null
check "each call is logged with its connection and tool" "$(grep '"event":"call"' "$TMP/data/gateway.log" | tail -1 | jq -r '.rpc + " " + (.status|tostring) + " " + (.cid|length|tostring)')" "tools/call news_read 200 8"
check "GET on the MCP URL is 405" "$(code -H "Authorization: Bearer $at" $B)" 405
check "a bad token is 401 invalid_token" "$(curl -s -D - -o /dev/null -X POST $B -H 'Authorization: Bearer nope' | grep -ci 'error="invalid_token"')" 1
t2=$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid")
check "refresh gives new tokens" "$(echo "$t2" | jq -r .token_type)" Bearer
check "a second refresh right away also works" "$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid" | jq -r .token_type)" Bearer
key="r:$(printf %s "$rt" | sha256sum | cut -d' ' -f1)"
jq --arg k "$key" '.[$k].exp = 1' "$TMP/data/tokens.json" > "$TMP/t.json" && mv "$TMP/t.json" "$TMP/data/tokens.json"
check "after the grace minute the old refresh token is refused" "$(tok -d grant_type=refresh_token -d "refresh_token=$rt" --data-urlencode "client_id=$cid" | jq -r .error)" invalid_grant
check "the refreshed token works" "$(rpc "$(echo "$t2" | jq -r .access_token)" '{"jsonrpc":"2.0","id":9,"method":"ping"}' | jq -r .result.method)" ping

# The second connector (/mcp-site): its own discovery, client ids, sign-ins and tokens, and its own upstream.
check "the site connector has its own metadata" "$(curl -s http://$G/.well-known/oauth-protected-resource/mcp-site | jq -r '.resource + " " + .authorization_servers[0]')" "$S $S"
check "... and is its own issuer" "$(curl -s http://$G/.well-known/oauth-authorization-server/mcp-site | jq -r '.issuer + " " + .token_endpoint')" "$S $S?op=token"
check "its 401 points to its metadata" "$(curl -s -D - -o /dev/null -X POST $S | grep -ci 'resource_metadata="http://'$G'/.well-known/oauth-protected-resource/mcp-site"')" 1
check "an unknown connector path is 404" "$(code -X POST http://$G/mcp-nope)" 404
check "the API's token is refused on the site" "$(code -X POST $S -H "Authorization: Bearer $at" -d '{}')" 401
sauth="${auth//$(jq -rn --arg r $B '$r|@uri')/$(jq -rn --arg r $S '$r|@uri')}"
check "the API's client id is refused on the site" "$(code "${sauth/$B?/$S?}")" 400
scid=$(curl -s -X POST "$S?op=register" -H 'Content-Type: application/json' -d "{\"client_name\":\"Claude\",\"redirect_uris\":[\"$R\"]}" | jq -r .client_id)
sauth="${sauth/$B?/$S?}"; sauth="${sauth/client_id=$cid/client_id=$scid}"
check "the site's client id is refused on the API" "$(code "${auth/client_id=$cid/client_id=$scid}")" 400
check "the site rejects the API as resource" "$(loc "${sauth/resource=$(jq -rn --arg r $S '$r|@uri')/resource=$(jq -rn --arg r $B '$r|@uri')}" | param error)" invalid_target
slogin=$(loc "$sauth"); sreq=$(echo "$slogin" | param req)
check "the site's consent page names the site" "$(curl -s "$slogin" | grep -c '«Big Cats site»')" 1
check "a site sign-in is refused on the API's consent page" "$(code "$B?op=login&req=$sreq")" 400
sac=$(loc -X POST "$S?op=login" -d "req=$sreq&action=verify&code=$(issue "$(nonce "$slogin")")" | param code)
check "a site code can't be spent on the API" "$(tok -d grant_type=authorization_code -d "code=$sac" --data-urlencode "client_id=$scid" --data-urlencode "redirect_uri=$R" -d "code_verifier=$verifier" | jq -r .error)" invalid_grant
slogin=$(loc "$sauth"); sreq=$(echo "$slogin" | param req)
sac=$(loc -X POST "$S?op=login" -d "req=$sreq&action=verify&code=$(issue "$(nonce "$slogin")")" | param code)
st=$(curl -s -X POST "$S?op=token" -d grant_type=authorization_code -d "code=$sac" --data-urlencode "client_id=$scid" --data-urlencode "redirect_uri=$R" -d "code_verifier=$verifier")
sat=$(echo "$st" | jq -r .access_token); srt=$(echo "$st" | jq -r .refresh_token)
check "a site call reaches the site with the site's token" "$(curl -s -X POST $S -H "Authorization: Bearer $sat" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | jq -r .result.upstream)" site
check "the site's token is refused on the API" "$(code -X POST $B -H "Authorization: Bearer $sat" -d '{}')" 401
check "a site refresh token is refused on the API" "$(tok -d grant_type=refresh_token -d "refresh_token=$srt" --data-urlencode "client_id=$scid" | jq -r .error)" invalid_grant
check "the site's calls are logged with its path" "$(grep '"event":"call"' "$TMP/data/gateway.log" | tail -1 | jq -r .srv)" /mcp-site
check "the site refresh works on the site" "$(curl -s -X POST "$S?op=token" -d grant_type=refresh_token -d "refresh_token=$srt" --data-urlencode "client_id=$scid" | jq -r .token_type)" Bearer
legacy=$(head -c 24 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')
jq --arg k "a:$(printf %s "$legacy" | sha256sum | cut -d' ' -f1)" --arg c "$cid" '.[$k] = {client_id: $c, cid: "old00000", exp: 9999999999}' "$TMP/data/tokens.json" > "$TMP/t.json" && mv "$TMP/t.json" "$TMP/data/tokens.json"
check "a token from before (no srv) still works on the API" "$(rpc "$legacy" '{"jsonrpc":"2.0","id":2,"method":"ping"}' | jq -r .result.upstream)" api
check "... and not on the site" "$(code -X POST $S -H "Authorization: Bearer $legacy" -d '{}')" 401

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
check "nothing secret in the log" "$(grep -cE "$at|$sat|$verifier|$sent|up-secret|site-secret|test-key" "$TMP/data/gateway.log")" 0
check "PHP printed no warnings" "$(grep -ciE 'warning|notice|fatal' "$TMP/g.log")" 0

echo; [ $fails -eq 0 ] && echo "all passed" || { echo "$fails failed"; exit 1; }
