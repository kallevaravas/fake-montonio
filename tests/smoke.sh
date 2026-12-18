#!/usr/bin/env bash
# Runs the Docker image and takes one order through it end to end: create it over the API, open the bank's page,
# press Pay, check the status over the API and that the webhook reached a listener. Used by CI.
#
#   tests/smoke.sh fake-montonio:ci
set -euo pipefail

image="${1:?usage: tests/smoke.sh <image>}"
network="fake-montonio-smoke-$$"
fake="fake-montonio-smoke-$$"
shop="fake-montonio-shop-$$"
port="${SMOKE_PORT:-18081}"
access="fake-montonio-access-key"
secret="fake-montonio-secret-key-0123456789"

cleanup() {
  docker rm -f "$fake" "$shop" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
  echo "smoke: $*" >&2
  docker logs "$fake" >&2 || true
  exit 1
}

# A token as a shop signs it: HS256 with the secret key
b64url() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }
jwt() {
  local head body
  head="$(printf '%s' '{"alg":"HS256","typ":"JWT"}' | b64url)"
  body="$(printf '%s' "$1" | b64url)"
  printf '%s.%s.%s' "$head" "$body" "$(printf '%s.%s' "$head" "$body" | openssl dgst -sha256 -hmac "$secret" -binary | b64url)"
}
exp="$(( $(date +%s) + 600 ))"

docker network create "$network" >/dev/null
# The "shop": answers the webhook and logs the body it got
docker run -d --name "$shop" --network "$network" php:8.5-cli \
  sh -c 'mkdir -p /srv && cd /srv && echo "<?php error_log(\"webhook \" . \$_SERVER[\"HTTP_USER_AGENT\"] . \" \" . file_get_contents(\"php://input\")); echo \"ok\";" > index.php && php -S 0.0.0.0:8000 index.php' >/dev/null
docker run -d --name "$fake" --network "$network" -p "127.0.0.1:${port}:80" \
  -e FAKE_MONTONIO_PUBLIC_URL="http://localhost:${port}" \
  "$image" >/dev/null

for _ in $(seq 1 30); do
  curl -fsS "http://localhost:${port}/_fake/health" >/dev/null 2>&1 && break
  sleep 1
done
curl -fsS "http://localhost:${port}/_fake/health" | grep -q '"ok":true' || fail "the health check did not answer"

bearer="$(jwt "{\"accessKey\":\"${access}\",\"exp\":${exp}}")"
curl -fsS -H "Authorization: Bearer ${bearer}" "http://localhost:${port}/api/stores/payment-methods" | grep -q '"code":"LHVBEE22"' \
  || fail "the payment methods have no LHV"
curl -fsS "http://localhost:${port}/logos/LHVBEE22.png" | head -c 4 | grep -q 'PNG' || fail "the bank badge is not a PNG"

order="{\"accessKey\":\"${access}\",\"exp\":${exp},\"merchantReference\":\"smoke-$$\",\"returnUrl\":\"https://shop.example.com/return\",\"notificationUrl\":\"http://${shop}:8000/montonio/notify\",\"grandTotal\":12.5,\"currency\":\"EUR\",\"locale\":\"et\",\"payment\":{\"method\":\"paymentInitiation\",\"amount\":12.5,\"currency\":\"EUR\",\"methodOptions\":{\"preferredProvider\":\"LHVBEE22\"}}}"
created="$(curl -fsS -H 'Content-Type: application/json' -d "{\"data\":\"$(jwt "$order")\"}" "http://localhost:${port}/api/orders")" \
  || fail "creating the order failed"
uuid="$(printf '%s' "$created" | grep -o '"uuid":"[0-9a-f-]*"' | head -n 1 | cut -d '"' -f 4)"
url="$(printf '%s' "$created" | grep -o '"paymentUrl":"[^"]*"' | cut -d '"' -f 4)"
[ -n "$uuid" ] && [ "$url" = "http://localhost:${port}/${uuid}" ] || fail "no uuid or paymentUrl in: $created"

curl -fsS "$url" | grep -q 'data-outcome="pay"' || fail "the bank page has no Pay button"
location="$(curl -sS -o /dev/null -w '%{redirect_url}' -d 'provider=LHVBEE22&outcome=pay' "$url")"
case "$location" in
  "https://shop.example.com/return?order-token="*) ;;
  *) fail "unexpected return address: $location" ;;
esac

curl -fsS -H "Authorization: Bearer ${bearer}" "http://localhost:${port}/api/orders/${uuid}" | grep -q '"paymentStatus":"PAID"' \
  || fail "the order is not PAID"
curl -fsS "http://localhost:${port}/_fake/webhooks?order_uuid=${uuid}" | grep -q '"status":"sent"' \
  || fail "the webhook was not delivered"
docker logs "$shop" 2>&1 | grep -q 'webhook MontonioWebhooks/1.0 {"orderToken":"' || fail "the shop did not get the webhook"

echo "smoke: ok (order ${uuid:0:8} PAID, webhook delivered)"
