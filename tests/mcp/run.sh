#!/usr/bin/env bash
# Tests for mcp/index.php: run from anywhere with a PHP 8.1+ CLI as $PHP (default php).
set -u
PHP=${PHP:-php}
DIR=$(cd "$(dirname "$0")" && pwd)
TMP=$(mktemp -d)
G=127.0.0.1:18761 U=127.0.0.1:18762 T=127.0.0.1:18763
B=http://$G/mcp R=https://claude.ai/api/mcp/auth_callback
export UPSTREAM_TOKEN=up-secret TG_LOG=$TMP/tg.log MCP_GATEWAY_CONFIG=$TMP/config.php
cat > "$MCP_GATEWAY_CONFIG" <<PHP
<?php return ['resource' => '$B', 'upstream' => 'http://$U/', 'upstream_token' => 'up-secret',
  'telegram_token' => 'tg', 'telegram_api' => 'http://$T', 'owner_chat_id' => '42', 'data_dir' => '$TMP/data',
  'redirect_uris' => ['$R', 'https://claude.com/api/mcp/auth_callback']];
PHP
$PHP -d opcache.enable=0 -S $G "$DIR/router.php" >"$TMP/g.log" 2>&1 & P1=$!
$PHP -S $U "$DIR/fake-upstream.php" >/dev/null 2>&1 & P2=$!
$PHP -S $T "$DIR/fake-telegram.php" >/dev/null 2>&1 & P3=$!
trap 'kill $P1 $P2 $P3 2>/dev/null; rm -rf "$TMP"' EXIT
sleep 1
fails=0
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected [$3], got [$2]"; fails=$((fails+1)); fi; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
loc() { curl -s -o /dev/null -w '%{redirect_url}' "$@"; }
param() { sed -nE "s/.*[?&]$1=([^&]*).*/\1/p"; }
verifier=$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')
challenge=$(printf %s "$verifier" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')

h=$(curl -s -D - -o /dev/null -X POST $B -d '{}')
check "401 without a token" "$(echo "$h" | head -1 | awk '{print $2}')" 401
check "401 points to the metadata" "$(echo "$h" | grep -ci 'resource_metadata="http://'$G'/.well-known/oauth-protected-resource/mcp"')" 1
check "protected resource metadata" "$(curl -s http://$G/.well-known/oauth-protected-resource/mcp | jq -r '.resource')" "$B"
check "auth server metadata" "$(curl -s http://$G/.well-known/oauth-authorization-server/mcp | jq -r '.issuer + " " + .registration_endpoint')" "$B $B?op=register"
check "register refuses other callbacks" "$(code -X POST "$B?op=register" -H 'Content-Type: application/json' -d '{"redirect_uris":["https://evil.example/cb"]}')" 400
cid=$(curl -s -X POST "$B?op=register" -H 'Content-Type: application/json' -d "{\"client_name\":\"Claude\",\"redirect_uris\":[\"$R\"]}" | jq -r .client_id)
check "register gives a client id" "${#cid}" 32
auth="$B?op=authorize&response_type=code&client_id=$cid&redirect_uri=$(jq -rn --arg r $R '$r|@uri')&code_challenge=$challenge&code_challenge_method=S256&state=st1&scope=&resource=$(jq -rn --arg r $B '$r|@uri')"
check "unknown client is refused" "$(code "${auth/client_id=$cid/client_id=nope}")" 400
check "plain PKCE goes back with an error" "$(loc "${auth/S256/plain}" | param error)" invalid_request
check "wrong resource goes back with an error" "$(loc "${auth/resource=/resource=x}" | param error)" invalid_target
login=$(loc "$auth"); req=$(echo "$login" | param req)
check "authorize sends to the short login URL" "$(echo "$login" | sed 's/req=.*//')" "$B?op=login&"
page=$(curl -s -D - "$login")
check "login page has a CSP that allows Claude's callback" "$(echo "$page" | grep -ci "form-action 'self' https://claude.ai https://claude.com")" 1
check "verify before a code was sent fails" "$(curl -s -X POST "$B?op=login" -d "req=$req&action=verify&code=123456" | grep -c 'Код не підходить')" 1
curl -s -X POST "$B?op=login" -d "req=$req&action=send" >/dev/null
sent=$(jq -r .text "$TG_LOG" | grep -oE '[0-9]{6}' | head -1)
check "the code went to the owner chat" "$(jq -r .chat_id "$TG_LOG")" 42
check "resend within 30 s is refused" "$(curl -s -X POST "$B?op=login" -d "req=$req&action=send" | grep -c 'Код уже надіслано')" 1
check "a wrong code is refused" "$(curl -s -X POST "$B?op=login" -d "req=$req&action=verify&code=000000" | grep -c 'Залишилось спроб: 4')" 1
back=$(loc -X POST "$B?op=login" -d "req=$req&action=verify&code=$sent")
check "the right code goes back to Claude with the state" "$(echo "$back" | param state)" st1
ac=$(echo "$back" | param code)
check "the login link is spent" "$(code "$login")" 400
tok() { curl -s -X POST "$B?op=token" "$@"; }
check "a wrong verifier is refused" "$(tok -d grant_type=authorization_code -d "code=$ac" -d "client_id=$cid" --data-urlencode "redirect_uri=$R" -d code_verifier=wrong | jq -r .error)" invalid_grant
check "the code is single-use (spent by the failed try)" "$(tok -d grant_type=authorization_code -d "code=$ac" -d "client_id=$cid" --data-urlencode "redirect_uri=$R" -d "code_verifier=$verifier" | jq -r .error)" invalid_grant

# Second sign-in, this time to the end.
req=$(loc "${auth/st1/st2}" | param req)
curl -s -X POST "$B?op=login" -d "req=$req&action=send" >/dev/null
sent=$(tail -1 "$TG_LOG" | jq -r .text | grep -oE '[0-9]{6}' | head -1)
ac=$(loc -X POST "$B?op=login" -d "req=$req&action=verify&code=$sent" | param code)
t=$(tok -H 'Content-Type: application/json' -d "{\"grant_type\":\"authorization_code\",\"code\":\"$ac\",\"client_id\":\"$cid\",\"redirect_uri\":\"$R\",\"code_verifier\":\"$verifier\"}")
at=$(echo "$t" | jq -r .access_token); rt=$(echo "$t" | jq -r .refresh_token)
check "token exchange (JSON body)" "$(echo "$t" | jq -r .token_type)" Bearer
rpc=$(curl -s -D "$TMP/h" -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -H 'MCP-Protocol-Version: 2025-06-18' -H 'Mcp-Session-Id: abc' -d '{"jsonrpc":"2.0","id":7,"method":"tools/list"}')
check "a call reaches the API with the gateway token" "$(echo "$rpc" | jq -c '.result')" '{"method":"tools/list","protocol":"2025-06-18","session":"abc"}'
check "the session header comes back" "$(grep -ci '^mcp-session-id: sess-1' "$TMP/h")" 1
check "GET on the MCP URL is 405" "$(code -H "Authorization: Bearer $at" $B)" 405
check "a bad token is 401 invalid_token" "$(curl -s -D - -o /dev/null -X POST $B -H 'Authorization: Bearer nope' | grep -ci 'error="invalid_token"')" 1
t2=$(tok -d grant_type=refresh_token -d "refresh_token=$rt" -d "client_id=$cid")
check "refresh gives new tokens" "$(echo "$t2" | jq -r .token_type)" Bearer
check "an old refresh token is refused" "$(tok -d grant_type=refresh_token -d "refresh_token=$rt" -d "client_id=$cid" | jq -r .error)" invalid_grant
check "the refreshed token works" "$(curl -s -X POST $B -H "Authorization: Bearer $(echo "$t2" | jq -r .access_token)" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":8,"method":"ping"}' | jq -r .result.method)" ping
sed -i "s/up-secret/stale/" "$MCP_GATEWAY_CONFIG"
check "an API token mismatch is 502, not 401" "$(code -X POST $B -H "Authorization: Bearer $at" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":9,"method":"ping"}')" 502

# Deny, and five wrong codes.
check "deny goes back with access_denied" "$(loc -X POST "$B?op=login" -d "req=$(loc "$auth" | param req)&action=deny" | param error)" access_denied
req=$(loc "$auth" | param req)
curl -s -X POST "$B?op=login" -d "req=$req&action=send" >/dev/null
for i in 1 2 3 4; do curl -s -X POST "$B?op=login" -d "req=$req&action=verify&code=000000" >/dev/null; done
check "the fifth wrong code ends the sign-in" "$(curl -s -X POST "$B?op=login" -d "req=$req&action=verify&code=000000" | grep -c 'Забагато спроб')" 1
# Malformed input: no PHP warnings or 500s.
check "array client_id is a 400, not a 500" "$(code "$B?op=authorize&client_id[]=x")" 400
check "a JSON scalar body is refused" "$(code -X POST "$B?op=token" -H 'Content-Type: application/json' -d '"abc"')" 400
check "array redirect_uris elements are refused" "$(code -X POST "$B?op=register" -H 'Content-Type: application/json' -d '{"redirect_uris":[["x"]]}')" 400
check "invalid UTF-8 in state doesn't break the store" "$(loc "${auth/st1/%ff}" | grep -c 'op=login')" 1
check "logins still work after that" "$(loc "$auth" | grep -c 'op=login')" 1

# Daily limit on wrong codes across sign-ins (6 used so far; 10 a day).
req=$(loc "$auth" | param req)
curl -s -X POST "$B?op=login" -d "req=$req&action=send" >/dev/null
for i in 1 2 3 4; do curl -s -X POST "$B?op=login" -d "req=$req&action=verify&code=000000" >/dev/null; done
req=$(loc "$auth" | param req)
curl -s -X POST "$B?op=login" -d "req=$req&action=send" >/dev/null
check "after ten wrong codes in a day, sign-ins are blocked" "$(code -X POST "$B?op=login" -d "req=$req&action=verify&code=1")" 429
check "the owner was told once" "$(jq -r .text "$TG_LOG" | grep -c 'зупинив підключення')" 1
check "existing tokens still work" "$(curl -s -X POST $B -H "Authorization: Bearer $(echo "$t2" | jq -r .access_token)" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":10,"method":"ping"}' | jq -r .error.message)" "Big Cats API refused the gateway token"
check "nothing secret in the log" "$(grep -cE "$at|$verifier|$sent" "$TMP/data/gateway.log")" 0
check "PHP printed no warnings" "$(grep -ciE 'warning|notice|fatal' "$TMP/g.log")" 0

echo; [ $fails -eq 0 ] && echo "all passed" || { echo "$fails failed"; exit 1; }
